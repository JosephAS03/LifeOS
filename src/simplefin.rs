use crate::{
    db::{self, Db},
    setting,
};
use anyhow::{bail, ensure, Context, Result};
use base64::{engine::general_purpose::STANDARD, Engine};
use chrono::DateTime;
use reqwest::{Client, StatusCode, Url};
use ring::aead::{self, Aad, LessSafeKey, Nonce, UnboundKey};
use rusqlite::{params, Connection, OptionalExtension};
use rust_decimal::Decimal;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::{collections::BTreeMap, sync::Arc};
use tokio::sync::{Mutex, RwLock};

#[derive(Clone)]
pub struct SimpleFin {
    credential: Arc<str>,
    lock: Arc<Mutex<()>>,
    status: Arc<RwLock<Value>>,
    #[cfg(test)]
    mock_origin: Option<String>,
}

fn money(value: &Value) -> Option<String> {
    let raw = match value {
        Value::String(s) => s.trim().to_owned(),
        Value::Number(n) => n.to_string(),
        _ => return None,
    };
    raw.parse::<Decimal>().ok().map(|n| n.to_string())
}

fn save_balances(c: &Connection, accounts: &[Value], partial: bool) -> Result<usize> {
    // /accounts is a snapshot, not a transaction delta. Keep the last snapshot on a failed sync.
    if !partial {
        c.execute("DELETE FROM balances", [])?;
    }
    let mut skipped = 0;
    for a in accounts {
        let (Some(id), Some(amount), Some(currency)) = (
            a["id"].as_str().filter(|s| !s.is_empty()),
            money(&a["balance"]),
            a["currency"].as_str().filter(|s| !s.is_empty()),
        ) else {
            skipped += 1;
            continue;
        };
        let name = a["name"]
            .as_str()
            .filter(|s| !s.is_empty())
            .unwrap_or("Account");
        let institution = a["org"]["name"]
            .as_str()
            .or_else(|| a["conn_name"].as_str())
            .unwrap_or("");
        let connection = a["conn_id"]
            .as_str()
            .or_else(|| a["org"]["id"].as_str())
            .unwrap_or("");
        c.execute("INSERT OR REPLACE INTO balances(connection,account,name,institution,currency,balance,available,at)
            VALUES(?,?,?,?,?,?,?,?)",params![connection,id,name,institution,currency,amount,
            money(&a["available-balance"]),a["balance-date"].as_i64()])?;
    }
    Ok(skipped)
}

pub fn balances(c: &Connection) -> Result<Value> {
    let accounts = db::rows(
        c,
        "SELECT json_object('name',name,'institution',institution,
        'currency',currency,'balance',balance,'available',available,'at',at)
        FROM balances ORDER BY currency,institution COLLATE NOCASE,name COLLATE NOCASE",
        [],
    )?;
    let mut totals = BTreeMap::<&str, Decimal>::new();
    for account in accounts.as_array().context("Invalid account list")? {
        let currency = account["currency"].as_str().context("Missing currency")?;
        let amount = account["balance"]
            .as_str()
            .context("Missing balance")?
            .parse::<Decimal>()
            .ok()
            .context("Invalid balance")?;
        let total = totals.entry(currency).or_default();
        *total = total
            .checked_add(amount)
            .context("Balance total is too large")?;
    }
    let totals = totals
        .into_iter()
        .map(|(currency, total)| json!({"currency":currency,"balance":total.to_string()}))
        .collect::<Vec<_>>();
    let manual = db::rows(
        c,
        "SELECT json_object('name',coalesce(nullif(account,''),'Unassigned'),
        'balance',round(sum(amount),2)) FROM finance WHERE source_id IS NULL
        GROUP BY account ORDER BY account COLLATE NOCASE",
        [],
    )?;
    Ok(json!({"accounts":accounts,"totals":totals,"manual":manual}))
}

impl SimpleFin {
    pub fn configured() -> Option<Self> {
        setting("SIMPLEFIN_SETUP_TOKEN")
            .or_else(|| setting("SIMPLEFIN_ACCESS_URL"))
            .map(Self::new)
    }

    fn new(credential: String) -> Self {
        Self {
            credential: credential.into(),
            lock: Default::default(),
            status: Default::default(),
            #[cfg(test)]
            mock_origin: None,
        }
    }

    pub async fn status(&self) -> Value {
        self.status.read().await.clone()
    }

    pub async fn sync(&self, db: &Db, http: &Client) -> Result<Value> {
        let _guard = self
            .lock
            .try_lock()
            .context("SimpleFIN sync is already running.")?;
        *self.status.write().await = json!({"running":true});
        let result = self.fetch(db, http).await;
        let mut report = match &result {
            Ok(info) => info.clone(),
            Err(e) => json!({"error":e.to_string()}),
        };
        report["at"] = json!(db::now());
        *self.status.write().await = report;
        result
    }

    fn allowed(&self, url: &Url) -> bool {
        #[cfg(test)]
        if let Some(origin) = &self.mock_origin {
            return url.origin().ascii_serialization() == *origin;
        }
        url.scheme() == "https"
            && url.port().is_none()
            && url
                .host_str()
                .is_some_and(|host| host == "simplefin.org" || host.ends_with(".simplefin.org"))
    }

    fn access(&self, raw: &str, claimed: bool) -> Result<Url> {
        let url = Url::parse(raw.trim()).context("Invalid SimpleFIN access credential.")?;
        ensure!(
            (if claimed {
                self.allowed(&url)
            } else {
                url.scheme() == "https"
            }) && !url.username().is_empty()
                && url.password().is_some_and(|p| !p.is_empty())
                && url.query().is_none()
                && url.fragment().is_none(),
            "Expected a SimpleFIN setup token or HTTPS access URL with credentials."
        );
        Ok(url)
    }

    fn claim_url(&self) -> Result<Url> {
        let token = self.credential.split_whitespace().collect::<String>();
        let padded = token.trim_end_matches('=');
        let bytes = base64::engine::general_purpose::STANDARD_NO_PAD
            .decode(padded)
            .or_else(|_| base64::engine::general_purpose::URL_SAFE_NO_PAD.decode(padded))
            .context(
                "Invalid SimpleFIN setup token. Paste the full token from SimpleFIN Bridge.",
            )?;
        let text = std::str::from_utf8(&bytes).context("Invalid SimpleFIN setup token.")?;
        let url = Url::parse(text.trim()).context("Invalid SimpleFIN setup token.")?;
        ensure!(
            self.allowed(&url)
                && url.username().is_empty()
                && url.password().is_none()
                && url.fragment().is_none()
                && url.query().is_none()
                && url
                    .path()
                    .strip_prefix("/simplefin/claim/")
                    .is_some_and(|s| !s.is_empty() && !s.contains('/')),
            "Expected a setup token from SimpleFIN Bridge."
        );
        Ok(url)
    }

    async fn resolve(&self, db: &Db, http: &Client) -> Result<Url> {
        if self.credential.contains("://") {
            return self.access(&self.credential, false);
        }
        let claim = self.claim_url()?;
        // The high-entropy setup secret stays in the environment, not in the database.
        let secret = Sha256::digest(claim.as_str().as_bytes());
        let key = LessSafeKey::new(UnboundKey::new(&aead::AES_256_GCM, &secret).unwrap());
        let name = format!("simplefin:{}", hex::encode(Sha256::digest(secret)));
        let lookup = name.clone();
        let saved: Option<String> = db
            .run(move |c| {
                Ok(
                    c.query_row("SELECT value FROM settings WHERE key=?", [lookup], |r| {
                        r.get(0)
                    })
                    .optional()?,
                )
            })
            .await?;
        if let Some(saved) = saved {
            let mut bytes = STANDARD
                .decode(saved)
                .context("Invalid stored SimpleFIN credential.")?;
            ensure!(bytes.len() > 12, "Invalid stored SimpleFIN credential.");
            let (nonce, ciphertext) = bytes.split_at_mut(12);
            let plain = key
                .open_in_place(
                    Nonce::try_assume_unique_for_key(nonce).unwrap(),
                    Aad::from(name.as_bytes()),
                    ciphertext,
                )
                .ok()
                .context("Cannot unlock the saved SimpleFIN credential.")?;
            return self.access(
                std::str::from_utf8(plain).context("Invalid saved SimpleFIN credential.")?,
                true,
            );
        }
        let response = http
            .post(claim)
            .body("")
            .send()
            .await
            .context("Could not reach SimpleFIN Bridge to claim the token.")?;
        match response.status(){
            StatusCode::OK=>{},
            StatusCode::FORBIDDEN=>bail!("SimpleFIN rejected the token. It may have been used or compromised. Revoke it in SimpleFIN Bridge and create a new token."),
            StatusCode::TOO_MANY_REQUESTS=>bail!("SimpleFIN rate limit reached. Try syncing later."),
            _=>bail!("SimpleFIN token exchange failed. Check the connection in SimpleFIN Bridge."),
        }
        let raw = response
            .text()
            .await
            .context("Missing SimpleFIN access credential.")?;
        let access = self.access(&raw, true)?;
        let nonce = rand::random::<[u8; 12]>();
        let mut encrypted = access.as_str().as_bytes().to_vec();
        key.seal_in_place_append_tag(
            Nonce::assume_unique_for_key(nonce),
            Aad::from(name.as_bytes()),
            &mut encrypted,
        )
        .ok()
        .context("Could not protect the SimpleFIN credential.")?;
        let value = STANDARD.encode([nonce.as_slice(), &encrypted].concat());
        // Commit before /accounts: a failed import must not consume the setup token twice.
        db.run(move |c| {
            c.execute("INSERT INTO settings(key,value) VALUES(?,?)", [name, value])?;
            Ok(())
        })
        .await
        .context("Could not save the SimpleFIN credential. Check server storage.")?;
        Ok(access)
    }

    async fn fetch(&self, db: &Db, http: &Client) -> Result<Value> {
        let mut url = self.resolve(db, http).await?;
        url.path_segments_mut()
            .map_err(|_| anyhow::anyhow!("Invalid SimpleFIN endpoint."))?
            .pop_if_empty()
            .push("accounts");
        url.query_pairs_mut()
            .append_pair("start-date", &(db::now() - 90 * 86400).to_string());
        // reqwest converts the URL credentials to HTTP Basic auth; never expose request errors or URLs.
        let response = http
            .get(url)
            .send()
            .await
            .context("Cannot reach SimpleFIN. Try syncing again.")?;
        match response.status() {
            StatusCode::OK => {}
            StatusCode::UNAUTHORIZED | StatusCode::FORBIDDEN => bail!(
                "SimpleFIN access was denied. Check the connection or replace the setup token."
            ),
            StatusCode::PAYMENT_REQUIRED => bail!("Check your subscription in SimpleFIN Bridge."),
            StatusCode::TOO_MANY_REQUESTS => {
                bail!("SimpleFIN rate limit reached. Try syncing later.")
            }
            _ => bail!("SimpleFIN could not return accounts. Try syncing later."),
        }
        let body = response
            .json::<Value>()
            .await
            .context("Unexpected SimpleFIN response.")?;
        let tz = db.1;
        db.run(move|c|{
            let mut inserted=0;
            let mut posted=0;
            let mut skipped=0;
            let accounts=body["accounts"].as_array().context("SimpleFIN returned no account list. Check SimpleFIN Bridge.")?;
            let errors=body["errlist"].as_array().map(Vec::as_slice).unwrap_or_default();
            let partial=!errors.is_empty() || body["errors"].as_array().is_some_and(|v|!v.is_empty());
            let missing=save_balances(c,accounts,partial)?;
            for a in accounts{
                for t in a["transactions"].as_array().into_iter().flatten(){
                    if t["pending"]==true {continue}
                    let (Some(account),Some(id),Some(when),Some(amount))=(
                        a["id"].as_str(),t["id"].as_str(),
                        t["posted"].as_i64().and_then(|s|DateTime::from_timestamp(s,0)),
                        t["amount"].as_str().and_then(|s|s.parse::<f64>().ok()).or_else(||t["amount"].as_f64()).filter(|n|n.is_finite())
                    ) else {skipped+=1; continue};
                    let name=t["description"].as_str().map(str::trim).filter(|s|!s.is_empty())
                        .unwrap_or("Transaction").chars().take(240).collect::<String>();
                    let row=json!({"name":name,"date":when.with_timezone(&tz).date_naive(),"amount":amount,
                        "account":a["name"],"key":format!("{account}:{id}")});
                    posted+=1;
                    inserted+=db::record(c,"finance",&row,tz)?["inserted"].as_u64().unwrap_or_default();
                }
            }
            let mut info=json!({"inserted":inserted,"posted":posted,"accounts":accounts.len()});
            if errors.iter().any(|e|matches!(e["code"].as_str(),Some("con.auth"|"gen.auth"))){
                info["warning"]=json!("A bank needs to be reconnected in SimpleFIN Bridge.");
            }else if partial{
                info["warning"]=json!("Some accounts may be incomplete. Check SimpleFIN Bridge for details.");
            }else if missing>0{
                info["warning"]=json!(format!("Balance unavailable for {missing} account(s)."));
            }else if skipped>0{
                info["warning"]=json!(format!("{skipped} incomplete transactions skipped."));
            }else if accounts.is_empty(){
                info["warning"]=json!("No accounts shared. Check your account selection in SimpleFIN Bridge.");
            }
            Ok(info)
        }).await.context("Could not import transactions. Check the SimpleFIN account list and server storage.")
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use axum::{
        http::HeaderMap,
        routing::{get, post},
        Json, Router,
    };
    use std::sync::atomic::{AtomicUsize, Ordering};

    #[test]
    fn bridge_tokens_and_direct_credentials() {
        let token = STANDARD.encode("https://bridge.simplefin.org/simplefin/claim/example");
        let service = SimpleFin::new(format!("{}\n{}", &token[..10], &token[10..]));
        assert_eq!(
            service.claim_url().unwrap().host_str(),
            Some("bridge.simplefin.org")
        );
        for url in [
            "http://bridge.simplefin.org/simplefin/claim/x",
            "https://example.org/simplefin/claim/x",
            "https://bridge.simplefin.org.example.org/simplefin/claim/x",
            "https://bridge.simplefin.org/accounts",
            "https://127.0.0.1/simplefin/claim/x",
            "https://bridge.simplefin.org/simplefin/claim/",
        ] {
            assert!(SimpleFin::new(STANDARD.encode(url)).claim_url().is_err());
        }
        assert!(SimpleFin::new("invalid-token".into()).claim_url().is_err());
        assert!(service
            .access("https://a:b@bridge.simplefin.org/simplefin", true)
            .is_ok());
        assert!(service
            .access("https://a:b@example.org/simplefin", true)
            .is_err());
        assert!(service
            .access("https://a:b@example.org/simplefin", false)
            .is_ok());
        assert!(service
            .access("https://bridge.simplefin.org/simplefin", true)
            .is_err());
    }

    #[tokio::test]
    async fn totals_use_snapshot_not_transactions() -> Result<()> {
        Db::open(":memory:",chrono_tz::UTC)?.run(|c|{
            let accounts=json!([
                {"id":"1","conn_id":"bank","name":"Checking","currency":"USD","balance":"125.53","available-balance":"80","balance-date":1234},
                {"id":"1","conn_id":"card","name":"Checking","currency":"USD","balance":"-5.33"},
                {"id":"2","name":"Savings","balance":5,"currency":"EUR"}
            ]);
            for _ in 0..2 { save_balances(c,accounts.as_array().unwrap(),false)?; }
            save_balances(c,&[],true)?;
            let report=balances(c)?;
            assert_eq!(report["accounts"].as_array().unwrap().len(),3);
            assert_eq!(report["totals"],json!([{"currency":"EUR","balance":"5"},{"currency":"USD","balance":"120.20"}]));
            assert!(!report.to_string().contains("conn_id"));
            save_balances(c,&accounts.as_array().unwrap()[..1],false)?;
            let report=balances(c)?;
            assert_eq!(report["accounts"][0]["available"],"80");
            assert_eq!(report["totals"][0]["balance"],"125.53");
            Ok(())
        }).await
    }

    #[tokio::test]
    async fn claim_once_even_when_download_fails_then_deduplicate() -> Result<()> {
        let db = Db::open(":memory:", chrono_tz::UTC)?;
        let http = Client::new();
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
        let origin = format!("http://{}", listener.local_addr()?);
        let token = STANDARD.encode(format!("{origin}/simplefin/claim/test"));
        let service = |token: String| {
            let mut fin = SimpleFin::new(token);
            fin.mock_origin = Some(origin.clone());
            fin
        };
        let access = format!(
            "http://person:password@{}/simplefin/",
            listener.local_addr()?
        );
        let claims = Arc::new(AtomicUsize::new(0));
        let count = claims.clone();
        let downloads = Arc::new(AtomicUsize::new(0));
        let server = Router::new()
            .route(
                "/simplefin/claim/test",
                post(move || async move {
                    count.fetch_add(1, Ordering::SeqCst);
                    access
                }),
            )
            .route(
                "/simplefin/claim/used",
                post(|| async { StatusCode::FORBIDDEN }),
            )
            .route(
                "/simplefin/accounts",
                get(move |h: HeaderMap| async move {
                    assert_eq!(
                        h["authorization"],
                        format!("Basic {}", STANDARD.encode("person:password"))
                    );
                    if downloads.fetch_add(1, Ordering::SeqCst) == 0 {
                        return (StatusCode::SERVICE_UNAVAILABLE, Json(Value::Null));
                    }
                    (
                        StatusCode::OK,
                        Json(
                            json!({"accounts":[{"id":"acct","name":"Checking","transactions":[
                {"id":"one","description":"Debit","amount":"-2.50","posted":1700000000},
                {"id":"two","description":"Credit","amount":15,"posted":1700000123},
                {"id":"three","pending":true}]}],"errlist":[{"code":"con.auth","msg":"private"}]}),
                        ),
                    )
                }),
            );
        tokio::spawn(async move { axum::serve(listener, server).await.unwrap() });
        let first = service(token.clone());
        assert!(first
            .sync(&db, &http)
            .await
            .unwrap_err()
            .to_string()
            .contains("return accounts"));
        let restarted = service(token.clone());
        let report = restarted.sync(&db, &http).await?;
        assert_eq!(report["inserted"], 2);
        assert_eq!(report["posted"], 2);
        assert!(report["warning"].as_str().unwrap().contains("reconnected"));
        assert!(!report.to_string().contains("private"));
        assert_eq!(restarted.sync(&db, &http).await?["inserted"], 0);
        assert_eq!(claims.load(Ordering::SeqCst), 1);
        db.run(move |c| {
            let saved: String = c.query_row(
                "SELECT value FROM settings WHERE key LIKE 'simplefin:%'",
                [],
                |r| r.get(0),
            )?;
            assert!(!saved.contains("password") && !saved.contains(&token));
            assert_eq!(
                db::finance(c, chrono::NaiveDate::MIN)?
                    .as_array()
                    .unwrap()
                    .len(),
                2
            );
            Ok(())
        })
        .await?;
        let rejected = service(STANDARD.encode(format!("{origin}/simplefin/claim/used")));
        assert!(rejected
            .sync(&db, &http)
            .await
            .unwrap_err()
            .to_string()
            .contains("Revoke"));
        assert_eq!(claims.load(Ordering::SeqCst), 1);
        Ok(())
    }
}
