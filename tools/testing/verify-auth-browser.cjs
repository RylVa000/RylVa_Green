"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { runPhp, freePort, currentTotp } = require("./verify-auth-http.cjs");
const browserRuntime = require("./browser-runtime.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const OUTPUT = path.join(ROOT, "storage/reports/foundation/auth-browser");
const QUERY_MODE = process.argv.includes("--query");
const ENGINE = process.argv.includes("mariadb") ? "mariadb" : "mysql";

function installLocalTurnstileFixture()
{
  const widgets = new Map();
  window.turnstile =
  {
    render(container, options)
    {
      const id = "local-widget-" + widgets.size;
      const button = document.createElement("button");
      button.type = "button";
      button.textContent = "Selesaikan pemeriksaan lokal";
      button.dataset.localCaptcha = "true";
      button.addEventListener("click", () => options.callback("local-fixture-" + options.action));
      container.append(button);
      widgets.set(id, { container, button, options });
      return id;
    },
    reset()
    {
    },
    remove(id)
    {
      widgets.get(id)?.container.replaceChildren();
      widgets.delete(id);
    },
    expireLocalFixture()
    {
      for (const widget of widgets.values())
      {
        widget.options["expired-callback"]();
      }
    },
    failLocalFixture(code)
    {
      for (const widget of widgets.values())
      {
        widget.options["error-callback"](code);
      }
    }
  };
}

async function verify()
{
  fs.mkdirSync(OUTPUT, { recursive: true });
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [ENGINE]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [ENGINE]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const route = (logicalPath) =>
  {
    const logical = new URL(logicalPath, baseUrl);
    if (!QUERY_MODE)
    {
      return logical.href;
    }
    const url = new URL("/index.php", baseUrl);
    url.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => url.searchParams.append(key, value));
    url.hash = logical.hash;
    return url.href;
  };
  const output = QUERY_MODE ? path.join(OUTPUT, "query") : OUTPUT;
  fs.mkdirSync(output, { recursive: true });
  if (QUERY_MODE)
  {
    const { adaptJavaScript, adaptHtml } = require("../maintenance/prepare-query-routing.cjs");
    const prepare = (directory) =>
    {
      for (const entry of fs.readdirSync(path.join(ROOT, "public", directory), { withFileTypes: true }))
      {
        const relative = directory + "/" + entry.name;
        if (entry.isDirectory())
        {
          prepare(relative);
        }
        else if (relative.endsWith(".js") && !relative.endsWith("/query-routing.js"))
        {
          const target = path.join(fixture.directory, "query", relative);
          fs.mkdirSync(path.dirname(target), { recursive: true });
          fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(path.join(ROOT, "public", relative), "utf8")));
        }
      }
    };
    prepare("assets/js");
    for (const logicalPath of ["customer-login", "customer-register", "verify-email", "forgot-password", "reset-password", "staff-login"]
      .map((name) => "/pages/auth/" + name + ".html").concat("/pages/customer/account.html", "/pages/staff/admin-dashboard.html"))
    {
      const target = path.join(fixture.directory, "query", logicalPath);
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(ROOT, "public", logicalPath), "utf8"), logicalPath, baseUrl));
    }
  }
  const server = spawn(PHP, ["-d", "display_errors=0", "-S", new URL(baseUrl).host, "tests/fixtures/auth-router.php"],
  {
    cwd: ROOT,
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: baseUrl, RYLVA_AUTH_QUERY_MODE: String(QUERY_MODE) },
    windowsHide: true,
    stdio: ["ignore", "ignore", "pipe"]
  });
  let serverLog = "";
  server.stderr.on("data", (data) => serverLog = (serverLog + data).slice(-50000));
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  let browser = null;
  try
  {
    for (let attempt = 0; attempt < 50; attempt++)
    {
      try
      {
        if ((await fetch(baseUrl + "/auth/config", { signal: AbortSignal.timeout(1000) })).status === 200)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    browser = await browserRuntime.launch({ headless: true, pipe: true, timeout: 30000 });
    const page = await browser.newPage();
    const errors = [];
    const requests = [];
    let failProfileOnce = false;
    let failCaptchaOnce = true;
    let invalidCsrfOnce = false;
    let outdatedPolicyOnce = true;
    let failVerificationOnce = false;
    let verificationRequests = 0;
    let holdResend = false;
    let heldResend = null;
    let resendRequests = 0;
    await page.setRequestInterception(true);
    page.on("pageerror", (error) => errors.push(error.message));
    page.on("request", (request) =>
    {
      requests.push(request.url());
      const requestPath = new URL(request.url()).searchParams.get("route") || new URL(request.url()).pathname;
      if (request.method() === "POST" && requestPath === "/auth/resend-code")
      {
        resendRequests++;
        if (holdResend)
        {
          heldResend = request;
          return;
        }
      }
      if (request.method() === "POST" && requestPath === "/auth/verify-email")
      {
        verificationRequests++;
        if (failVerificationOnce)
        {
          failVerificationOnce = false;
          request.respond({ status: 503, contentType: "application/json",
            body: JSON.stringify({ error: { code: "AUTH_UNAVAILABLE", message: "Local verification interruption" } }) });
          return;
        }
      }
      if (request.url().startsWith("https://challenges.cloudflare.com/turnstile/"))
      {
        if (failCaptchaOnce)
        {
          failCaptchaOnce = false;
          request.abort();
          return;
        }
        // Only this isolated test browser receives the stub. Production still loads Cloudflare directly.
        request.respond({ status: 200, contentType: "text/javascript",
          body: "(" + installLocalTurnstileFixture.toString() + ")();" });
      }
      else if (failProfileOnce && request.method() === "PATCH"
        && (new URL(request.url()).searchParams.get("route") || new URL(request.url()).pathname) === "/me")
      {
        failProfileOnce = false;
        request.respond({ status: 503, contentType: "application/json",
          body: JSON.stringify({ error: { code: "ACCOUNT_UNAVAILABLE", message: "Local service interruption" } }) });
      }
      else if (invalidCsrfOnce && request.method() === "PATCH"
        && (new URL(request.url()).searchParams.get("route") || new URL(request.url()).pathname) === "/me")
      {
        invalidCsrfOnce = false;
        request.continue({ headers: { ...request.headers(), "x-csrf-token": "invalid-local-token" } });
      }
      else if (outdatedPolicyOnce && request.method() === "POST"
        && (new URL(request.url()).searchParams.get("route") || new URL(request.url()).pathname) === "/auth/register")
      {
        outdatedPolicyOnce = false;
        const payload = JSON.parse(request.postData());
        request.continue({ postData: JSON.stringify({ ...payload, policyVersion: "outdated-local-version" }) });
      }
      else
      {
        request.continue();
      }
    });
    const fill = async (values) => page.evaluate((input) =>
    {
      for (const [name, value] of Object.entries(input))
      {
        const field = document.querySelector('input[name="' + name + '"]');
        if (!field)
        {
          throw new Error("The requested form field is missing");
        }
        if (field.type === "checkbox")
        {
          field.checked = Boolean(value);
        }
        else
        {
          field.value = value;
        }
        field.dispatchEvent(new Event("input", { bubbles: true }));
      }
    }, values);
    const authReady = () => page.waitForSelector("#auth-form", { visible: true, timeout: 15000 });
    const accountReady = () => page.waitForSelector(".account-person strong", { visible: true, timeout: 15000 });
    const capture = async (name, width = 1440) =>
    {
      await page.setViewport({ width, height: width < 600 ? 844 : 1000 });
      await page.evaluate(async () =>
      {
        await document.fonts.ready;
        await Promise.all([...document.images].map((image) => image.decode().catch(() => {})));
        await Promise.all([...document.querySelectorAll("svg image")].map((element) =>
        {
          const image = new Image();
          image.src = element.getAttribute("href");
          return image.decode().catch(() => {});
        }));
      });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "No horizontal overflow in " + name);
      await page.screenshot({ path: path.join(output, name + ".png"), fullPage: true });
    };
    const submitAuth = async () =>
    {
      await page.click("#auth-submit");
      await page.waitForFunction(() => document.getElementById("customer-auth-root")?.getAttribute("aria-busy") !== "true");
    };
    await page.setViewport({ width: 1440, height: 1000 });
    await page.goto(route("/pages/auth/customer-register.html"));
    await authReady();
    check(await page.$$eval("#auth-form input:not([type=checkbox])", (elements) => elements.every((element) => element.placeholder.length > 0)),
      "Registration fields provide useful placeholders alongside visible labels");
    check(await page.$eval("#auth-phone", (input) => input.autocomplete === "tel-national"
      && input.previousElementSibling.textContent === "+62"), "Registration displays a fixed country code with a national-number input");
    const passwordGuide = "#auth-password-requirements";
    const consentPosition = () => page.$eval(".auth-consent", (element) => element.offsetTop);
    const priorConsentPosition = await consentPosition();
    check(await page.$eval(passwordGuide, (guide) => guide.hidden), "The password checklist stays out of the way before focus");
    await page.focus("#auth-password");
    check(await page.$eval(passwordGuide, (guide) => !guide.hidden && guide.textContent.includes("Minimal 8 karakter")
      && guide.querySelectorAll('[data-met="true"]').length === 0), "Focusing an empty registration password immediately shows its rules");
    check(await consentPosition() === priorConsentPosition
      && await page.$eval(passwordGuide, (guide) => getComputedStyle(guide).position === "absolute"),
    "Password guidance overlays the form without shifting the consent row");
    await page.type("#auth-password", "12345678");
    check(await page.$eval(passwordGuide, (guide) => guide.querySelectorAll('[data-met="true"]').length === 2),
      "A common password meets the length rules while its common-password rule remains unchecked");
    await capture("register-password-guidance-mobile", 390);
    await page.setViewport({ width: 1440, height: 1000 });
    await page.focus("#auth-confirmPassword");
    check(await page.$eval(passwordGuide, (guide) => guide.hidden), "Password guidance closes on leaving the field");
    await page.waitForSelector('[data-auth-action="captcha-retry"]', { visible: true });
    check(await page.$eval("#auth-submit", (element) => element.disabled), "A failed CAPTCHA script blocks submission and offers retry");
    await page.click('[data-auth-action="captcha-retry"]');
    await page.waitForSelector("[data-local-captcha]", { visible: true });
    await page.evaluate(() => window.turnstile.failLocalFixture("600010"));
    check(await page.$eval("#auth-captcha-state", (state) => state.textContent.includes("Kode Turnstile 600010")),
      "Customer forms surface the provider's error code for a failed Turnstile challenge");
    await page.click('[data-auth-action="captcha-retry"]');
    await page.waitForSelector("[data-local-captcha]", { visible: true });
    check(await page.$eval("#auth-submit", (element) => element.disabled), "Registration stays disabled before CAPTCHA verification");
    const password = "LocalBrowser-" + crypto.randomBytes(12).toString("hex");
    await fill({ name: "Browser Plant Owner", phone: "8123456789", email: "browser@auth.example.test",
      password, confirmPassword: password, consent: true });
    await page.click("[data-local-captcha]");
    await page.waitForFunction(() => !document.getElementById("auth-submit").disabled);
    await page.evaluate(() => window.turnstile.expireLocalFixture());
    check(await page.$eval("#auth-submit", (element) => element.disabled), "An expired CAPTCHA response disables submission again");
    await page.click("[data-local-captcha]");
    await capture("register-desktop");
    await capture("register-mobile", 390);
    await page.setViewport({ width: 1440, height: 1000 });
    await submitAuth();
    await page.waitForSelector('[data-auth-action="reload"]', { visible: true });
    await page.click('[data-auth-action="reload"]');
    await page.waitForFunction(() => !document.getElementById("auth-consent").checked);
    check(await page.$eval("#auth-name", (element) => element.value === "Browser Plant Owner"),
      "A policy version conflict retains form fields and requires consent again");
    await page.waitForSelector("[data-local-captcha]", { visible: true });
    await fill({ consent: true });
    await page.click("[data-local-captcha]");
    await submitAuth();
    await page.waitForSelector("#auth-code", { visible: true });
    check(await page.$("#auth-submit") === null, "OTP verification has no redundant submit button");
    check(await page.$eval("#auth-code", (element) => element.autocomplete === "one-time-code" && element.inputMode === "numeric"),
      "OTP retains native one-time-code autofill and the numeric mobile keyboard");
    check(await page.$eval("#auth-resend", (element) =>
    {
      const style = getComputedStyle(element);
      return style.borderTopWidth === "0px" && style.backgroundColor === "rgba(0, 0, 0, 0)";
    }), "Resend is an accessible text action without a frame");
    await capture("verify-desktop");
    await capture("verify-mobile", 390);
    check(await page.$eval("#auth-notice", (element) => element.hidden), "The OTP screen omits the redundant registration notice");
    control("expire-registration-cooldown");
    await page.reload({ waitUntil: "networkidle0" });
    await page.evaluate(() =>
    {
      const nativeNow = Date.now;
      window.rylvaRestoreFixtureClock = () =>
      {
        Date.now = nativeNow;
        delete window.rylvaRestoreFixtureClock;
      };
      Date.now = () => nativeNow() + 61000;
    });
    await page.waitForFunction(() => document.getElementById("auth-resend")?.disabled === false);
    holdResend = true;
    const resendRequest = page.waitForRequest((request) =>
    {
      const target = new URL(request.url());
      return request.method() === "POST" && (target.searchParams.get("route") || target.pathname) === "/auth/resend-code";
    });
    await page.click("#auth-resend");
    await resendRequest;
    await page.evaluate(() => window.rylvaRestoreFixtureClock());
    check(await page.$eval("#auth-resend", (element) => element.disabled && element.textContent === "Meminta kode baru…"),
      "Resend immediately shows its busy state while the HTTP request is pending");
    await page.$eval("#auth-resend", (element) => element.click());
    check(resendRequests === 1, "A second click during resend cannot create a duplicate request");
    await capture("resend-loading-mobile", 390);
    holdResend = false;
    await heldResend.continue();
    await page.waitForFunction(() => document.getElementById("customer-auth-root").getAttribute("aria-busy") === "false"
      && document.getElementById("auth-announcement").textContent.includes("Permintaan kode baru diterima"));
    check(await page.$eval("#auth-code", (element) => !element.readOnly),
      "The OTP input unlocks after resend is accepted without waiting for email delivery");
    check(await page.$eval("#auth-resend", (element) => element.disabled && /dtk/.test(element.textContent)),
      "The resend cooldown remains enforced after the HTTP response has completed");
    await capture("resend-accepted-mobile", 390);
    control("deliver");
    const mails = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    const otp = mails.findLast((message) => message.recipient === "browser@auth.example.test").body.match(/:\s*(\d{6})/)[1];
    const otpLayout = () => page.evaluate(() =>
    {
      const panel = document.querySelector(".auth-form-area").getBoundingClientRect();
      const title = document.getElementById("auth-title").getBoundingClientRect();
      return { top: panel.top + scrollY, height: panel.height, titleTop: title.top + scrollY,
        titleCenter: title.left + title.width / 2, panelCenter: panel.left + panel.width / 2,
        outline: getComputedStyle(document.getElementById("auth-title")).outlineStyle };
    });
    const initialLayout = await otpLayout();
    check(initialLayout.outline === "none" && Math.abs(initialLayout.titleCenter - initialLayout.panelCenter) < 1,
      "The programmatically focused OTP heading stays centered without a border");
    const wrongOtp = otp.slice(0, 5) + String((Number(otp[5]) + 1) % 10);
    await page.click("#auth-code");
    await page.keyboard.type(wrongOtp.slice(0, 5));
    check(verificationRequests === 0, "Five digits do not submit an incomplete code");
    await page.keyboard.type(wrongOtp[5]);
    await page.waitForFunction(() => !document.getElementById("auth-code-error").hidden
      && document.getElementById("customer-auth-root").getAttribute("aria-busy") === "false");
    check(verificationRequests === 1 && await page.$eval("#auth-code", (element) => !element.readOnly && !element.disabled),
      "A wrong code leaves the native OTP input editable");
    check(await page.$eval("#auth-notice", (element) => element.hidden)
      && await page.$$eval(".auth-code-feedback > p", (elements) => elements.filter((element) => !element.hidden).length === 1),
      "A wrong code shows one concise inline error without a duplicate notification");
    const errorLayout = await otpLayout();
    check(Math.abs(errorLayout.top - initialLayout.top) < 1 && Math.abs(errorLayout.height - initialLayout.height) < 1
      && Math.abs(errorLayout.titleTop - initialLayout.titleTop) < 1,
      "The heading and card remain stationary while typing and after an invalid code");
    await capture("verify-invalid-mobile", 390);
    failVerificationOnce = true;
    const firstSlot = await page.$eval(".auth-code-slots span", (element) =>
    {
      const rect = element.getBoundingClientRect();
      return { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
    });
    await page.mouse.click(firstSlot.x, firstSlot.y);
    const selection = await page.$eval("#auth-code", (element) => ({ start: element.selectionStart,
      end: element.selectionEnd, length: element.value.length, invalid: element.getAttribute("aria-invalid"),
      active: document.activeElement.id, readOnly: element.readOnly, disabled: element.disabled }));
    check(selection.start === 0 && selection.end === 6,
      "Clicking an invalid full code selects it for replacement");
    await page.keyboard.type(otp);
    await page.waitForSelector("#auth-verify-retry", { visible: true, timeout: 8000 }).catch(async () =>
    {
      const state = await page.$eval("#auth-code", (element) => ({ length: element.value.length,
        selectionStart: element.selectionStart, selectionEnd: element.selectionEnd,
        disabled: element.disabled, readOnly: element.readOnly, invalid: element.getAttribute("aria-invalid") }));
      throw new Error("OTP replacement did not reach recovery: " + JSON.stringify({ verificationRequests, state, errors }));
    });
    check(verificationRequests === 2 && await page.$eval("#auth-code", (element) => element.value.length === 6),
      "Clicking a full invalid code and typing a replacement sends exactly once and retains it on service failure");
    await page.evaluate(() =>
    {
      const input = document.getElementById("auth-code");
      input.dispatchEvent(new Event("change", { bubbles: true }));
      input.dispatchEvent(new Event("input", { bubbles: true }));
    });
    check(verificationRequests === 2, "Repeated input and autofill events do not repeat a failed verification request");
    await page.setOfflineMode(true);
    await page.waitForFunction(() => document.getElementById("auth-verify-retry").disabled);
    check(verificationRequests === 2, "Offline recovery retains the code without sending another request");
    await page.setOfflineMode(false);
    await page.waitForFunction(() => !document.getElementById("auth-verify-retry").disabled);
    check(verificationRequests === 2, "Reconnecting does not silently resubmit an OTP");
    await page.click("#auth-verify-retry");
    await accountReady();
    check(verificationRequests === 3, "The replacement code verifies successfully and reaches the account after recovery");
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Browser Plant Owner"), "Registration and verification reach the real owner profile");
    check(await page.evaluate(() => !document.body.textContent.includes("Nadia Pratama")), "Backend account pages do not fall back to the sample customer");
    check(await page.evaluate(() => window.RylvaAccountPreviewControl === undefined), "Production mode does not expose preview controls");
    await page.evaluate(() => sessionStorage.setItem("rylva-account-preview-access-v1", "signed-out"));
    await page.click('[data-storefront-page="Akun"]');
    await accountReady();
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Browser Plant Owner"),
      "Account navigation uses the real session even when preview storage says signed out");
    await page.click('[data-account-action="profile"]');
    await page.waitForSelector("#account-name", { visible: true });
    await fill({ name: "Updated Browser Owner", phone: "081234567890" });
    failProfileOnce = true;
    await page.click("#account-submit");
    await page.waitForFunction(() => document.getElementById("account-form-error").textContent.length > 0);
    check(await page.$eval("#account-name", (element) => element.value === "Updated Browser Owner"), "A service failure preserves the profile draft");
    invalidCsrfOnce = true;
    await page.click("#account-submit");
    await page.waitForSelector('[data-account-action="reconcile"]', { visible: true });
    check(await page.$eval("#account-name", (element) => element.value === "Updated Browser Owner"), "CSRF rejection preserves the profile draft without silently resubmitting it");
    await page.click('[data-account-action="reconcile"]');
    await page.waitForFunction(() => !document.getElementById("account-submit").disabled);
    await page.click("#account-submit");
    await page.waitForFunction(() => !document.getElementById("account-dialog").open);
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Updated Browser Owner"), "Retry persists the profile draft through the real API");
    await page.reload();
    await accountReady();
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Updated Browser Owner"), "The saved profile survives a document reload");
    await capture("account-desktop");
    await capture("account-mobile", 390);
    await page.setViewport({ width: 1440, height: 1000 });
    await page.click('[data-account-panel="security"]');
    await page.waitForSelector('[data-account-action="password"]');
    await page.click('[data-account-action="password"]');
    const newPassword = "ChangedBrowser-" + crypto.randomBytes(12).toString("hex");
    await fill({ currentPassword: "incorrect-current-password", newPassword, confirmPassword: newPassword });
    await page.click("#account-submit");
    await page.waitForFunction(() => document.getElementById("account-currentPassword-error").textContent.length > 0);
    check(await page.$eval("#account-newPassword", (element) => element.value.length > 0), "Failed password reauthentication preserves the new password fields in memory");
    await fill({ currentPassword: password });
    await page.click("#account-submit");
    await page.waitForFunction(() => !document.getElementById("account-dialog").open);
    check(await page.$eval("#account-feedback", (element) => element.textContent.includes("Kata sandi berhasil diperbarui")), "The account security form confirms a real password update");

    await page.click('[data-account-panel="privacy"]');
    await page.click('[data-account-action="logout"]');
    await page.click("#account-submit");
    await page.waitForSelector('[data-account-action="accessHelp"]');
    check(await page.$eval("#account-panel-title", (element) => element.textContent.includes("Sudah Keluar")), "Logout ends the server session and displays a recovery action");
    await page.click('[data-account-action="accessHelp"]');
    await authReady();
    await page.waitForSelector("[data-local-captcha]", { visible: true });
    check(await page.$eval("#auth-submit", (element) => element.disabled),
      "Customer login prepares CAPTCHA on load and waits before the first password attempt");
    check((new URL(page.url()).searchParams.get("route") || new URL(page.url()).pathname) === "/pages/auth/customer-login.html",
      "The post-logout login action opens the real login page instead of an access-help dialog");
    await page.goto(route("/pages/auth/forgot-password.html"));
    await authReady();
    for (const width of [1440, 768, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      const geometry = await page.evaluate(() =>
      {
        const panel = document.querySelector(".auth-form-area").getBoundingClientRect();
        const input = document.getElementById("auth-email").getBoundingClientRect();
        return { width: panel.width, height: panel.height, inputHeight: input.height };
      });
      check(geometry.width <= 560 && geometry.height < 500 && geometry.inputHeight === 52,
        "The initial recovery form stays compact with a readable email field at " + width + "px");
      await capture("forgot-form-" + width, width);
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await fill({ email: "not-registered@auth.example.test" });
    const recoveryCounts = control("recovery-counts");
    await submitAuth();
    await page.waitForSelector(".auth-result");
    check(control("recovery-counts") === recoveryCounts,
      "Submitting an unregistered email from the browser creates no recovery email or reset token");
    check(await page.$eval(".auth-result", (element) =>
      element.textContent.includes("Email Belum Terdaftar") && !element.querySelector(".auth-result-check")),
      "An unknown email opens the dedicated not-registered page without a success check mark");
    for (const width of [1440, 390, 320])
    {
      await capture("email-not-registered-" + width, width);
    }
    await page.click('[data-auth-action="edit-email"]');
    await authReady();
    check(await page.$eval("#auth-email", (element) =>
      element.value === "not-registered@auth.example.test" && element === document.activeElement),
      "The return action restores the email and focuses the editable recovery form");
    await fill({ email: "browser@auth.example.test" });
    await submitAuth();
    await page.waitForSelector(".auth-result");
    check(await page.$eval(".auth-result", (element) => !element.textContent.includes("pratinjau")), "The live recovery result uses the correct email status copy");
    control("deliver");
    const resetMails = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    const resetToken = resetMails.find((message) => message.recipient === "browser@auth.example.test" && message.body.includes("#token="))
      .body.match(/#token=([a-f0-9]{64})/)[1];
    await page.goto(route("/pages/auth/reset-password.html#token=" + resetToken));
    await authReady();
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.$eval(".auth-form-area", (element) =>
      {
        const panel = element.getBoundingClientRect();
        const button = element.querySelector("#auth-submit").getBoundingClientRect();
        return panel.width <= 560 && !parseFloat(getComputedStyle(element).minHeight)
          && panel.bottom - button.bottom <= 40;
      }),
        "The initial reset form follows its content without a fixed minimum height at " + width + "px");
      await capture("reset-form-" + width, width);
    }
    await page.setViewport({ width: 1440, height: 1000 });
    check(!page.url().includes(resetToken), "Reset removes the secret fragment from browser history before form use");
    check(!requests.some((url) => url.split("#")[0].includes(resetToken)), "The reset token is absent from the HTTP request target");
    const resetPassword = "ResetBrowser-" + crypto.randomBytes(12).toString("hex");
    await fill({ password: resetPassword, confirmPassword: resetPassword });
    await submitAuth();
    await page.waitForSelector(".auth-result");
    check(await page.$eval("#auth-title", (element) => element.textContent.includes("Berhasil Diubah")), "The reset form submits the in-memory token and changes the database password");
    const resultLayout = await page.evaluate(() =>
    {
      const panel = document.querySelector(".auth-form-area").getBoundingClientRect();
      const icon = document.querySelector(".auth-result-check").getBoundingClientRect();
      return { height: panel.height, width: panel.width,
        centered: Math.abs(icon.left + icon.width / 2 - panel.left - panel.width / 2) < 1,
        square: icon.width === icon.height };
    });
    check(resultLayout.height < 500 && resultLayout.width <= 560 && resultLayout.centered && resultLayout.square,
      "The password-reset result uses a compact card with a centered square check icon");
    await capture("reset-result-desktop");
    await capture("reset-result-mobile", 390);
    await page.click('[data-auth-action="login"]');
    await authReady();
    check((new URL(page.url()).searchParams.get("route") || new URL(page.url()).pathname) === "/pages/auth/customer-login.html",
      "The reset result returns to login through its actual action button");
    await capture("login-desktop");
    await capture("login-mobile", 390);
    await fill({ email: "browser@auth.example.test", password: resetPassword });
    await page.click("[data-local-captcha]");
    await page.waitForFunction(() => !document.getElementById("auth-submit").disabled);
    await page.click("#auth-submit");
    await accountReady();
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Updated Browser Owner"), "The replacement password authenticates through the original login UI");
    const unavailablePage = await browser.newPage();
    unavailablePage.on("pageerror", (error) => errors.push(error.message));
    await unavailablePage.setRequestInterception(true);
    unavailablePage.on("request", (request) =>
    {
      if (["/customer-auth-adapter.js", "/account-adapter.js", "/backend-client.js"].some((suffix) => request.url().endsWith(suffix)))
      {
        request.abort();
      }
      else
      {
        request.continue();
      }
    });
    await unavailablePage.goto(route("/pages/auth/customer-login.html"));
    await unavailablePage.waitForSelector(".auth-error-page");
    check(await unavailablePage.$("#auth-form") === null, "Missing backend scripts show an error instead of offering simulated authentication");
    await unavailablePage.goto(route("/pages/customer/account.html"));
    await unavailablePage.waitForSelector(".account-empty");
    check(await unavailablePage.$(".account-person") === null
      && await unavailablePage.evaluate(() => !document.body.textContent.includes("Nadia Pratama")),
      "Missing account scripts never expose the sample profile as authenticated data");
    await unavailablePage.close();
    control("reset-rate-fixture");
    const staffPage = await browser.newPage();
    staffPage.on("pageerror", (error) => errors.push(error.message));
    await staffPage.setRequestInterception(true);
    staffPage.on("request", (request) =>
    {
      if (new URL(request.url()).origin !== baseUrl)
      {
        request.respond({ status: 200, contentType: "text/javascript", body: "" });
      }
      else
      {
        request.continue();
      }
    });
    await staffPage.evaluateOnNewDocument(installLocalTurnstileFixture);
    await staffPage.goto(route("/pages/auth/staff-login.html?role=superadmin"));
    await staffPage.waitForSelector('#auth-view [data-form="login"]');
    await staffPage.waitForNetworkIdle({ idleTime: 200, timeout: 12000 });
    check(await staffPage.evaluate(async () =>
    {
      const fetchOriginal = window.fetch;
      let count = 0;
      window.fetch = (...argumentsList) =>
      {
        count++;
        return fetchOriginal(...argumentsList);
      };
      try
      {
        const channel = window.RylvaBackend.channel("/staff/auth/config");
        const results = await Promise.all([channel.loadConfiguration(), channel.loadConfiguration(), channel.loadConfiguration()]);
        return count === 1 && results.every((result) => result.csrfToken === results[0].csrfToken);
      }
      finally
      {
        window.fetch = fetchOriginal;
      }
    }), "Concurrent staff configuration loads share one request and one CSRF context");
    check(await staffPage.$eval(".auth-demo", (element) => element.hidden), "Live staff login hides the demonstration warning");
    await staffPage.type("#email", "admin@auth.example.test");
    await staffPage.type("#password", fixture.password);
    await staffPage.click('[data-local-captcha="true"]');
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForSelector('#auth-view [data-form="mfa"]');
    check(await staffPage.$('[data-view="backup-code"]') === null, "An Admin cannot reveal backup login by adding a SuperAdmin query parameter");
    await staffPage.waitForSelector('[data-local-captcha="true"]');
    await staffPage.click('[data-local-captcha="true"]');
    const totp = control("totp");
    await staffPage.type("#code", totp);
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForFunction(() => document.documentElement.dataset.staffSession === "ready");
    check(await staffPage.$eval("#preview-role", (element) => element.textContent.startsWith("Admin")),
      "The staff form reaches the dashboard using the real local backend and a current TOTP code");
    check(await staffPage.evaluate((password) => ![...Object.values(localStorage), ...Object.values(sessionStorage)]
      .some((value) => value.includes(password)), fixture.password),
      "The staff form keeps passwords outside browser storage");
    await staffPage.screenshot({ path: path.join(output, "staff-authenticated.png"), fullPage: true });
    await Promise.all([
      staffPage.waitForNavigation({ waitUntil: "networkidle0" }),
      staffPage.click("#dashboard-staff-logout")
    ]);
    await staffPage.waitForSelector('#auth-view [data-form="login"]');
    check(await staffPage.evaluate(async () =>
    {
      try
      {
        await window.RylvaBackend.channel("/staff/auth/config").request("/staff/auth/session");
        return false;
      }
      catch (error)
      {
        return error.status === 401;
      }
    }), "Staff logout revokes the server session and returns to a usable login form");
    const backupFixture = JSON.parse(control("staff-backup-fixture"));
    await staffPage.$eval("#email", (input) => input.value = "");
    await staffPage.type("#email", "superadmin@auth.example.test");
    await staffPage.type("#password", fixture.password);
    await staffPage.waitForSelector('[data-local-captcha="true"]');
    await staffPage.click('[data-local-captcha="true"]');
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForSelector('[data-view="backup-code"]');
    await staffPage.click('[data-view="backup-code"]');
    await staffPage.waitForSelector('[data-local-captcha="true"]');
    await staffPage.click('[data-local-captcha="true"]');
    await staffPage.type("#backup-code", backupFixture.code);
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForFunction(() => document.documentElement.dataset.staffSession === "ready");
    check(await staffPage.$eval("#preview-role", (element) => element.textContent.startsWith("SuperAdmin")),
      "The live SuperAdmin backup form establishes the correct server-side role");
    const invitedEmail = "browser-staff@auth.example.test";
    await staffPage.evaluate(async (password, email) =>
    {
      const client = window.RylvaBackend.channel("/staff/auth/config");
      await client.request("/staff/auth/invite", { email, name: "Admin Browser", currentPassword: password });
    }, fixture.password, invitedEmail);
    const invitation = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n")
      .map((line) => JSON.parse(line)).findLast((entry) => entry.recipient === invitedEmail);
    const activationToken = invitation.body.match(/#activation=([a-f0-9]{64})/)[1];
    await Promise.all([
      staffPage.waitForNavigation({ waitUntil: "networkidle0" }),
      staffPage.click("#dashboard-staff-logout")
    ]);
    await staffPage.waitForSelector('#auth-view [data-form="login"]');
    const loginDocument = await staffPage.evaluate(() => performance.timeOrigin);
    await staffPage.goto(route("/pages/auth/staff-login.html#activation=" + activationToken));
    await staffPage.waitForSelector("#new-password");
    check(await staffPage.evaluate(() => performance.timeOrigin) === loginDocument,
      "Opening an activation fragment on the current login document switches to enrollment without a reload");
    check(new URL(staffPage.url()).hash === "", "Opening staff activation removes its token from the browser URL");
    await staffPage.type("#new-password", fixture.password);
    await staffPage.type("#confirm-password", fixture.password);
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForSelector("#auth-enrollment-key");
    const enrollmentSecret = await staffPage.$eval("#auth-enrollment-key", (element) => element.textContent.replace(/\s/g, ""));
    const validCode = currentTotp(enrollmentSecret);
    const invalidCode = (validCode[0] === "0" ? "1" : "0") + validCode.slice(1);
    await staffPage.type("#code", invalidCode);
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForFunction(() => document.getElementById("staff-auth-feedback")?.textContent.includes("belum sesuai"));
    check(await staffPage.$eval("#code", (input) => !input.readOnly && !input.disabled),
      "Wrong live enrollment codes remain editable after server validation");
    await staffPage.type("#code", currentTotp(enrollmentSecret));
    await staffPage.click('#auth-view [type="submit"]');
    await staffPage.waitForFunction(() => document.getElementById("auth-title")?.textContent.includes("berhasil diaktifkan"));
    check(await staffPage.$("#auth-enrollment-key") === null, "Successful enrollment clears the displayed authenticator key");
    check(await staffPage.evaluate((secret, password) =>
      [...Object.values(localStorage), ...Object.values(sessionStorage)]
        .every((value) => !value.includes(secret) && !value.includes(password)), enrollmentSecret, fixture.password),
      "Live enrollment does not persist passwords or authenticator secrets in browser storage");
    await staffPage.close();
    control("reset-rate-fixture");
    const addressPage = await browser.newPage();
    addressPage.on("pageerror", (error) => errors.push(error.message));
    await addressPage.setViewport({ width: 1440, height: 1000 });
    await addressPage.goto(route("/pages/auth/customer-login.html"));
    await addressPage.waitForSelector("#auth-form");
    await addressPage.evaluate(async (password) =>
    {
      await window.RylvaBackend.request("/auth/login", { email: "customer@auth.example.test", password,
        captchaToken: "local-fixture-login" });
      window.RylvaBackend.recover();
    }, fixture.password);
    await addressPage.goto(route("/pages/customer/account.html?section=addresses"));
    await addressPage.waitForSelector('[data-account-action="addAddress"]');
    await addressPage.click('[data-account-action="addAddress"]');
    await addressPage.click('[data-account-action="manualAddress"]');
    await addressPage.waitForSelector("#account-street");
    await addressPage.waitForSelector("#account-recipientPhone-country");
    check(await addressPage.$eval("#account-recipientPhone-country", (prefix) => prefix.textContent === "+62"),
      "Address editing displays the same country prefix as registration");
    const addressValues = { label: "Rumah Browser", recipient: "Penerima Browser", recipientPhone: "81234567890",
      street: "Jalan Pengujian Nomor 10", village: "Kelurahan Contoh", district: "Kecamatan Contoh",
      city: "Bandung", province: "Jawa Barat", postcode: "40111", note: "Pagar contoh" };
    await addressPage.evaluate((values) =>
    {
      for (const [field, value] of Object.entries(values))
      {
        const input = document.getElementById("account-" + field);
        input.value = value;
        input.dispatchEvent(new Event("input", { bubbles: true }));
      }
    }, addressValues);
    await addressPage.click("#account-submit");
    await addressPage.waitForSelector(".account-address");
    check(await addressPage.$eval(".account-address", (element) => element.textContent.includes("Rumah Browser")
      && element.textContent.includes("+6281234567890") && element.dataset.primary === "true"),
      "The manual address form saves the canonical number through the real backend and displays the primary address");
    await addressPage.reload();
    await addressPage.waitForSelector(".account-address");
    check(await addressPage.$eval(".account-address-street", (element) => element.textContent.includes("Nomor 10")),
      "A saved address survives a full page reload without preview storage");
    await addressPage.screenshot({ path: path.join(output, "account-address-live.png"), fullPage: true });
    await addressPage.click('[data-account-panel="profile"]');
    await addressPage.click('[data-account-action="email"]');
    await addressPage.type("#account-email", "browser-changed@auth.example.test");
    await addressPage.type("#account-currentPassword", fixture.password);
    await addressPage.click("#account-submit");
    await addressPage.waitForSelector("#account-code");
    check(await addressPage.$$eval(".account-change-summary dd", (items) => items.length === 2
      && items[0].textContent.includes("customer@auth.example.test") && items[1].textContent.includes("browser-changed@auth.example.test")),
      "The live email dialog keeps the current and pending email addresses distinct");
    const changeMail = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n")
      .map((line) => JSON.parse(line)).findLast((entry) => entry.recipient === "browser-changed@auth.example.test");
    const code = changeMail.body.match(/\b([0-9]{6})\b/)[1];
    const wrongCode = (code[0] === "0" ? "1" : "0") + code.slice(1);
    await addressPage.type("#account-code", wrongCode);
    await addressPage.click("#account-submit");
    await addressPage.waitForFunction(() => !document.getElementById("account-submit").disabled
      && document.getElementById("account-code-error").textContent.length > 0);
    check(await addressPage.$eval("#account-code", (input) => !input.disabled && input.value === ""),
      "A wrong live email-change code is cleared and remains editable");
    await addressPage.type("#account-code", code);
    await addressPage.click("#account-submit");
    await addressPage.waitForFunction(() => !document.getElementById("account-dialog").open);
    check(await addressPage.$eval("#account-feedback", (element) => element.textContent.includes("Email baru berhasil diverifikasi")),
      "The live email form confirms a real verified email change");
    await addressPage.screenshot({ path: path.join(output, "account-email-live.png"), fullPage: true });
    await addressPage.close();
    check(errors.length === 0, "All live authentication and profile flows finish without browser exceptions");
    const report = { passed: true, checkedAt: new Date().toISOString(), queryMode: QUERY_MODE, engine: ENGINE, count: checks.length,
      checks, browserErrors: errors, captcha: "Isolated local provider stub; no real CAPTCHA was solved", hostedServicesTested: false };
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, queryMode: QUERY_MODE, count: checks.length }));
  }
  catch (error)
  {
    fs.writeFileSync(path.join(fixture.directory, "browser-server.log"), serverLog);
    const pages = await browser?.pages();
    const active = pages?.at(-1);
    if (active)
    {
      const diagnostic = await active.evaluate(() => ({
        title: document.getElementById("auth-title")?.textContent,
        form: document.querySelector("#auth-view form")?.dataset.form,
        feedback: document.getElementById("staff-auth-feedback")?.textContent,
        submitDisabled: document.querySelector('#auth-view [type="submit"]')?.disabled,
        captchaStatus: document.querySelector('#staff-captcha [role="status"]')?.textContent
      })).catch(() => ({}));
      fs.writeFileSync(path.join(output, "failure-state.json"), JSON.stringify(diagnostic, null, 2));
    }
    throw error;
  }
  finally
  {
    await browser?.close();
    server.kill();
    if (server.exitCode === null)
    {
      await new Promise((resolve) => server.once("exit", resolve));
    }
  }
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
