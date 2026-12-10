// Try the widget on your computer, with a fake calendar instead of Google. Nothing leaves your machine.
// Usage: npm run demo   (needs PHP with curl and openssl on the PATH, or PHP_BINARY=/path/to/php)
import { spawn } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { makeKey, startFakeGoogle } from "../tests/fake-google.js";
import { CALENDAR, PHP, ROOT, baseConfig, php } from "../tests/harness.js";

const port = Number(process.env.PORT || 8080);
const free = await new Promise((done) => {
  const probe = createServer().once("error", () => done(false));
  probe.listen(port, "127.0.0.1", () => probe.close(() => done(true)));
});
if (!free) {
  console.error(`Port ${port} is already in use. Choose another one with the PORT environment variable.`);
  process.exit(1);
}
const dir = mkdtempSync(join(tmpdir(), "booking-widget-demo-"));
const key = makeKey();
const google = await startFakeGoogle({ publicKey: key.publicKey, calendarId: CALENDAR });
writeFileSync(join(dir, "key.json"), JSON.stringify(key.file));
mkdirSync(join(dir, "data"));
const configFile = join(dir, "config.php");
writeFileSync(configFile, `<?php return ${php({ ...baseConfig(google.url, dir), min_notice_minutes: 60 })};\n`);

const server = spawn(PHP, ["-S", `127.0.0.1:${port}`, "-t", join(ROOT, "public")], {
  env: { ...process.env, BOOKING_CONFIG: configFile },
  stdio: ["ignore", "inherit", "ignore"],
});
console.log(`Demo: http://127.0.0.1:${port}/demo.html   (English: add ?lang=en)`);
console.log("This is a fake calendar: bookings are kept in memory and nothing is sent to Google. Press Ctrl+C to stop.");

const stop = () => {
  server.kill();
  google.close().then(() => {
    rmSync(dir, { recursive: true, force: true });
    process.exit(0);
  });
};
process.on("SIGINT", stop);
process.on("SIGTERM", stop);
server.on("exit", (code) => {
  console.error(`PHP stopped (code ${code}).`);
  process.exitCode = 1;
  google.close().then(() => rmSync(dir, { recursive: true, force: true }));
});
