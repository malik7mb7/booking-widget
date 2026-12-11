// End to end: real PHP servers, a fake Google. See tests/fake-google.js for what that does and does not prove.
import test from "node:test";
import assert from "node:assert/strict";
import { execFile, spawn } from "node:child_process";
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from "node:fs";
import { request } from "node:http";
import { join } from "node:path";
import { PHP, ROOT, freePort, php, setup } from "./harness.js";

let counter = 0;
const requestId = () => `test-request-${String(++counter).padStart(8, "0")}`;

const get = async (env, query, headers = {}, base = env.url) => {
  const response = await fetch(`${base}/api.php?${query}`, { headers });
  return { status: response.status, headers: response.headers, body: await response.json() };
};
const post = async (env, body, headers = {}, base = env.url) => {
  const response = await fetch(`${base}/api.php?action=book`, {
    method: "POST",
    headers: { "Content-Type": "application/json", ...headers },
    body: typeof body === "string" ? body : JSON.stringify(body),
  });
  return { status: response.status, headers: response.headers, body: await response.json() };
};
// A date a few days ahead, so that "now" never removes any time from it.
const freeDate = async (env) => (await get(env, "action=config")).body.dates[3];
const slotsOf = async (env, date, service = "cut") => (await get(env, `action=slots&service=${service}&date=${date}`)).body.slots;
const booking = (start, extra = {}) => ({
  service: "cut", start, name: "سارة الأحمد", phone: "0790000123", note: "", lang: "ar", consent: true, requestId: requestId(), ...extra,
});
const phones = (n) => `07900002${String(n).padStart(2, "0")}`;

/** Give each test its own servers and fake calendar. */
const withEnv = (options, run) => async () => {
  const env = await setup(options);
  try {
    await run(env);
  } finally {
    await env.close();
  }
};

test("config tells the widget what it needs and nothing private", withEnv({}, async (env) => {
  const { status, body, headers } = await get(env, "action=config");
  assert.equal(status, 200);
  assert.deepEqual(Object.keys(body).sort(), ["arabicMonths", "business", "dates", "privacyUrl", "services", "timezone"]);
  assert.equal(body.arabicMonths, "levant");
  assert.equal(body.timezone, "Asia/Amman");
  assert.equal(body.dates.length >= 10, true);
  assert.equal(headers.get("cache-control"), "no-store");
  assert.doesNotMatch(JSON.stringify(body), /example\.com|key\.json|962790000000/);
}));

test("booking creates one event with the reminder link, and the time disappears", withEnv({}, async (env) => {
  const date = await freeDate(env);
  const slots = await slotsOf(env, date);
  assert.equal(slots.length, 16);
  assert.equal(slots[0].start, `${date}T09:00:00+03:00`);

  const answer = await post(env, booking(slots[2].start, { phone: "٠٧٩٠٠٠٠١٢٣", note: "أول زيارة" }));
  assert.equal(answer.status, 201, JSON.stringify(answer.body));
  assert.deepEqual(Object.keys(answer.body).sort(), ["ok", "start", "whatsappUrl"]);
  assert.match(answer.body.whatsappUrl, /^https:\/\/wa\.me\/962790000000\?text=/);

  const [event] = env.google.state.events.values();
  assert.equal(event.summary, "قص شعر - سارة الأحمد");
  assert.match(event.description, /\+962790000123/);
  assert.match(event.description, /https:\/\/wa\.me\/962790000123\?text=%D9%85/);
  assert.deepEqual(event.start, { dateTime: slots[2].start, timeZone: "Asia/Amman" });
  assert.equal(event.end.dateTime, `${date}T10:30:00+03:00`);
  assert.match(event.extendedProperties.private.bookingPhone, /^[0-9a-f]{64}$/);
  assert.equal(event.attendees, undefined);

  const after = await slotsOf(env, date);
  assert.equal(after.length, 15);
  assert.equal(after.some((s) => s.start === slots[2].start), false);
  // A longer service must not overlap the new appointment.
  assert.equal((await slotsOf(env, date, "color")).some((s) => ["09:00", "09:30", "10:00"].includes(s.time)), false);
}));

test("the service account signs in with the documented claims, once", withEnv({}, async (env) => {
  const date = await freeDate(env);
  await slotsOf(env, date);
  await slotsOf(env, date);
  const { claims, tokens } = env.google.state;
  assert.equal(tokens, 1, "the access token is cached");
  assert.equal(claims.iss, "booking@example.iam.gserviceaccount.com");
  assert.equal(claims.aud, `${env.google.url}/token`);
  assert.equal(claims.scope, "https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy");
  assert.equal(claims.exp - claims.iat, 3600);
}));

test("busy time added by the owner and the buffer are respected", withEnv({ config: { buffer_minutes: 30 } }, async (env) => {
  const date = await freeDate(env);
  env.google.state.extraBusy.push({ start: `${date}T09:00:00Z`, end: `${date}T10:00:00Z` }); // 12:00-13:00 in Amman
  const times = (await slotsOf(env, date)).map((s) => s.time);
  assert.deepEqual(times.filter((t) => t >= "11:00" && t <= "13:30"), ["11:00", "13:30"]);
  const answer = await post(env, booking(`${date}T11:30:00+03:00`));
  assert.deepEqual([answer.status, answer.body.error], [409, "slot_taken"]);
}));

for (const [label, second] of [["the same time", "09:00"], ["overlapping times of different services", "09:30"]]) {
  test(`concurrent requests for ${label}: exactly one wins`, withEnv({ servers: 6 }, async (env) => {
    const date = await freeDate(env);
    env.google.state.delay = 100; // every call is slow, so without the lock all would see the time as free
    const answers = await Promise.all(env.urls.map((url, i) => {
      const odd = second !== "09:00" && i % 2 === 1;
      const start = `${date}T${odd ? second : "09:00"}:00+03:00`;
      // For the overlap case, odd requests start at 09:30 and the others book 90 minutes from 09:00.
      const service = second !== "09:00" && !odd ? "color" : "cut";
      return post(env, booking(start, { service, phone: phones(i) }), {}, url);
    }));
    assert.deepEqual(answers.map((a) => a.status).sort(), [201, 409, 409, 409, 409, 409], JSON.stringify(answers.map((a) => a.body)));
    assert.equal(env.google.state.events.size, 1);
  }));
}

test("the same request sent again does not create a second event", withEnv({ servers: 4 }, async (env) => {
  const date = await freeDate(env);
  const body = booking(`${date}T09:00:00+03:00`);
  env.google.state.delay = 100;
  const answers = await Promise.all(env.urls.map((url) => post(env, body, {}, url)));
  assert.deepEqual(answers.map((a) => a.status).sort(), [200, 200, 200, 201]);
  assert.equal(env.google.state.events.size, 1);
  // The same request id with another number is a different booking, and the time is taken.
  assert.equal((await post(env, { ...body, phone: "0790000999" })).status, 409);
}));

test("an event the owner deleted is not brought back by a retry", withEnv({}, async (env) => {
  const date = await freeDate(env);
  const body = booking(`${date}T09:00:00+03:00`);
  assert.equal((await post(env, body)).status, 201);
  env.google.state.events.values().next().value.status = "cancelled";
  assert.equal((await post(env, body)).status, 409);
  assert.equal((await post(env, booking(body.start))).status, 201, "the time is free for a new booking");
}));

test("a lost answer from Google after saving is reported as success", withEnv({}, async (env) => {
  const date = await freeDate(env);
  env.google.state.failInsert = "lost";
  assert.equal((await post(env, booking(`${date}T09:00:00+03:00`))).status, 201);
  assert.equal(env.google.state.events.size, 1);
}));

test("when Google refuses the event the visitor is told, without details", withEnv({}, async (env) => {
  const date = await freeDate(env);
  env.google.state.failInsert = "refused";
  const answer = await post(env, booking(`${date}T09:00:00+03:00`));
  assert.deepEqual([answer.status, answer.body], [502, { error: "calendar_unavailable" }]);
  assert.equal(env.google.state.events.size, 0);
}));

test("a calendar that is not shared is never treated as free", withEnv({}, async (env) => {
  const date = await freeDate(env);
  env.google.state.freeBusyError = "notFound";
  const slots = await get(env, `action=slots&service=cut&date=${date}`);
  assert.deepEqual([slots.status, slots.body], [502, { error: "calendar_unavailable" }]);
  assert.equal((await post(env, booking(`${date}T09:00:00+03:00`))).status, 502);
  assert.equal(env.google.state.events.size, 0);
}));

test("only times the schedule offers can be booked", withEnv({}, async (env) => {
  const date = await freeDate(env);
  for (const start of [`${date}T08:00:00+03:00`, `${date}T09:10:00+03:00`, `${date}T09:00:00+00:00`, "2020-01-01T09:00:00+03:00", "2099-01-01T09:00:00+03:00"]) {
    const answer = await post(env, booking(start));
    assert.deepEqual([answer.status, answer.body.error], [409, "slot_taken"], start);
  }
  // Each one only looks for an earlier booking with the same id. Nothing is checked or written.
  assert.equal(env.google.state.requests.every((r) => r.method === "GET" && r.path.includes("/events/")), true);
  assert.equal(env.google.state.events.size, 0);
}));

test("bad requests are refused before Google is called", withEnv({}, async (env) => {
  const start = `${await freeDate(env)}T09:00:00+03:00`;
  const cases = [
    [post(env, "{not json"), 400],
    [post(env, "[]"), 400],
    [post(env, booking(start, { name: "x".repeat(10000) })), 413],
    [post(env, booking(start), { "Content-Type": "text/plain" }), 415],
    [post(env, booking(start, { phone: "123" })), 400],
    [post(env, booking(start, { website: "http://spam" })), 400],
    [post(env, booking(start, { consent: false })), 400],
    [get(env, "action=book"), 405],
    [get(env, "action=delete"), 404],
    [get(env, "action[]=config"), 404],
    [get(env, "action=slots&service=none&date=2027-01-01"), 400],
    [get(env, "action=slots&service=cut&date=tomorrow"), 400],
    [get(env, "action=slots&service[]=cut&date=2027-01-01"), 400],
  ];
  for (const [index, [pending, status]] of cases.entries()) assert.equal((await pending).status, status, `case ${index}`);
  assert.equal(env.google.state.requests.length, 0);
}));

test("one number can hold only a few upcoming appointments, however it is written", withEnv({ config: { limits: { upcoming_bookings_per_phone: 2 } } }, async (env) => {
  env.google.state.pageSize = 1; // the count must follow result pages
  const date = await freeDate(env);
  const written = ["0790000123", "+962790000123", "00962 79 000 0123"];
  const statuses = [];
  for (const [i, phone] of written.entries()) statuses.push((await post(env, booking(`${date}T1${i}:00:00+03:00`, { phone }))).status);
  assert.deepEqual(statuses, [201, 201, 429]);
  assert.equal((await post(env, booking(`${date}T13:00:00+03:00`, { phone: "0790000001" }))).status, 201);
}));

test("the daily cap stops all further bookings", withEnv({ config: { limits: { bookings_per_day: 2 } } }, async (env) => {
  const date = await freeDate(env);
  const answers = [];
  for (let i = 0; i < 3; i++) answers.push(await post(env, booking(`${date}T1${i}:00:00+03:00`, { phone: phones(i) })));
  assert.deepEqual(answers.map((a) => a.status), [201, 201, 429]);
  assert.equal(answers[2].body.error, "daily_limit");
}));

test("booking attempts from one address are limited", withEnv({ config: { limits: { booking_attempts_per_ip_per_hour: 3 } } }, async (env) => {
  const statuses = [];
  for (let i = 0; i < 5; i++) statuses.push((await post(env, "{}")).status);
  assert.deepEqual(statuses, [400, 400, 400, 429, 429]);
  assert.equal((await get(env, "action=config")).status, 200, "other actions still work");
}));

test("slot requests are limited, per address and for everyone together", withEnv({ config: { limits: { slot_requests_per_ip_per_10_minutes: 2, requests_per_minute: 3 } } }, async (env) => {
  const date = new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10);
  const statuses = [];
  for (let i = 0; i < 3; i++) statuses.push((await get(env, `action=slots&service=cut&date=${date}`)).status);
  assert.deepEqual(statuses, [200, 200, 429]);
  assert.equal((await get(env, "action=config")).status, 200);
  assert.equal((await get(env, "action=config")).status, 429, "the shared per-minute limit");
}));

test("a forwarded address is ignored unless the owner names the header", withEnv({ config: { limits: { booking_attempts_per_ip_per_hour: 1 } } }, async (env) => {
  assert.equal((await post(env, "{}", { "X-Forwarded-For": "203.0.113.1" })).status, 400);
  assert.equal((await post(env, "{}", { "X-Forwarded-For": "203.0.113.2" })).status, 429);
  env.writeConfig({ ...env.config, client_ip_header: "X-Forwarded-For" });
  assert.equal((await post(env, "{}", { "X-Forwarded-For": "9.9.9.9, 203.0.113.3" })).status, 400);
  assert.equal((await post(env, "{}", { "X-Forwarded-For": "8.8.8.8, 203.0.113.3" })).status, 429);
}));

test("other websites are refused unless listed", withEnv({ config: { allowed_origins: ["https://shop.example"] } }, async (env) => {
  const bad = await get(env, "action=config", { Origin: "https://evil.example" });
  assert.deepEqual([bad.status, bad.headers.get("access-control-allow-origin")], [403, null]);
  assert.equal((await post(env, "{}", { Origin: "null" })).status, 403);
  assert.match(env.logs.join(""), /refused a request from https:\/\/evil\.example\. If this is your site/);
  const listed = await get(env, "action=config", { Origin: "https://shop.example" });
  assert.deepEqual([listed.status, listed.headers.get("access-control-allow-origin")], [200, "https://shop.example"]);
  assert.equal((await get(env, "action=config", { Origin: env.url })).status, 200, "the same site");
  const preflight = await fetch(`${env.url}/api.php?action=book`, { method: "OPTIONS", headers: { Origin: "https://shop.example", "Access-Control-Request-Method": "POST" } });
  assert.equal(preflight.status, 204);
  assert.equal(preflight.headers.get("access-control-allow-headers"), "Content-Type");
}));

test("no visitor data or secrets are written on the server, and errors stay private", withEnv({}, async (env) => {
  const date = await freeDate(env);
  await post(env, booking(`${date}T09:00:00+03:00`, { name: "Rana Haddad", phone: "0790000077", note: "private note" }));
  env.google.state.failInsert = "refused";
  const failed = await post(env, booking(`${date}T10:00:00+03:00`, { name: "Rana Haddad", phone: "0790000077", note: "private note" }));
  assert.equal(failed.status, 502);
  const data = join(env.dir, "data");
  const stored = readdirSync(data).map((f) => readFileSync(join(data, f), "utf8")).join("\n");
  const everything = stored + env.logs.join("");
  assert.doesNotMatch(everything, /Rana|790000077|private note|PRIVATE KEY/);
  assert.doesNotMatch(stored, /127\.0\.0\.1/);
  assert.match(env.logs.join(""), /booking-widget: events\.insert failed: HTTP 500, backendError/);
}));

test("a broken config gives a plain error and check.php explains it", withEnv({}, async (env) => {
  const configFile = join(env.dir, "config.php");
  // Asynchronous, because the fake Google server runs in this same process.
  const check = () => new Promise((done) => execFile(PHP, [join(ROOT, "bin", "check.php"), configFile],
    (error, stdout, stderr) => done({ status: error ? error.code : 0, stdout, stderr })));
  const good = await check();
  assert.equal(good.status, 0, good.stderr);
  assert.match(good.stdout, /Config: OK[\s\S]*Free\/busy: OK, 0 busy[\s\S]*Events: OK/);
  assert.match(good.stdout, /Schedule: OK, \d+ open date\(s\) ahead, time zone Asia\/Amman \(PHP time zone data /);

  env.google.state.freeBusyError = "notFound";
  const unshared = await check();
  assert.equal(unshared.status, 1);
  assert.match(unshared.stderr, /freeBusy failed: HTTP 200, notFound/);

  // A setting that only failed when a visitor booked used to pass here.
  env.writeConfig({ ...env.config, closed_dates: "2027-01-01" });
  assert.match((await check()).stderr, /Problem: Config: closed_dates must be a list/);

  writeFileSync(configFile, "<?php return ['timezone' => 'Nowhere'];\n");
  assert.match((await check()).stderr, /Problem: Config: timezone/);
  const answer = await get(env, "action=config");
  assert.deepEqual([answer.status, answer.body], [500, { error: "server_error" }]);
}));

test("a request with no Host match and an Origin is refused", withEnv({}, async (env) => {
  const { port } = new URL(env.url);
  const status = await new Promise((done) => {
    request({ host: "127.0.0.1", port, path: "/api.php?action=config", headers: { Host: "a.example", Origin: "https://b.example" } },
      (res) => { res.resume(); done(res.statusCode); }).end();
  });
  assert.equal(status, 403);
}));

test("the public folder still works after it is copied elsewhere and told where the project is", withEnv({}, async (env) => {
  const site = join(env.dir, "public_html", "booking");
  mkdirSync(site, { recursive: true });
  const source = readFileSync(join(ROOT, "public", "api.php"), "utf8");
  const edited = source.replace("$app = dirname(__DIR__);", `$app = ${php(ROOT)};`);
  assert.notEqual(edited, source, "the line the owner has to edit");
  writeFileSync(join(site, "api.php"), edited);
  const port = await freePort();
  const child = spawn(PHP, ["-S", `127.0.0.1:${port}`, "-t", join(env.dir, "public_html")], {
    env: { ...process.env, BOOKING_CONFIG: join(env.dir, "config.php") },
    stdio: ["ignore", "ignore", "pipe"],
  });
  try {
    await new Promise((done) => child.stderr.on("data", (d) => String(d).includes("Development Server") && done()));
    const response = await fetch(`http://127.0.0.1:${port}/booking/api.php?action=config`);
    assert.equal(response.status, 200);
  } finally {
    const gone = new Promise((done) => child.once("exit", done));
    child.kill();
    await gone;
  }
}));

test("an identical retry still succeeds after the time has stopped being offered", withEnv({}, async (env) => {
  const date = await freeDate(env);
  const body = booking(`${date}T09:00:00+03:00`);
  assert.equal((await post(env, body)).status, 201);
  // The notice period now rules the whole horizon out, as happens when the appointment gets close.
  env.writeConfig({ ...env.config, min_notice_minutes: 43200 });
  const retry = await post(env, body);
  assert.deepEqual([retry.status, retry.body.start], [200, body.start], JSON.stringify(retry.body));
  assert.match(retry.body.whatsappUrl, /^https:\/\/wa\.me\//);
  assert.equal((await post(env, booking(body.start))).status, 409, "a new request is still refused");
  assert.equal(env.google.state.events.size, 1);
}));

test("the same request with a new name or note is not silently accepted", withEnv({}, async (env) => {
  const date = await freeDate(env);
  const body = booking(`${date}T09:00:00+03:00`);
  assert.equal((await post(env, body)).status, 201);
  for (const change of [{ name: "ليلى حسن" }, { note: "تأخير" }]) {
    const answer = await post(env, { ...body, ...change });
    assert.deepEqual([answer.status, answer.body.error], [409, "already_booked"]);
  }
  assert.equal(env.google.state.events.size, 1);
}));

test("changing the address cannot reset the daily cap or the shared limit", withEnv({ config: { client_ip_header: "X-Forwarded-For", limits: { bookings_per_day: 1, requests_per_minute: 8 } } }, async (env) => {
  const date = await freeDate(env);
  const from = (n) => ({ "X-Forwarded-For": `2001:db8:${n.toString(16)}::1` });
  assert.equal((await post(env, booking(`${date}T09:00:00+03:00`), from(1))).status, 201);
  const flood = Object.fromEntries(Array.from({ length: 20001 }, (_, i) => [`book:${i}`, [1, 4000000000]]));
  const counters = join(env.dir, "data", "counters.json");
  writeFileSync(counters, JSON.stringify(flood));
  const second = await post(env, booking(`${date}T10:00:00+03:00`, { phone: phones(2) }), from(2));
  assert.deepEqual([second.status, second.body.error], [429, "daily_limit"]);

  const statuses = [];
  for (let n = 3; n < 12; n++) statuses.push((await post(env, "{}", from(n))).status);
  assert.equal(statuses.at(-1), 429, "the shared limit is reached");
  const before = readFileSync(counters, "utf8");
  assert.equal((await post(env, "{}", from(99))).status, 429);
  assert.equal(readFileSync(counters, "utf8"), before, "no entry for a visitor once everyone is limited");
}));

test("IPv4 visitors written as IPv6 are counted separately", withEnv({ config: { client_ip_header: "X-Forwarded-For", limits: { booking_attempts_per_ip_per_hour: 1 } } }, async (env) => {
  const from = (address) => post(env, "{}", { "X-Forwarded-For": address }).then((a) => a.status);
  assert.equal(await from("::ffff:203.0.113.1"), 400);
  assert.equal(await from("::ffff:203.0.113.2"), 400);
  assert.equal(await from("203.0.113.1"), 429, "the same visitor in both forms");
  assert.equal(await from("2001:db8:1:1::1"), 400);
  assert.equal(await from("2001:db8:1:1::2"), 429, "one IPv6 /64");
}));

test("a cross-site request without an Origin uses no quota", withEnv({ config: { limits: { requests_per_minute: 2, slot_requests_per_ip_per_10_minutes: 2 } } }, async (env) => {
  const { port } = new URL(env.url);
  // fetch() does not let a script set Sec-Fetch-Site, so use a plain request.
  const send = (site) => new Promise((done) => {
    request({ host: "127.0.0.1", port, path: "/api.php?action=config", headers: site ? { "Sec-Fetch-Site": site } : {} },
      (res) => { res.resume(); done(res.statusCode); }).end();
  });
  for (let i = 0; i < 5; i++) assert.equal(await send("cross-site"), 403);
  assert.equal(await send("same-origin"), 200);
  assert.equal(await send(null), 200);
}));

test("a cached token that stops working is replaced", withEnv({}, async (env) => {
  const date = await freeDate(env);
  await slotsOf(env, date);
  env.google.state.accessToken = "second-token";
  const slots = await get(env, `action=slots&service=cut&date=${date}`);
  assert.equal(slots.status, 200, JSON.stringify(slots.body));
  assert.equal(env.google.state.tokens, 2);
  env.google.state.accessToken = "third-token";
  assert.equal((await post(env, booking(`${date}T09:00:00+03:00`))).status, 201);
  assert.equal(env.google.state.events.size, 1);
}));

test("a time just booked stays taken while Google's free/busy answer still lags", withEnv({ servers: 2 }, async (env) => {
  const date = await freeDate(env);
  env.google.state.freeBusyLag = 60000; // freeBusy does not show the new event yet
  const first = await post(env, booking(`${date}T10:00:00+03:00`), {}, env.urls[0]);
  assert.equal(first.status, 201);
  const second = await post(env, booking(`${date}T10:00:00+03:00`, { phone: phones(2) }), {}, env.urls[1]);
  assert.deepEqual([second.status, second.body.error], [409, "slot_taken"]);
  const overlap = await post(env, booking(`${date}T09:00:00+03:00`, { service: "color", phone: phones(3) }));
  assert.deepEqual([overlap.status, overlap.body.error], [409, "slot_taken"], "a longer service that overlaps is refused too");
  assert.equal((await slotsOf(env, date)).some((s) => s.time === "10:00"), false, "and the time is no longer offered");
  assert.equal(env.google.state.events.size, 1);
  // The owner deletes it straight away: the time is free again, without waiting for the record to expire.
  env.google.state.events.values().next().value.status = "cancelled";
  assert.equal((await slotsOf(env, date)).some((s) => s.time === "10:00"), true);
  assert.equal((await post(env, booking(`${date}T10:00:00+03:00`, { phone: phones(4) }))).status, 201);
}));

test("the test runner and check script do nothing over the web, if the whole project is in a web root", async () => {
  const port = await freePort();
  const child = spawn(PHP, ["-S", `127.0.0.1:${port}`, "-t", ROOT], { stdio: ["ignore", "ignore", "pipe"] });
  try {
    await new Promise((done) => child.stderr.on("data", (d) => String(d).includes("Development Server") && done()));
    for (const path of ["tests/run.php", "bin/check.php"]) {
      const response = await fetch(`http://127.0.0.1:${port}/${path}`);
      assert.deepEqual([response.status, await response.text()], [404, ""], path);
    }
  } finally {
    const gone = new Promise((done) => child.once("exit", done));
    child.kill();
    await gone;
  }
});
