// The widget's pure functions and static safety checks. The page itself is tried by hand with "npm run demo".
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { Script } from "node:vm";
import { webcrypto } from "node:crypto";

const source = readFileSync(new URL("../public/widget.js", import.meta.url), "utf8");
new Script(source).runInThisContext();
const { TEXT, pickLanguage, formatDate, errorText, randomId } = globalThis.BookingWidgetCore;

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
});

test("server error codes become readable messages", () => {
  assert.equal(errorText("en", { error: "slot_taken" }), TEXT.en.errors.slot_taken);
  assert.equal(errorText("ar", { error: "invalid_input", field: "phone" }), TEXT.ar.errors.phone);
  assert.equal(errorText("en", { error: "invalid_input", field: "toString" }), TEXT.en.errors.invalid_input);
  assert.equal(errorText("en", { error: "__proto__" }), TEXT.en.errors.server_error);
  assert.equal(errorText("en", {}), TEXT.en.errors.server_error);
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
