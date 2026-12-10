// Starts the fake Google server and real PHP built-in servers with a temporary config.
import { spawn } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync, mkdirSync } from "node:fs";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { makeKey, startFakeGoogle } from "./fake-google.js";

export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "..");
export const PHP = process.env.PHP_BINARY || "php";
export const CALENDAR = "salon@example.com";
const key = makeKey();

export const freePort = () => new Promise((done) => {
  const server = createServer();
  server.listen(0, "127.0.0.1", () => {
    const { port } = server.address();
    server.close(() => done(port));
  });
});

/** PHP's var_export, for the values used in a config file. */
export function php(value) {
  if (value === null) return "null";
  if (typeof value === "string") return `'${value.replace(/\\/g, "\\\\").replace(/'/g, "\\'")}'`;
  if (typeof value !== "object") return String(value);
  const entries = Array.isArray(value)
    ? value.map(php)
    : Object.entries(value).map(([k, v]) => `${php(k)} => ${php(v)}`);
  return `[${entries.join(", ")}]`;
}

export function baseConfig(googleUrl, dir) {
  const all = [["09:00", "17:00"]];
  return {
    timezone: "Asia/Amman",
    business: { name: { ar: "صالون المثال", en: "Example Salon" }, whatsapp: "+962790000000" },
    services: [
      { id: "cut", name: { ar: "قص شعر", en: "Haircut" }, minutes: 30 },
      { id: "color", name: { ar: "صبغة", en: "Colouring" }, minutes: 90 },
    ],
    hours: { sun: all, mon: all, tue: all, wed: all, thu: all, fri: all, sat: all },
    min_notice_minutes: 0,
    max_days_ahead: 10,
    google: { calendar_id: CALENDAR, credentials_file: join(dir, "key.json"), api_base: googleUrl, token_url: `${googleUrl}/token` },
    data_dir: join(dir, "data"),
    limits: { slot_requests_per_ip_per_10_minutes: 1000, booking_attempts_per_ip_per_hour: 1000, requests_per_minute: 10000 },
  };
}

/**
 * options.servers: how many separate PHP processes share the same data folder.
 * options.config: settings that replace the base ones.
 */
export async function setup({ servers = 1, config = {}, googlePort = 0 } = {}) {
  const dir = mkdtempSync(join(tmpdir(), "booking-widget-"));
  const google = await startFakeGoogle({ publicKey: key.publicKey, calendarId: CALENDAR, port: googlePort });
  writeFileSync(join(dir, "key.json"), JSON.stringify(key.file));
  mkdirSync(join(dir, "data"));
  const base = baseConfig(google.url, dir);
  const merged = { ...base, ...config, limits: { ...base.limits, ...config.limits } };
  const configFile = join(dir, "config.php");
  const writeConfig = (value) => writeFileSync(configFile, `<?php return ${php(value)};\n`);
  writeConfig(merged);

  const children = [];
  const urls = [];
  const logs = [];
  const start = async (port) => {
    const child = spawn(PHP, ["-d", "log_errors=1", "-d", "error_log=", "-S", `127.0.0.1:${port}`, "-t", join(ROOT, "public")], {
      env: { ...process.env, BOOKING_CONFIG: configFile },
      stdio: ["ignore", "ignore", "pipe"],
    });
    children.push(child);
    await new Promise((done, fail) => {
      child.once("error", fail);
      child.once("exit", (code) => fail(new Error(`php exited with ${code}: ${logs.join("")}`)));
      child.stderr.on("data", (data) => {
        logs.push(String(data));
        if (String(data).includes("Development Server")) done();
      });
    });
    urls.push(`http://127.0.0.1:${port}`);
  };
  for (let i = 0; i < servers; i++) await start(await freePort());

  return {
    dir, google, urls, logs, config: merged, writeConfig,
    url: urls[0],
    async close() {
      for (const child of children) {
        if (child.exitCode !== null) continue;
        const gone = new Promise((done) => child.once("exit", done));
        child.kill();
        await gone;
      }
      await google.close();
      rmSync(dir, { recursive: true, force: true });
    },
  };
}
