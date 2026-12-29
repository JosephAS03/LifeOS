use super::*;
use axum::{
    body::{to_bytes, Body},
    http::Request,
    Router,
};
use chrono_tz::UTC;
use serde_json::{json, Value};
use tower::ServiceExt;

fn app() -> web::App {
    let http = reqwest::Client::new();
    web::App {
        simplefin: None,
        db: db::Db::open(":memory:", UTC).unwrap(),
        bot: discord::Bot::new(http.clone(), true),
        voice: None,
        updates: updates::Updates::new(http.clone(), "owner/repo".into(), None).unwrap(),
        setup_code: Some("owner-only".into()),
        preview: true,
        secure: true,
        sessions: Default::default(),
        auth_lock: Default::default(),
        http,
    }
}

async fn request(app: &Router, path: &str, cookie: &str, body: Value) -> (u16, String, Value) {
    let r = Request::builder()
        .method(if body.is_null() { "GET" } else { "POST" })
        .uri(format!("/api/{path}"))
        .header("Content-Type", "application/json")
        .header("Cookie", cookie)
        .header("x-lifeos", "console")
        .body(Body::from(body.to_string()))
        .unwrap();
    let res = app.clone().oneshot(r).await.unwrap();
    let status = res.status().as_u16();
    let cookie = res
        .headers()
        .get("set-cookie")
        .map(|s| s.to_str().unwrap().to_string())
        .unwrap_or_default();
    let bytes = to_bytes(res.into_body(), usize::MAX).await.unwrap();
    (status, cookie, serde_json::from_slice(&bytes).unwrap())
}

#[tokio::test]
async fn install_requires_auth_confirmation_and_an_available_release() {
    let mut state = app();
    state
        .sessions
        .lock()
        .unwrap()
        .insert("tester".into(), db::now() + 120);
    let preview = web::router(state.clone());
    let path = "updates/install";
    let cookie = "lifeos=tester";
    let request_body = json!({"confirm":true,"version":"1.0.4"});
    assert_eq!(
        request(&preview, path, "", request_body.clone()).await.0,
        401
    );
    assert_eq!(
        request(&preview, path, cookie, request_body.clone())
            .await
            .0,
        403
    );
    state.preview = false;
    let app = web::router(state);
    assert_eq!(
        request(
            &app,
            path,
            cookie,
            json!({"confirm":false,"version":"1.0.4"})
        )
        .await
        .0,
        403
    );
    assert_eq!(request(&app, path, cookie, request_body).await.0, 400);
}

#[tokio::test]
async fn integration_tests_are_private_and_use_configured_destinations() -> Result<()> {
    use axum::{routing::post, Json};
    let mut state = app();
    let cookie = "lifeos=test";
    state
        .sessions
        .lock()
        .unwrap()
        .insert("test".into(), db::now() + 300);
    let discord_path = "integrations/discord/test";
    let voice_path = "integrations/voice-monkey/test";
    let preview = web::router(state.clone());
    for path in [discord_path, voice_path] {
        assert_eq!(request(&preview, path, "", json!({})).await.0, 401);
        assert_eq!(request(&preview, path, cookie, json!({})).await.0, 403);
    }
    state.preview = false;
    let empty = web::router(state.clone());
    for path in [discord_path, voice_path] {
        assert_eq!(request(&empty, path, cookie, json!({})).await.0, 409);
    }
    let (tx, mut rx) = tokio::sync::mpsc::unbounded_channel();
    let mock = Router::new().route(
        "/{*path}",
        post(
            move |uri: axum::http::Uri, Json(data): Json<Value>| async move {
                tx.send((uri.to_string(), data)).unwrap();
                match uri.path() {
                    "/announce" => Json(json!({"success":true})),
                    "/reject" => Json(json!({"success":false,"message":"fake-secret"})),
                    _ => Json(json!({"id":"123"})),
                }
            },
        ),
    );
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
    let endpoint = format!("http://{}", listener.local_addr()?);
    tokio::spawn(async move { axum::serve(listener, mock).await.unwrap() });
    state.bot = discord::Bot::mock(state.http.clone(), endpoint.clone());
    state.voice = Some(delivery::VoiceMonkey::mock(format!("{endpoint}/announce")));
    let api = web::router(state.clone());
    let payload = json!({"device":"other","recipient_id":"other","message":"arbitrary"});
    assert_eq!(
        request(&api, discord_path, cookie, payload.clone()).await.0,
        200
    );
    assert_eq!(rx.try_recv()?.1["recipient_id"], "999");
    let (path, message) = rx.try_recv()?;
    assert_eq!(path, "/channels/123/messages");
    assert!(message["content"]
        .as_str()
        .unwrap()
        .starts_with("LifeOS test:"));
    assert!(rx.try_recv().is_err());
    assert_eq!(request(&api, voice_path, cookie, payload).await.0, 200);
    let (path, message) = rx.try_recv()?;
    assert_eq!(path, "/announce");
    assert_eq!(message["device"], "speaker");
    assert_eq!(message["token"], "fake-secret");
    assert!(message["speech"]
        .as_str()
        .unwrap()
        .contains("test announcement"));
    assert!(rx.try_recv().is_err());
    state.voice = Some(delivery::VoiceMonkey::mock(format!("{endpoint}/reject")));
    let (status, _, result) = request(&web::router(state), voice_path, cookie, json!({})).await;
    assert_eq!(status, 502);
    assert!(!result.to_string().contains("fake-secret"));
    Ok(())
}

#[tokio::test]
async fn setup_is_mandatory_and_session_expires_on_logout() {
    let state = app();
    let app = web::router(state.clone());
    assert_eq!(request(&app, "state", "", Value::Null).await.0, 401);
    let initial = json!({"username":"admin","password":"password"});
    let (_, cookie, data) = request(&app, "login", "", initial.clone()).await;
    assert!(cookie.is_empty() && data["change"] == true && data["code"] == true);
    let mut input = initial.clone();
    input["new_password"] = json!("local-test-example");
    assert_eq!(request(&app, "login", "", input.clone()).await.0, 403);
    input["code"] = json!("owner-only");
    let (status, cookie, _) = request(&app, "login", "", input).await;
    assert_eq!(status, 200);
    assert!(cookie.contains("HttpOnly") && cookie.contains("Secure"));
    assert_eq!(request(&app, "state", &cookie, Value::Null).await.0, 200);
    assert_eq!(request(&app, "logout", &cookie, json!({})).await.0, 200);
    assert_eq!(request(&app, "state", &cookie, Value::Null).await.0, 401);
    assert_eq!(request(&app, "login", "", initial).await.0, 401);
    assert_eq!(
        request(
            &app,
            "login",
            "",
            json!({"username":"admin","password":"local-test-example"})
        )
        .await
        .0,
        200
    );
}

#[tokio::test]
async fn checklist_and_rules() {
    let state = app();
    state
        .sessions
        .lock()
        .unwrap()
        .insert("test".to_string(), db::now() + 300);
    let router = web::router(state);
    let send = |p: &'static str, b| request(&router, p, "lifeos=test", b);
    let r = send(
        "tasks/create",
        json!({"titles":["A","B"],"due":db::now()-50000}),
    )
    .await;
    assert_eq!(r.0, 200);
    assert_eq!(send("tasks/complete", json!({"ids":[1]})).await.0, 200);
    assert_eq!(send("state", Value::Null).await.2["tasks"], json!([]));
    let managed = send("state?manage=true", Value::Null).await.2;
    assert_eq!(managed["tasks"][0]["completed"], 1);
    assert_eq!(managed["tasks"][1]["visible"], 0);
    let due = db::now() + 10;
    assert_eq!(
        send(
            "rules/create",
            json!({"titles":["C","D"],"category":"One","due":due})
        )
        .await
        .0,
        200
    );
    assert_eq!(
        send("rules/edit", json!({"ids":[1,2],"due":due})).await.0,
        200
    );
    assert_eq!(send("rules/clear", json!({})).await.2["count"], 2);
    let snapshot = send("state", Value::Null).await.2;
    assert_eq!(snapshot["rules"], json!([]));
    assert_eq!(snapshot["tasks"].as_array().unwrap().len(), 2);
    assert_eq!(send("tasks/complete", json!({"ids":[3,4]})).await.0, 200);
    assert_eq!(send("tasks/reopen", json!({"ids":[3,456]})).await.0, 400);
    assert_eq!(
        send("state", Value::Null).await.2["tasks"][0]["completed"],
        1
    );
}
#[tokio::test]
async fn all_discord_commands_share_console_state() -> Result<()> {
    let db = app().db;
    db.run(|c|{
        let cmd=|name:&str,p:Value|discord::command(c,UTC,&json!({"name":name,"options":p.as_object().unwrap().iter().map(|(k,v)|json!({"name":k,"value":v})).collect::<Vec<_>>()}));
        db::record(c,"finance",&json!({"date":db::day(UTC),"amount":2.50,"name":"Coffee"}),UTC)?;
        let payload=json!({"source":"phone","records":[{"type":"step_count","value":101,"start_at":chrono::Utc::now().to_rfc3339()}]});
        assert_eq!(db::bridge_import(c,&payload,UTC)?["inserted"],1);
        assert_eq!(db::bridge_import(c,&payload,UTC)?["inserted"],0);
        assert!(cmd("task-add",json!({"title":"Review"}))?.contains("#1"));
        assert!(cmd("today",json!({}))?.contains("Review"));
        cmd("task-snooze",json!({"id":1,"minutes":30}))?;
        cmd("task-done",json!({"id":1}))?;
        assert!(!cmd("today",json!({}))?.contains("Review"));
        cmd("mood",json!({"category":"Happy"}))?;
        assert!(cmd("moment",json!({"at":chrono::Utc::now().to_rfc3339()}))?.contains("Happy"));
        assert!(cmd("health-summary",json!({}))?.contains("101"));
        assert!(cmd("finance-recent",json!({}))?.contains("Coffee"));
        cmd("message-me",json!({"message":"Hi"}))?;
        let data=db::snapshot(c,UTC,false)?;
        assert_eq!(data["reminders"][0]["message"],"Hi");
        assert_eq!(data["tasks"][0]["completed"],1);
        Ok(())
    }).await
}
