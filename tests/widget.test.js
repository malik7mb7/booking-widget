// The widget's pure functions and static safety checks. The page itself is tried by hand with "npm run demo".
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { Script } from "node:vm";
import { webcrypto } from "node:crypto";

const source = readFileSync(new URL("../public/widget.js", import.meta.url), "utf8");
new Script(source).runInThisContext();
const { TEXT, pickLanguage, formatDate, errorText, invalidField, randomId, request } = globalThis.BookingWidgetCore;

test("Arabic and English have the same texts", () => {
  assert.deepEqual(Object.keys(TEXT.ar).sort(), Object.keys(TEXT.en).sort());
  assert.deepEqual(Object.keys(TEXT.ar.errors).sort(), Object.keys(TEXT.en.errors).sort());
  for (const value of [...Object.values(TEXT.en), ...Object.values(TEXT.en.errors)]) {
    if (typeof value === "string") assert.doesNotMatch(value, /[؀-ۿ]/);
  }
});

test("language comes from the attribute, then the page", () => {
  assert.equal(pickLanguage("ar", "en"), "ar");
  assert.equal(pickLanguage(undefined, "ar-JO"), "ar");
  assert.equal(pickLanguage("en", "ar"), "en");
  assert.equal(pickLanguage(undefined, ""), "en");
});

test("dates keep their calendar day, with Latin digits in Arabic", () => {
  assert.match(formatDate("2027-03-01", "en"), /^Monday,? 1 March 2027$/);
  const arabic = formatDate("2027-03-01", "ar");
  assert.match(arabic, /آذار/);
  assert.match(arabic, /2027/);
  assert.doesNotMatch(arabic, /[٠-٩]/);
  const standard = formatDate("2027-03-01", "ar", "standard");
  assert.match(standard, /مارس/);
  assert.doesNotMatch(standard, /[٠-٩]/);
  assert.match(formatDate("2027-03-01", "ar", "levant"), /آذار/);
});

test("the phone message shows no number of any one country", () => {
  for (const lang of ["ar", "en"]) assert.doesNotMatch(TEXT[lang].errors.phone, /\d/);
});

test("only a failed connection is called a network problem", async () => {
  const reply = (status, json) => async () => ({ ok: status < 400, status, json: async () => (json instanceof Error ? Promise.reject(json) : json) });
  await assert.rejects(request(async () => { throw new TypeError("Failed to fetch"); }, "u", {}), { error: "network" });
  await assert.rejects(request(reply(500, new SyntaxError("Unexpected token <")), "u", {}), { error: "server_error" });
  await assert.rejects(request(reply(200, new SyntaxError("Unexpected token <")), "u", {}), { error: "server_error" });
  await assert.rejects(request(reply(502, null), "u", {}), { error: "server_error" });
  await assert.rejects(request(reply(409, { error: "slot_taken" }), "u", {}), { error: "slot_taken" });
  assert.deepEqual(await request(reply(200, { ok: true }), "u", {}), { ok: true });
});

test("server error codes become readable messages", () => {
  assert.equal(errorText("en", { error: "slot_taken" }), TEXT.en.errors.slot_taken);
  assert.equal(errorText("ar", { error: "invalid_input", field: "phone" }), TEXT.ar.errors.phone);
  assert.equal(errorText("en", { error: "invalid_input", field: "toString" }), TEXT.en.errors.invalid_input);
  assert.equal(errorText("en", { error: "__proto__" }), TEXT.en.errors.server_error);
  assert.equal(errorText("en", {}), TEXT.en.errors.server_error);
});

test("a refused field is the one the visitor is sent to", () => {
  assert.equal(invalidField({ error: "invalid_input", field: "phone" }), "phone");
  assert.equal(invalidField({ error: "invalid_input", field: "consent" }), "consent");
  // Fields the visitor cannot type in, or none at all, move nothing.
  assert.equal(invalidField({ error: "invalid_input", field: "requestId" }), null);
  assert.equal(invalidField({ error: "invalid_input", field: "toString" }), null);
  assert.equal(invalidField({ error: "slot_taken", field: "phone" }), null);
  assert.equal(invalidField({ error: "network" }), null);
});

test("buttons that replace the widget's contents move the focus into it", () => {
  // addEventListener("click", start) would pass the click event as the focus flag, and start() alone would drop it.
  assert.doesNotMatch(source, /addEventListener\("click", start\)/);
  assert.equal((source.match(/addEventListener\("click", \(\) => start\(true\)\)/g) || []).length, 2);
});

test("every error the server can send has a message", () => {
  const php = ["App", "Http", "Input", "Store"].map((f) => readFileSync(new URL(`../src/${f}.php`, import.meta.url), "utf8")).join("");
  const codes = new Set([...php.matchAll(/new ApiError\(\d+, '([a-z_]+)'/g)].map((m) => m[1]));
  // These four cannot happen from the widget itself, so the general message is enough.
  for (const code of ["not_found", "method_not_allowed", "unsupported_media_type", "too_large", "forbidden_origin"]) codes.delete(code);
  assert.equal(codes.size >= 5, true);
  for (const code of codes) assert.ok(TEXT.en.errors[code], code);
});

test("request ids are accepted by the server rule", () => {
  const id = randomId(webcrypto);
  assert.match(id, /^[A-Za-z0-9-]{16,64}$/);
  assert.notEqual(id, randomId(webcrypto));
});

test("the widget never builds HTML from text and holds no keys", () => {
  assert.doesNotMatch(source, /innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function/);
  assert.doesNotMatch(source, /localStorage|sessionStorage|document\.cookie/);
  assert.doesNotMatch(source, /private_key|googleapis|client_email|Authorization/);
});
