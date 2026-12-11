// booking-widget: add it to a page with one line, where you want the booking form to appear:
//   <script src="https://example.com/booking/widget.js" defer></script>
// Optional attributes: data-lang="ar|en" (default: the page language), data-target="#selector",
// data-api="https://example.com/booking/api.php" (default: api.php next to this file).
(() => {
  "use strict";

  const TEXT = {
    en: {
      title: "Book an appointment",
      service: "Service",
      minutes: "min",
      date: "Date",
      times: "Available times",
      zone: "Times are in the business time zone",
      loading: "Loading…",
      none: "No free times on this date. Please choose another date.",
      noDates: "No dates are open for booking at the moment.",
      name: "Name",
      phone: "Mobile number",
      note: "Note (optional)",
      consent: "I agree that my name, number and note are sent to the business and saved in its calendar to manage this appointment.",
      privacy: "Privacy policy",
      submit: "Confirm booking",
      sending: "Booking…",
      chosen: "Chosen time",
      pick: "Please choose a time first.",
      done: "Your appointment is booked.",
      whatsapp: "Message the business on WhatsApp",
      again: "Book another appointment",
      retry: "Try again",
      errors: {
        slot_taken: "This time is no longer available. Please choose another one.",
        already_booked: "This time is already booked with your earlier details. To change them, please contact the business.",
        too_many_bookings: "This number already has the maximum number of upcoming appointments. Please contact the business.",
        daily_limit: "Online booking is full for now. Please contact the business.",
        rate_limited: "Too many attempts. Please wait a while and try again.",
        busy: "The system is busy. Please try again.",
        calendar_unavailable: "The calendar cannot be reached right now. Please try again later.",
        server_error: "Something went wrong. Please try again later.",
        invalid_input: "Please check the details you entered.",
        name: "Please enter your name using letters only.",
        phone: "Please enter a valid mobile number. A number from another country must start with + and its country code.",
        note: "The note must be at most 300 characters, without links or web addresses. Leave a space after each full stop.",
        consent: "Please tick the agreement box to continue.",
        network: "No connection. Please check your internet and try again.",
      },
    },
    ar: {
      title: "حجز موعد",
      service: "الخدمة",
      minutes: "دقيقة",
      date: "التاريخ",
      times: "الأوقات المتاحة",
      zone: "الأوقات بحسب توقيت المنشأة",
      loading: "جارٍ التحميل…",
      none: "لا توجد أوقات متاحة في هذا التاريخ. يرجى اختيار تاريخ آخر.",
      noDates: "لا توجد تواريخ متاحة للحجز حالياً.",
      name: "الاسم",
      phone: "رقم الهاتف المحمول",
      note: "ملاحظة (اختياري)",
      consent: "أوافق على إرسال اسمي ورقمي وملاحظتي إلى المنشأة وحفظها في تقويمها لإدارة هذا الموعد.",
      privacy: "سياسة الخصوصية",
      submit: "تأكيد الحجز",
      sending: "جارٍ الحجز…",
      chosen: "الوقت المختار",
      pick: "يرجى اختيار وقت أولاً.",
      done: "تم حجز موعدكم.",
      whatsapp: "مراسلة المنشأة عبر واتساب",
      again: "حجز موعد آخر",
      retry: "إعادة المحاولة",
      errors: {
        slot_taken: "لم يعد هذا الوقت متاحاً. يرجى اختيار وقت آخر.",
        already_booked: "هذا الموعد محجوز سابقاً ببياناتكم الأولى. لتعديلها يرجى التواصل مع المنشأة.",
        too_many_bookings: "بلغ هذا الرقم الحد الأقصى من المواعيد القادمة. يرجى التواصل مع المنشأة.",
        daily_limit: "اكتمل الحجز الإلكتروني حالياً. يرجى التواصل مع المنشأة.",
        rate_limited: "المحاولات كثيرة. يرجى الانتظار قليلاً ثم المحاولة من جديد.",
        busy: "النظام مشغول. يرجى المحاولة من جديد.",
        calendar_unavailable: "تعذر الوصول إلى التقويم حالياً. يرجى المحاولة لاحقاً.",
        server_error: "حدث خطأ. يرجى المحاولة لاحقاً.",
        invalid_input: "يرجى التحقق من البيانات المدخلة.",
        name: "يرجى كتابة الاسم بالأحرف فقط.",
        phone: "يرجى إدخال رقم هاتف محمول صحيح. يبدأ الرقم من دولة أخرى بالعلامة + ثم رمز الدولة.",
        note: "يجب ألا تتجاوز الملاحظة 300 حرف، وبدون روابط أو عناوين مواقع. اتركوا مسافة بعد كل نقطة.",
        consent: "يرجى الموافقة على الشرط للمتابعة.",
        network: "تعذر الاتصال. يرجى التحقق من الإنترنت ثم المحاولة من جديد.",
      },
    },
  };

  const pickLanguage = (attribute, pageLanguage) => {
    const value = String(attribute || pageLanguage || "").toLowerCase();
    return value.startsWith("ar") ? "ar" : "en";
  };

  // The date is a calendar day of the business, so it is formatted at noon UTC: no visitor time zone can move it.
  // months: "levant" (كانون الثاني، شباط) or "standard" (يناير، فبراير), from the arabic_months setting.
  const formatDate = (date, lang, months = "levant") =>
    new Intl.DateTimeFormat(lang !== "ar" ? "en-GB" : months === "standard" ? "ar-u-nu-latn-ca-gregory" : "ar-JO-u-nu-latn-ca-gregory", {
      weekday: "long", day: "numeric", month: "long", year: "numeric", timeZone: "UTC",
    }).format(new Date(`${date}T12:00:00Z`));

  const errorText = (lang, answer) => {
    const errors = TEXT[lang].errors;
    const field = answer && answer.field;
    if (answer && answer.error === "invalid_input" && Object.hasOwn(errors, field)) return errors[field];
    return answer && Object.hasOwn(errors, answer.error) ? errors[answer.error] : errors.server_error;
  };

  // The form field that a refused booking points at, if the visitor can fix it there.
  const invalidField = (answer) =>
    answer && answer.error === "invalid_input" && ["name", "phone", "note", "consent"].includes(answer.field) ? answer.field : null;

  // Only a request that never got an answer is a network problem. A reply that is not JSON,
  // such as a PHP error page, is a server problem.
  const request = async (fetchFn, url, options) => {
    let response;
    try {
      response = await fetchFn(url, options);
    } catch {
      throw { error: "network" };
    }
    let answer = null;
    try {
      answer = await response.json();
    } catch {
      answer = null;
    }
    const readable = answer !== null && typeof answer === "object";
    if (!response.ok || !readable) throw readable && typeof answer.error === "string" ? answer : { error: "server_error" };
    return answer;
  };

  const randomId = (random) =>
    Array.from(random.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, "0")).join("");

  const core = { TEXT, pickLanguage, formatDate, errorText, invalidField, randomId, request };
  if (typeof document === "undefined") {
    globalThis.BookingWidgetCore = core;
    return;
  }

  const CSS = `
    :host { display: block; }
    .box { box-sizing: border-box; max-width: 30rem; padding: 1.25rem; border: 1px solid var(--booking-border, #d0d5dd);
      border-radius: var(--booking-radius, 12px); background: var(--booking-background, #fff); color: var(--booking-text, #1d2939);
      font: 16px/1.5 var(--booking-font, system-ui, "Segoe UI", Tahoma, Arial, sans-serif); text-align: start; }
    .box *, .box *::before { box-sizing: border-box; }
    h2 { margin: 0 0 .25rem; font-size: 1.25rem; }
    .business { margin: 0 0 .75rem; opacity: .75; }
    label, fieldset legend { display: block; margin: .75rem 0 .25rem; font-weight: 600; padding: 0; }
    fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
    input[type=text], input[type=tel], select, textarea { width: 100%; padding: .55rem .6rem; font: inherit; color: inherit;
      background: var(--booking-background, #fff); border: 1px solid var(--booking-border, #d0d5dd); border-radius: 8px; }
    .times { display: grid; grid-template-columns: repeat(auto-fill, minmax(5rem, 1fr)); gap: .5rem; }
    button, a.button { font: inherit; cursor: pointer; padding: .55rem .75rem; border-radius: 8px;
      border: 1px solid var(--booking-accent, #175cd3); background: transparent; color: var(--booking-accent, #175cd3); }
    button[aria-pressed=true], button.primary, a.button { background: var(--booking-accent, #175cd3); color: var(--booking-accent-text, #fff); }
    button.primary { width: 100%; margin-top: 1rem; }
    button:disabled { opacity: .6; cursor: default; }
    a { color: var(--booking-accent, #175cd3); }
    a.button { display: inline-block; text-decoration: none; margin-bottom: .75rem; color: var(--booking-accent-text, #fff); }
    :focus-visible { outline: 3px solid var(--booking-accent, #175cd3); outline-offset: 2px; }
    .consent { display: flex; gap: .5rem; align-items: flex-start; font-weight: 400; font-size: .9rem; }
    .consent input { margin-top: .3rem; }
    .hint { margin: .5rem 0 0; font-size: .85rem; opacity: .75; }
    .error { margin: .75rem 0 0; color: var(--booking-error, #b42318); }
    .error:empty { display: none; }
    .trap { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    input[type=tel] { direction: ltr; text-align: start; }
    :host([data-dir=rtl]) input[type=tel] { text-align: right; }
  `;

  const element = (tag, properties = {}, ...children) => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(properties)) {
      if (key.includes("-") || key === "for" || key === "role") node.setAttribute(key, value);
      else node[key] = value;
    }
    node.append(...children.filter((c) => c !== null && c !== undefined));
    return node;
  };

  const mount = (host, api, lang) => {
    const t = TEXT[lang];
    const dir = lang === "ar" ? "rtl" : "ltr";
    host.setAttribute("data-dir", dir);
    const root = host.attachShadow({ mode: "open" });
    try {
      const sheet = new CSSStyleSheet();
      sheet.replaceSync(CSS);
      root.adoptedStyleSheets = [sheet];
    } catch {
      root.append(element("style", { textContent: CSS }));
    }
    const box = element("div", { className: "box", dir, lang });
    root.append(box);

    const call = async (action, query = {}, body = null) => {
      const url = new URL(api, document.baseURI);
      url.searchParams.set("action", action);
      for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
      const options = { credentials: "omit" };
      if (body) Object.assign(options, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      return request(fetch, url, options);
    };

    // focus: true when a button of the widget started this. Its contents are replaced, so keyboard and
    // screen reader users would otherwise be left at the top of the page.
    const start = async (focus = false) => {
      box.replaceChildren(element("p", { role: "status", textContent: t.loading }));
      try {
        form(await call("config"), focus);
      } catch (problem) {
        const retry = element("button", { type: "button", textContent: t.retry });
        retry.addEventListener("click", () => start(true));
        box.replaceChildren(element("p", { className: "error", role: "alert", textContent: errorText(lang, problem) }), retry);
        if (focus) retry.focus();
      }
    };

    const form = (config, focus) => {
      let chosen = null;
      let latest = 0;
      // Kept while the same time and number are retried, so a lost answer cannot create a second booking.
      let attempt = { key: "", id: "" };

      const service = element("select", { id: "service" },
        ...config.services.map((s) => element("option", { value: s.id, textContent: `${s.name[lang]} (${s.minutes} ${t.minutes})` })));
      const date = element("select", { id: "date" },
        ...config.dates.map((d) => element("option", { value: d, textContent: formatDate(d, lang, config.arabicMonths) })));
      const times = element("div", { className: "times" });
      const status = element("p", { className: "hint", role: "status" });
      const error = element("p", { id: "error", className: "error", role: "alert" });
      const name = element("input", { id: "name", type: "text", autocomplete: "name", maxLength: 60, required: true });
      const phone = element("input", { id: "phone", type: "tel", autocomplete: "tel", maxLength: 30, required: true });
      const note = element("textarea", { id: "note", rows: 2, maxLength: 300 });
      const consent = element("input", { type: "checkbox", required: true });
      const trap = element("input", { type: "text", name: "website", tabIndex: -1, autocomplete: "off" });
      const submit = element("button", { type: "submit", className: "primary", textContent: t.submit });
      const fields = { name, phone, note, consent };

      const loadTimes = async () => {
        const request = ++latest;
        chosen = null;
        times.replaceChildren();
        status.textContent = t.loading;
        try {
          const answer = await call("slots", { service: service.value, date: date.value });
          if (request !== latest) return;
          for (const slot of answer.slots) {
            const button = element("button", { type: "button", textContent: slot.time, "aria-pressed": "false" });
            button.addEventListener("click", () => {
              chosen = slot;
              for (const other of times.children) other.setAttribute("aria-pressed", String(other === button));
              status.textContent = `${t.chosen}: ${formatDate(answer.date, lang, config.arabicMonths)} - ${slot.time}`;
              error.textContent = "";
            });
            times.append(button);
          }
          status.textContent = answer.slots.length ? "" : t.none;
        } catch (problem) {
          if (request !== latest) return;
          status.textContent = "";
          error.textContent = errorText(lang, problem);
        }
      };

      service.addEventListener("change", () => { error.textContent = ""; loadTimes(); });
      date.addEventListener("change", () => { error.textContent = ""; loadTimes(); });

      const privacy = config.privacyUrl
        ? element("a", { href: config.privacyUrl, target: "_blank", rel: "noopener noreferrer", textContent: t.privacy })
        : null;
      const body = element("form", {},
        element("label", { for: "service", textContent: t.service }), service,
        element("label", { for: "date", textContent: t.date }), date,
        element("fieldset", {}, element("legend", { textContent: t.times }), times),
        status,
        element("p", { className: "hint" }, `${t.zone}: `, element("bdi", { textContent: config.timezone })),
        element("label", { for: "name", textContent: t.name }), name,
        element("label", { for: "phone", textContent: t.phone }), phone,
        element("label", { for: "note", textContent: t.note }), note,
        element("div", { className: "trap", "aria-hidden": "true" }, trap),
        element("label", { className: "consent" }, consent, element("span", {}, t.consent, privacy ? " " : null, privacy)),
        error,
        submit,
      );

      body.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        error.textContent = "";
        for (const field of Object.values(fields)) {
          field.removeAttribute("aria-invalid");
          field.removeAttribute("aria-describedby");
        }
        if (!chosen) {
          error.textContent = t.pick;
          return;
        }
        const key = `${service.value}|${chosen.start}|${phone.value}`;
        if (attempt.key !== key) attempt = { key, id: randomId(crypto) };
        const sent = chosen;
        const day = date.value;
        const controls = [submit, service, date];
        for (const control of controls) control.disabled = true;
        submit.textContent = t.sending;
        try {
          const answer = await call("book", {}, {
            service: service.value, start: sent.start, name: name.value, phone: phone.value, note: note.value,
            lang, consent: consent.checked, requestId: attempt.id, website: trap.value,
          });
          done(config, day, sent.time, answer.whatsappUrl);
        } catch (problem) {
          for (const control of controls) control.disabled = false;
          submit.textContent = t.submit;
          if (problem.error === "slot_taken") await loadTimes();
          error.textContent = errorText(lang, problem);
          // Point at the field to fix, so the message is read again when the visitor gets there.
          const field = fields[invalidField(problem)];
          if (field) {
            field.setAttribute("aria-invalid", "true");
            field.setAttribute("aria-describedby", "error");
            field.focus();
          }
        }
      });

      const heading = element("h2", { textContent: t.title, tabIndex: -1 });
      box.replaceChildren(
        heading,
        element("p", { className: "business", textContent: config.business[lang] }),
        config.dates.length ? body : element("p", { textContent: t.noDates }),
      );
      if (focus) heading.focus();
      if (config.dates.length) loadTimes();
    };

    const done = (config, date, time, whatsappUrl) => {
      const again = element("button", { type: "button", textContent: t.again });
      again.addEventListener("click", () => start(true));
      const title = element("h2", { textContent: t.done, tabIndex: -1 });
      const link = typeof whatsappUrl === "string" && whatsappUrl.startsWith("https://wa.me/")
        ? element("a", { className: "button", href: whatsappUrl, target: "_blank", rel: "noopener noreferrer", textContent: t.whatsapp })
        : null;
      box.replaceChildren(
        title,
        element("p", { textContent: `${config.business[lang]} - ${formatDate(date, lang, config.arabicMonths)} - ${time}` }),
        element("div", {}, link),
        again,
      );
      title.focus();
    };

    start();
  };

  const script = document.currentScript;
  if (!script) return;
  const run = () => {
    const lang = pickLanguage(script.dataset.lang, document.documentElement.lang);
    const api = script.dataset.api || new URL("api.php", script.src).href;
    let host = script.dataset.target ? document.querySelector(script.dataset.target) : null;
    if (!host) {
      host = document.createElement("div");
      // A script placed in <head> has no place in the page, so the widget goes to the end of the body.
      if (script.parentNode === document.head) document.body.append(host);
      else script.after(host);
    }
    if (!host.shadowRoot) mount(host, api, lang);
  };
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", run);
  else run();
})();
