// A local stand-in for the Google endpoints this project calls, written from the public documentation.
// It is NOT Google: passing against it says nothing certain about the real service.
import { createServer } from "node:http";
import { createVerify, generateKeyPairSync } from "node:crypto";

const send = (res, status, body) => {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify(body));
};
const apiError = (res, status, reason) => send(res, status, { error: { code: status, errors: [{ reason }] } });
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export function makeKey() {
  const { privateKey, publicKey } = generateKeyPairSync("rsa", {
    modulusLength: 2048,
    privateKeyEncoding: { type: "pkcs8", format: "pem" },
    publicKeyEncoding: { type: "spki", format: "pem" },
  });
  return { publicKey, file: { type: "service_account", client_email: "booking@example.iam.gserviceaccount.com", private_key: privateKey } };
}

export async function startFakeGoogle({ publicKey, calendarId = "salon@example.com", port = 0 }) {
  const state = {
    events: new Map(), // id -> event
    extraBusy: [], // [{ start, end }]
    requests: [],
    tokens: 0,
    accessToken: "fake-token", // change it to make a cached token stop working
    claims: null,
    delay: 0, // milliseconds before every calendar answer, to widen race windows
    freeBusyError: null, // e.g. "notFound": the calendar is not shared
    failInsert: null, // "lost": saved but answered 500; "refused": not saved
    pageSize: 100,
    // Milliseconds during which a new event is missing from freeBusy answers. Google does not promise
    // that freeBusy shows an event as soon as events.insert returns, so the server must not rely on it.
    freeBusyLag: 0,
  };

  const server = createServer(async (req, res) => {
    const url = new URL(req.url, "http://localhost");
    let raw = "";
    for await (const chunk of req) raw += chunk;

    if (req.method === "POST" && url.pathname === "/token") {
      const form = new URLSearchParams(raw);
      const [header, claims, signature] = (form.get("assertion") ?? "").split(".");
      const valid = form.get("grant_type") === "urn:ietf:params:oauth:grant-type:jwt-bearer" && signature &&
        createVerify("RSA-SHA256").update(`${header}.${claims}`).verify(publicKey, signature, "base64url");
      if (!valid) return send(res, 400, { error: "invalid_grant" });
      state.claims = JSON.parse(Buffer.from(claims, "base64url"));
      state.tokens += 1;
      return send(res, 200, { access_token: state.accessToken, token_type: "Bearer", expires_in: 3600 });
    }

    state.requests.push({ method: req.method, path: url.pathname, query: url.search });
    if (req.headers.authorization !== `Bearer ${state.accessToken}`) return apiError(res, 401, "authError");
    if (state.delay) await sleep(state.delay);

    if (req.method === "POST" && url.pathname === "/calendar/v3/freeBusy") {
      const body = JSON.parse(raw);
      const id = body.items[0].id;
      if (state.freeBusyError || id !== calendarId) {
        return send(res, 200, { calendars: { [id]: { errors: [{ domain: "global", reason: state.freeBusyError ?? "notFound" }], busy: [] } } });
      }
      const from = Date.parse(body.timeMin);
      const to = Date.parse(body.timeMax);
      const busy = [
        ...[...state.events.values()].filter((e) => e.status !== "cancelled" && e.transparency !== "transparent"
          && Date.now() - e.insertedAt >= state.freeBusyLag)
          .map((e) => ({ start: e.start.dateTime, end: e.end.dateTime })),
        ...state.extraBusy,
      ].filter((b) => Date.parse(b.start) < to && Date.parse(b.end) > from);
      return send(res, 200, { calendars: { [id]: { busy } } });
    }

    const base = `/calendar/v3/calendars/${encodeURIComponent(calendarId)}/events`;
    if (url.pathname === base && req.method === "POST") {
      const event = JSON.parse(raw);
      if (!/^[a-v0-9]{5,1024}$/.test(event.id ?? "")) return apiError(res, 400, "invalid");
      if (state.events.has(event.id)) return apiError(res, 409, "duplicate");
      if (state.failInsert === "refused") return apiError(res, 500, "backendError");
      state.events.set(event.id, { ...event, status: "confirmed" });
      Object.defineProperty(state.events.get(event.id), "insertedAt", { value: Date.now(), enumerable: false });
      if (state.failInsert === "lost") return apiError(res, 500, "backendError");
      return send(res, 200, state.events.get(event.id));
    }
    if (url.pathname === base && req.method === "GET") {
      const [name, value] = (url.searchParams.get("privateExtendedProperty") ?? "=").split("=");
      const after = Date.parse(url.searchParams.get("timeMin"));
      const items = [...state.events.values()].filter((e) =>
        e.status !== "cancelled" && e.extendedProperties?.private?.[name] === value && Date.parse(e.end.dateTime) > after);
      const from = Number(url.searchParams.get("pageToken") ?? 0);
      const next = from + state.pageSize;
      return send(res, 200, { items: items.slice(from, next), ...(next < items.length ? { nextPageToken: String(next) } : {}) });
    }
    if (url.pathname.startsWith(`${base}/`) && req.method === "GET") {
      const event = state.events.get(url.pathname.slice(base.length + 1));
      return event ? send(res, 200, event) : apiError(res, 404, "notFound");
    }
    return apiError(res, 404, "notFound");
  });

  await new Promise((resolve) => server.listen(port, "127.0.0.1", resolve));
  return {
    state,
    url: `http://127.0.0.1:${server.address().port}`,
    close: () => new Promise((resolve) => {
      server.closeAllConnections();
      server.close(resolve);
    }),
  };
}
