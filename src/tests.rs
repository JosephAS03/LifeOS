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
        google: None,
        simplefin: None,
        db: db::Db::open(":memory:", UTC).unwrap(),
        bot: discord::Bot::new(http.clone(), true),
        voice: None,
        updates: updates::Updates::new(http.clone(), "owner/repo".into(), None).unwrap(),
        setup_code: Some("owner-only".into()),
        preview: true,
        secure: true,
        auth_lock: Default::default(),
        http,
    }
}

async fn seed_session(state: &web::App, token: &str, role: web::Role) {
    let digest = web::session_digest(token);
    state
        .db
        .run(move |c| {
            c.execute(
                "INSERT INTO sessions VALUES(?,?,0,unixepoch()+300)",
                rusqlite::params![digest, role == web::Role::Admin],
            )?;
            Ok(())
        })
        .await
        .unwrap();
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
    seed_session(&state, "tester", web::Role::Admin).await;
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
    seed_session(&state, "test", web::Role::Admin).await;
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
async fn reminder_retry_recurrence_and_final_window() -> Result<()> {
    use axum::{routing::post, Json};
    let state = app();
    let (tx, mut rx) = tokio::sync::mpsc::unbounded_channel();
    let mock = Router::new().route(
        "/{*path}",
        post(
            move |uri: axum::http::Uri, Json(body): Json<Value>| async move {
                if uri.path() == "/announce" || uri.path() == "/fail" {
                    tx.send(("voice", body["speech"].clone())).unwrap();
                    Json(json!({"success":uri.path()=="/announce"}))
                } else {
                    if let Some(msg) = body.get("content") {
                        tx.send(("discord", msg.clone())).unwrap();
                    }
                    Json(json!({"id":"123"}))
                }
            },
        ),
    );
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await?;
    let url = format!("http://{}", listener.local_addr()?);
    tokio::spawn(async move { axum::serve(listener, mock).await.unwrap() });
    let bot = discord::Bot::mock(state.http.clone(), url.clone());
    let bad = delivery::VoiceMonkey::mock(format!("{url}/fail"));
    let voice = delivery::VoiceMonkey::mock(format!("{url}/announce"));
    let due = db::now() - 10;
    state
        .db
        .run(move |c| {
            delivery::set(c, "login", &delivery::today())?;
            c.execute_batch(
                "INSERT INTO tasks(title,category,due,decay,notified,completed) VALUES
            ('Alpha','One',unixepoch()-2700,1,3,0),('Beta','Two',unixepoch()-2700,1,3,0),
            ('Done','One',unixepoch()-2700,1,3,1),('Expired','One',unixepoch()-3600,1,0,0),
            ('Early','One',unixepoch()-2500,1,3,0),('Off','One',unixepoch()-2700,0,3,0);",
            )?;
            db::record(
                c,
                "reminders",
                &json!({"message":"Repeat me","due":due,"frequency":"daily","every":2}),
                UTC,
            )?;
            assert!(db::record(
                c,
                "reminders",
                &json!({"message":"Invalid","frequency":"daily","every":0}),
                UTC
            )
            .is_err());
            Ok(())
        })
        .await?;
    for v in [&bad, &voice, &voice] {
        delivery::dispatch(&state.db, &bot, &state.http, Some(v)).await?;
    }
    let mut received = vec![];
    while let Ok(pair) = rx.try_recv() {
        received.push(pair);
    }
    for (channel, n) in [("discord", 1), ("voice", 2)] {
        let messages = received
            .iter()
            .filter(|(c, _)| *c == channel)
            .map(|(_, m)| m.as_str().unwrap())
            .collect::<Vec<_>>();
        assert_eq!(messages.len(), 2 * n);
        assert_eq!(
            messages
                .iter()
                .filter(|s| s.ends_with("Alpha, Beta") && s.starts_with("Final reminder"))
                .count(),
            n
        );
        assert_eq!(messages.iter().filter(|s| **s == "Repeat me").count(), n);
    }
    state
        .db
        .run(move |c| {
            let r = db::snapshot(c, UTC, false)?;
            assert_eq!(r["reminders"][0]["due"], due + 2 * 86400);
            assert_eq!(r["reminders"][0]["sent"], 0);
            db::record(c, "cancel", &json!({"id":1}), UTC)?;
            assert_eq!(db::snapshot(c, UTC, false)?["reminders"], json!([]));
            Ok(())
        })
        .await
}

#[tokio::test]
async fn upgrade_preserves_existing_reminders_and_refreshes_checklist() -> Result<()> {
    let dir = tempfile::tempdir()?;
    let file = dir.path().join("old.sqlite");
    rusqlite::Connection::open(&file)?.execute_batch(
        "CREATE TABLE reminders(id INTEGER PRIMARY KEY AUTOINCREMENT,
        message TEXT NOT NULL,due INTEGER NOT NULL,sent INTEGER NOT NULL DEFAULT 0);
        INSERT INTO reminders(message,due) VALUES ('Original',500);
        CREATE VIEW checklist AS SELECT * FROM tasks;",
    )?;
    for _ in 0..2 {
        let db = db::Db::open(file.to_str().unwrap(), UTC)?;
        db.run(|c| {
            c.execute(
                "INSERT INTO tasks(title,category,due) VALUES('Past','Work',100)",
                [],
            )?;
            let s = db::snapshot(c, UTC, false)?;
            assert_eq!(s["tasks"], json!([]));
            assert_eq!(s["reminders"][0]["message"], "Original");
            assert_eq!(s["reminders"][0]["frequency"], Value::Null);
            Ok(())
        })
        .await?;
    }
    Ok(())
}

#[tokio::test]
async fn user_access_and_password_reset() -> Result<()> {
    let state = app();
    seed_session(&state, "test", web::Role::Admin).await;
    let router = web::router(state.clone());
    let admin = "lifeos=test";
    let login = json!({"username":"localtester","password":"test-only-user-pass"});
    assert_eq!(
        request(
            &router,
            "login",
            "",
            json!({"username":"user","password":"password"})
        )
        .await
        .0,
        401
    );
    let bootstrap = json!({"username":"User","password":"user"});
    let (_, cookie, setup) = request(&router, "login", "", bootstrap.clone()).await;
    assert!(cookie.is_empty() && setup["profile"] == true && setup["code"] == true);
    let mut profile = bootstrap.clone();
    profile["name"] = json!("Local Tester");
    profile["new_username"] = json!("localtester");
    profile["new_password"] = login["password"].clone();
    assert_eq!(request(&router, "login", "", profile.clone()).await.0, 403);
    profile["code"] = request(&router, "admin/user/setup", admin, json!({}))
        .await
        .2["code"]
        .clone();
    state
        .db
        .run(|c| delivery::set(c, "user_setup_until", "1"))
        .await?;
    assert_eq!(request(&router, "login", "", profile.clone()).await.0, 403);
    profile["code"] = request(&router, "admin/user/setup", admin, json!({}))
        .await
        .2["code"]
        .clone();
    profile["new_username"] = json!("Admin");
    assert_eq!(request(&router, "login", "", profile.clone()).await.0, 400);
    profile["new_username"] = json!("LocalTester");
    assert_eq!(request(&router, "login", "", profile.clone()).await.0, 200);
    assert_eq!(request(&router, "login", "", profile).await.0, 401);
    assert_eq!(request(&router, "login", "", bootstrap).await.0, 401);
    assert_eq!(
        request(&router, "admin/user/setup", admin, json!({}))
            .await
            .0,
        400
    );
    let (code, cookie, _) = request(&router, "login", "", login).await;
    assert_eq!(code, 200);
    let user = cookie.split(';').next().unwrap();
    for path in [
        "rules/create",
        "tasks/delete",
        "tasks/edit",
        "updates/install",
        "admin/user",
        "admin/user/setup",
        "integrations/discord/test",
    ] {
        assert_eq!(
            request(&router, path, user, json!({})).await.0,
            403,
            "{path}"
        );
    }
    assert_eq!(
        request(&router, "state?manage=true", user, Value::Null)
            .await
            .0,
        403
    );
    assert_eq!(
        request(&router, "tasks/create", user, json!({"titles":["Test"]}))
            .await
            .0,
        200
    );
    assert_eq!(
        request(&router, "tasks/complete", user, json!({"ids":[1]}))
            .await
            .0,
        200
    );
    assert_eq!(
        request(
            &router,
            "tasks/create",
            admin,
            json!({"titles":["Old"],"due":200})
        )
        .await
        .0,
        200
    );
    assert_eq!(
        request(&router, "tasks/complete", user, json!({"ids":[2]}))
            .await
            .0,
        400
    );
    let state = request(
        &router,
        "state?task_summary=true&balances=true",
        user,
        Value::Null,
    )
    .await
    .2;
    assert_eq!(state["role"], "user");
    assert_eq!(state["user_name"], "Local Tester");
    assert_eq!(state["user_username"], "LocalTester");
    assert_eq!(state["rules"], json!([]));
    assert!(
        state["github"].is_null()
            && state["balances"].is_object()
            && state["task_summary"].is_object()
    );
    assert_eq!(
        request(
            &router,
            "admin/user",
            admin,
            json!({"password":"replacement-test-only"})
        )
        .await
        .0,
        200
    );
    assert_eq!(request(&router, "state", user, Value::Null).await.0, 401);
    assert_eq!(
        request(&router, "state", admin, Value::Null).await.2["role"],
        "admin"
    );
    Ok(())
}

#[tokio::test]
async fn decay_and_calendar_summary() -> Result<()> {
    let tz = chrono_tz::America::New_York;
    app()
        .db
        .run(move |c| {
            c.execute_batch(
                "INSERT INTO tasks(title,category,due,decay,completed) VALUES
            ('A','Work',unixepoch()-1800,0.5,0),('B','Work',unixepoch()-1801,0.5,1),
            ('C','Work',unixepoch()-3600,0,0),('D','Home',NULL,2,0);
            INSERT INTO rules(title,category,due,decay,frequency,every,lead) VALUES
            ('E','Work',unixepoch()-7200,12,'daily',1,0);",
            )?;
            tasks::generate(c, db::now(), tz)?;
            assert_eq!(tasks::list(c, false)?.as_array().unwrap().len(), 3);
            tasks::edit(
                c,
                true,
                "edit",
                tasks::Edit {
                    ids: vec![1],
                    decay: Some(1.),
                    ..Default::default()
                },
            )?;
            assert_eq!(tasks::list(c, false)?.as_array().unwrap().len(), 2);
            assert_eq!(
                c.query_row("SELECT completed FROM tasks WHERE title='B'", [], |r| r
                    .get::<_, i64>(0))?,
                1
            );
            let day = "2024-03-10".parse()?;
            let [from, until] = db::date_bounds(day, day, tz)?;
            assert_eq!(until - from, 23 * 3600);
            c.execute(
                "INSERT INTO tasks(title,category,due,completed) VALUES
            ('Before','Home',?1-1,0),('One','Work',?1,1),('Two','work',?1+1,0),
            ('Three','Home',?2-1,1),('After','Home',?2,1)",
                [from, until],
            )?;
            let report = tasks::summary(c, day, day, tz)?;
            assert_eq!(report["all"], json!({"completed":2,"total":3}));
            assert_eq!(report["categories"][1]["total"], 2);
            assert!(tasks::summary(c, day.succ_opt().unwrap(), day, tz).is_err());
            Ok(())
        })
        .await
}

#[test]
fn hourly_calendar_handles_short_and_repeated_days() -> Result<()> {
    let tz = chrono_tz::America::New_York;
    let day = |date| calendar::range(&json!({"from":date,"to":date}), tz);
    let [start, end] = day("2027-03-14")?;
    assert_eq!(end - start, 23 * 3600);
    let gap: calendar::Event = serde_json::from_value(json!({
        "title":"Gap","start":"2027-03-14T02:00","finish":"2027-03-14T03:00"
    }))?;
    assert!(gap.times(tz).is_err());
    let [start, end] = day("2027-11-07")?;
    assert_eq!(end - start, 25 * 3600);
    let mut event: calendar::Event = serde_json::from_value(json!({
        "title":"First hour","start":"2027-11-07T01:00","finish":"2027-11-07T01:00",
        "finish_at":start+7200
    }))?;
    assert_eq!(event.times(tz)?, [start + 3600, start + 7200]);
    event.start_at = Some(start + 7200);
    event.finish = "2027-11-07T02:00".into();
    assert_eq!(event.times(tz)?, [start + 7200, start + 10800]);
    Ok(())
}

#[tokio::test]
async fn calendar_for_both_roles() -> Result<()> {
    let mut state = app();
    state.db = db::Db::open(":memory:", chrono_tz::America::New_York)?;
    for (id, role) in [("test", web::Role::User), ("owner", web::Role::Admin)] {
        seed_session(&state, id, role).await;
    }
    let router = web::router(state.clone());
    let user = "lifeos=test";
    for path in [
        "admin/google/connect",
        "admin/google/finish",
        "admin/google/disconnect",
        "admin/health/key",
        "admin/sessions/end",
    ] {
        assert_eq!(request(&router, path, user, json!({})).await.0, 403);
    }
    let mut event =
        json!({"title":"Conference","start":"2026-03-08","finish":"2026-03-08","all_day":true});
    assert_eq!(
        request(&router, "calendar/save", "", event.clone()).await.0,
        401
    );
    let saved = request(&router, "calendar/save", user, event.clone()).await;
    assert_eq!(saved.0, 200);
    let args = json!({"date":"2026-03-25"});
    let result = request(&router, "calendar/month", "lifeos=owner", args.clone())
        .await
        .2;
    let item = &result["items"][0];
    assert_eq!(
        item["finish"].as_i64().unwrap() - item["due"].as_i64().unwrap(),
        23 * 3600
    );
    event["id"] = item["id"].clone();
    event["start"] = json!("2026-03-08T02:30");
    event["finish"] = json!("2026-03-08T11:30");
    event["all_day"] = json!(false);
    assert_eq!(
        request(&router, "calendar/save", user, event.clone())
            .await
            .0,
        400
    );
    event["start"] = json!("2026-03-08T09:30");
    assert_eq!(
        request(&router, "calendar/save", user, event.clone())
            .await
            .0,
        200
    );
    let existing = request(&router, "calendar/month", user, args.clone())
        .await
        .2;
    assert_eq!(existing["items"].as_array().unwrap().len(), 1);
    assert_eq!(existing["items"][0]["all_day"], 0);
    assert_eq!(
        request(
            &router,
            "calendar/remove",
            user,
            json!({"id":saved.2["id"]})
        )
        .await
        .0,
        200
    );
    assert_eq!(
        request(&router, "calendar/month", user, args).await.2["items"],
        json!([])
    );
    assert_eq!(
        request(&router, "admin/sessions/end", "lifeos=owner", json!({}))
            .await
            .0,
        200
    );
    assert_eq!(request(&router, "state", user, Value::Null).await.0, 401);
    Ok(())
}

#[tokio::test]
async fn calendar_projection_excludes_hidden_and_preserves_cursors() -> Result<()> {
    app().db.run(|c|{
        let today=db::day(UTC);
        let start=db::now()+86400;
        c.execute("INSERT INTO rules(title,category,due,decay,frequency,every,lead) VALUES('Planned','Test',?,12,'daily',1,0)",[start])?;
        c.execute("INSERT INTO reminders(message,due,frequency,every) VALUES('Call',?,'daily',1)",[start])?;
        c.execute("INSERT INTO tasks(title,category,due) VALUES('Hidden','Test',?)",[start])?;
        c.execute("INSERT INTO task_overrides VALUES('task:1',?),('1:'||?1,?1)",[start])?;
        let [from,_]=db::date_bounds(today,today,UTC)?;
        let items=calendar::month(c,[from,start+2*86400],UTC)?;
        assert_eq!(items.iter().filter(|i|i["kind"]=="task").count(),1);
        assert_eq!(items.iter().filter(|i|i["kind"]=="reminder").count(),2);
        assert_eq!(c.query_row("SELECT due FROM rules",[],|r|r.get::<_,i64>(0))?,start);
        assert_eq!(c.query_row("SELECT count(*) FROM tasks",[],|r|r.get::<_,i64>(0))?,1);
        Ok(())
    }).await
}

#[tokio::test]
async fn linked_sessions_survive_restart_but_are_device_scoped() -> Result<()> {
    let dir = tempfile::tempdir()?;
    let path = dir.path().join("test.sqlite");
    let open = || {
        let mut state = app();
        state.db = db::Db::open(path.to_str().unwrap(), UTC).unwrap();
        state
    };
    let linked = {
        let state = open();
        seed_session(&state, "owner", web::Role::Admin).await;
        let router = web::router(state);
        let admin = "lifeos=owner";
        let code = request(&router, "admin/user/setup", admin, json!({}))
            .await
            .2;
        let (status,ordinary,_)=request(&router,"login","",json!({
            "username":"User","password":"user","new_password":"test-user-account","name":"Test",
            "new_username":"tester","code":code["code"]
        })).await;
        assert_eq!(status, 200);
        let link = json!({"action":"link","password":"test-user-account"});
        assert_eq!(
            request(&router, "accounts", &ordinary, link.clone())
                .await
                .0,
            403
        );
        assert_eq!(
            request(
                &router,
                "accounts",
                admin,
                json!({"action":"link","password":"wrong"})
            )
            .await
            .0,
            403
        );
        let (status, cookie, _) = request(&router, "accounts", admin, link).await;
        assert_eq!(status, 200);
        assert_eq!(request(&router, "state", admin, Value::Null).await.0, 401);
        assert_eq!(
            request(&router, "accounts", &ordinary, json!({"action":"switch"}))
                .await
                .0,
            403
        );
        cookie
    };
    let state = open();
    let router = web::router(state.clone());
    let user = request(&router, "state", &linked, Value::Null).await.2;
    assert_eq!(user["role"], "user");
    assert_eq!(user["linked"], true);
    assert_eq!(
        request(&router, "admin/sessions/end", &linked, json!({}))
            .await
            .0,
        403
    );
    let switch = json!({"action":"switch"});
    let (status, admin, _) = request(&router, "accounts", &linked, switch.clone()).await;
    assert_eq!(status, 200);
    assert_eq!(request(&router, "state", &linked, Value::Null).await.0, 401);
    assert_eq!(
        request(&router, "state", &admin, Value::Null).await.2["role"],
        "admin"
    );
    let unlinked = request(&router, "accounts", &admin, json!({"action":"unlink"}))
        .await
        .1;
    assert_eq!(request(&router, "accounts", &unlinked, switch).await.0, 403);
    state
        .db
        .run(|c| {
            c.execute("UPDATE sessions SET expires=1", [])?;
            Ok(())
        })
        .await?;
    assert_eq!(
        request(&router, "state", &unlinked, Value::Null).await.0,
        401
    );
    Ok(())
}

#[tokio::test]
async fn projects_hierarchy_permissions_and_resources() -> Result<()> {
    let state = app();
    seed_session(&state, "owner", web::Role::Admin).await;
    seed_session(&state, "regular", web::Role::User).await;
    let router = web::router(state);
    let change = |p| request(&router, "spaces", "lifeos=regular", p);
    let mut org = json!({"action":"save","kind":"organization","name":"Studio","color":"#16825C"});
    assert_eq!(change(org.clone()).await.2["id"], 1);
    org["parent"] = json!(1);
    org["name"] = json!("Team");
    assert_eq!(change(org.clone()).await.2["id"], 2);
    org["parent"] = json!(2);
    org["id"] = json!(1);
    assert_eq!(change(org.clone()).await.0, 400);
    let project =
        json!({"action":"save","kind":"project","name":"Launch","color":"#056AE0","parent":2});
    assert_eq!(change(project).await.2["id"], 3);
    org["parent"] = json!(3);
    assert_eq!(change(org.clone()).await.0, 400);
    org["color"] = json!("invalid");
    org["parent"] = Value::Null;
    assert_eq!(change(org).await.0, 400);
    for kind in ["document", "link", "announcement"] {
        let mut p = json!({"action":"post","kind":kind,"title":"Reference","space_id":3,"url":"javascript:alert(1)"});
        if kind != "announcement" {
            assert_eq!(change(p.clone()).await.0, 400);
        }
        p["url"] = json!("https://example.org/docs");
        assert_eq!(change(p).await.0, 200);
    }
    let posts = request(&router, "state?spaces=true", "lifeos=regular", Value::Null)
        .await
        .2;
    assert_eq!(posts["posts"].as_array().unwrap().len(), 3);
    assert_eq!(change(json!({"action":"archive","id":3})).await.0, 200);
    let task = json!({"titles":["Draft"],"space_id":3});
    assert_eq!(
        request(&router, "tasks/create", "lifeos=regular", task.clone())
            .await
            .0,
        400
    );
    let restore = json!({"action":"restore","id":3});
    assert_eq!(change(restore.clone()).await.0, 403);
    assert_eq!(
        request(&router, "spaces", "lifeos=owner", restore).await.0,
        200
    );
    assert_eq!(
        request(&router, "tasks/create", "lifeos=regular", task)
            .await
            .0,
        200
    );
    assert_eq!(
        request(
            &router,
            "tasks/assign",
            "lifeos=regular",
            json!({"ids":[1],"space_id":2})
        )
        .await
        .0,
        200
    );
    assert_eq!(
        request(&router, "state", "lifeos=regular", Value::Null)
            .await
            .2["tasks"][0]["space_id"],
        2
    );
    Ok(())
}

#[tokio::test]
async fn calendar_report_counts_overlaps_and_projects_without_repeating_history() -> Result<()> {
    let state = app();
    seed_session(&state, "owner", web::Role::Admin).await;
    let router = web::router(state.clone());
    let post = |p: &'static str, input| request(&router, p, "lifeos=owner", input);
    assert_eq!(
        post(
            "spaces",
            json!({"action":"save","kind":"project","name":"Trip","color":"#228877"})
        )
        .await
        .0,
        200
    );
    for (start, finish, all_day) in [
        ("2024-02-28T22:30", "2024-02-29T02:30", false),
        ("2024-02-29", "2024-03-02", true),
    ] {
        assert_eq!(
            post(
                "calendar/save",
                json!({"title":"Trip","start":start,"finish":finish,"all_day":all_day,"space_id":1})
            )
            .await
            .0,
            200
        );
    }
    let date = db::timestamp("2024-02-29T00:00:00Z")?;
    state.db.run(move|c|{
        tasks::edit(c,true,"create",serde_json::from_value(json!({"titles":["Pack"],"space_id":1,"due":date}))?)?;
        tasks::generate(c,date,UTC)?;
        assert_eq!(tasks::list(c,true)?[0]["space_id"],1);
        c.execute("UPDATE tasks SET completed=1",[])?;
        c.execute("INSERT INTO reminders(message,due,sent,frequency,space_id) VALUES('Train',?,1,'daily',1)",[date])?;
        c.execute("UPDATE reminders SET due=due+86400,sent=0",[])?;
        Ok(())
    }).await?;
    assert_eq!(
        post("spaces", json!({"action":"archive","id":1})).await.0,
        200
    );
    let range = json!({"from":"2024-02-29","to":"2024-02-29","summary":true});
    let result = post("calendar/range", range).await.2;
    assert_eq!(
        result["rows"],
        json!([{"events":2,"all_day":1,"seconds":9000,"space_id":1,"tasks":1,"done":1,"planned":0,"reminders":1}])
    );
    assert!(!result.to_string().contains("Pack"));
    assert_eq!(
        post(
            "calendar/range",
            json!({"from":"2024-03-01","to":"2024-02-28"})
        )
        .await
        .0,
        400
    );
    Ok(())
}

#[tokio::test]
async fn large_apple_exports_and_batching() -> Result<()> {
    let mut state = app();
    state.preview = false;
    seed_session(&state, "owner", web::Role::Admin).await;
    let router = web::router(state.clone());
    let key = request(
        &router,
        "admin/health/key",
        "lifeos=owner",
        json!({"action":"generate"}),
    )
    .await
    .2;
    let token = key["token"].as_str().unwrap();
    let upload = |token: &str, body: Body| {
        router.clone().oneshot(
            Request::builder()
                .method("POST")
                .uri("/health/auto-export")
                .header("authorization", format!("Bearer {token}"))
                .body(body)
                .unwrap(),
        )
    };
    let extra = json!({"name":"unsupported","data":[{"note":"x".repeat(3 * 1024 * 1024)}]});
    let steps = json!({"name":"step_count","data":[{"date":"2026-04-01","qty":123}]});
    let large = json!({"data":{"metrics":[extra,steps]}}).to_string();
    let response = upload(token, Body::from(large.clone())).await?;
    assert_eq!(response.status(), 200);
    let outcome: Value = serde_json::from_slice(&to_bytes(response.into_body(), 1024).await?)?;
    assert_eq!(outcome, json!({"updated":1,"skipped":1}));
    assert_eq!(
        upload(&"z".repeat(64), Body::from(large.clone()))
            .await?
            .status(),
        401
    );
    let other = Request::builder()
        .method("POST")
        .uri("/health/import")
        .body(Body::from(large))?;
    assert_eq!(router.clone().oneshot(other).await?.status(), 413);
    let skipped = json!({"metrics":[extra]}).to_string();
    assert_eq!(upload(token, Body::from(skipped)).await?.status(), 200);
    let repeated = json!({"metrics":[steps,steps]}).to_string();
    assert_eq!(upload(token, Body::from(repeated)).await?.status(), 400);
    let over = upload(token, Body::from(vec![b' '; 32 * 1024 * 1024 + 1])).await?;
    assert_eq!(over.status(), 413);
    let error: Value = serde_json::from_slice(&to_bytes(over.into_body(), 1024).await?)?;
    assert!(error["error"].as_str().unwrap().contains("Batch Requests"));
    state
        .db
        .run(|c| {
            assert_eq!(db::summary(c, "2026-04-01".parse()?, UTC)?["steps"], 123.0);
            assert_eq!(delivery::get(c, "apple_count")?.as_deref(), Some("1"));
            Ok(())
        })
        .await
}

#[tokio::test]
async fn apple_import_revocation_and_daily_replacement() -> Result<()> {
    let mut state = app();
    state.preview = false;
    seed_session(&state, "owner", web::Role::Admin).await;
    let router = web::router(state.clone());
    let admin = "lifeos=owner";
    let key = request(
        &router,
        "admin/health/key",
        admin,
        json!({"action":"generate"}),
    )
    .await
    .2;
    let token = key["token"].as_str().unwrap();
    let upload = |token: &str, steps: i64| {
        let data = json!({"data":{"metrics":[
            {"name":"step_count","data":[{"date":"2026-03-08 00:00:00 -0500","qty":steps}]},
            {"name":"sleep_analysis","data":[{"date":"2026-03-08","totalSleep":7.5}]},
            {"name":"heart_rate","data":[{"date":"2026-03-08","Avg":72}]},
            {"name":"resting_heart_rate","data":[{"date":"2026-03-08","qty":60}]}]}});
        router.clone().oneshot(
            Request::builder()
                .method("POST")
                .uri("/health/auto-export")
                .header("authorization", format!("Bearer {token}"))
                .body(Body::from(data.to_string()))
                .unwrap(),
        )
    };
    assert_eq!(upload("invalid", 12).await?.status(), 401);
    for steps in [200, 200, 350] {
        assert_eq!(upload(token, steps).await?.status(), 200);
    }
    state
        .db
        .run(|c| {
            let s = db::summary(c, "2026-03-08".parse()?, UTC)?;
            assert_eq!(s["steps"], 350.0);
            assert_eq!(s["sleep"], 7.5);
            assert_eq!(s["pulse"], 72.0);
            assert_eq!(s["resting_pulse"], 60.0);
            Ok(())
        })
        .await?;
    assert!(!request(&router, "state", admin, Value::Null)
        .await
        .2
        .to_string()
        .contains(token));
    assert_eq!(
        request(
            &router,
            "admin/health/key",
            admin,
            json!({"action":"revoke"})
        )
        .await
        .0,
        200
    );
    assert_eq!(upload(token, 900).await?.status(), 401);
    Ok(())
}

#[tokio::test]
async fn override_only_todays_occurrences() -> Result<()> {
    let state = app();
    seed_session(&state, "admin", web::Role::Admin).await;
    seed_session(&state, "test", web::Role::User).await;
    let day = db::day(UTC);
    let [start, end] = db::date_bounds(day, day, UTC)?;
    state
        .db
        .run(move |c| {
            c.execute(
                "INSERT INTO tasks(title,category,due,completed) VALUES
            ('Current','Home',?1,0),('Done','Home',?1,1),('Tomorrow','Home',?2,0)",
                [start, end],
            )?;
            c.execute(
                "INSERT INTO rules(title,category,due,decay,frequency,every,lead)
            VALUES('Later','Home',?,2,'daily',1,0)",
                [end - 1],
            )?;
            Ok(())
        })
        .await?;
    let router = web::router(state.clone());
    assert_eq!(
        request(&router, "state?overrides=true", "lifeos=test", Value::Null)
            .await
            .0,
        403
    );
    assert_eq!(
        request(
            &router,
            "tasks/override",
            "lifeos=test",
            json!({"day":day,"keys":["task:1"],"skip":true})
        )
        .await
        .0,
        403
    );
    let cookie = "lifeos=admin";
    let items = request(&router, "state?overrides=true", cookie, Value::Null)
        .await
        .2;
    let items = items["overrides"].as_array().unwrap();
    assert_eq!(items.len(), 2);
    let mut input = json!({"day":day,"keys":["task:1","task:3"],"skip":true});
    assert_eq!(
        request(&router, "tasks/override", cookie, input.clone())
            .await
            .0,
        400
    );
    input["keys"] = json!(["task:1", items[1]["key"]]);
    assert_eq!(
        request(&router, "tasks/override", cookie, input.clone())
            .await
            .0,
        200
    );
    state
        .db
        .run(move |c| {
            tasks::generate(c, end - 1, UTC)?;
            tasks::generate(c, end + 86400, UTC)?;
            assert_eq!(
                tasks::summary(c, day, day, UTC)?["all"],
                json!({"total":1,"completed":1})
            );
            let tomorrow = day.succ_opt().unwrap();
            assert_eq!(
                tasks::summary(c, tomorrow, tomorrow, UTC)?["all"]["total"],
                2
            );
            assert_eq!(
                c.query_row(
                    "SELECT count(*) FROM checklist WHERE title='Later'",
                    [],
                    |r| r.get::<_, i64>(0)
                )?,
                1
            );
            Ok(())
        })
        .await?;
    input["skip"] = json!(false);
    assert_eq!(
        request(&router, "tasks/override", cookie, input).await.0,
        200
    );
    assert_eq!(
        request(&router, "state?task_summary=true", cookie, Value::Null)
            .await
            .2["task_summary"]["all"]["total"],
        3
    );
    Ok(())
}

#[tokio::test]
async fn checklist_and_rules() {
    let state = app();
    seed_session(&state, "test", web::Role::Admin).await;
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
