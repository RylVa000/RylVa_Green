"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { prepareFixture } = require("./verify-google-http.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptJavaScript, adaptHtml } = require("../maintenance/prepare-query-routing.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");

function installCaptcha()
{
  const widgets = new Map();
  window.turnstile = {
    render(container, settings)
    {
      const id = "fixture-" + widgets.size;
      const button = document.createElement("button");
      button.type = "button";
      button.dataset.googleTestCaptcha = "true";
      button.textContent = "Pemeriksaan lokal";
      button.addEventListener("click", () => settings.callback("local-fixture-" + settings.action));
      container.append(button);
      widgets.set(id, container);
      return id;
    },
    reset()
    {
    },
    remove(id)
    {
      widgets.get(id)?.replaceChildren();
      widgets.delete(id);
    }
  };
}

async function verify()
{
  const { fixture, env } = prepareFixture("mysql");
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logical) =>
  {
    const source = new URL(logical, origin);
    const target = new URL("/index.php", origin);
    target.searchParams.set("route", source.pathname);
    source.searchParams.forEach((value, key) => target.searchParams.append(key, value));
    return target.href;
  };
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
  const htmlPath = "/pages/auth/customer-login.html";
  for (const logicalPath of [htmlPath, "/pages/customer/account.html", "/pages/auth/verify-email.html"])
  {
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(ROOT, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const output = path.join(ROOT, "storage/reports/foundation/google-browser");
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(output, "browser-errors.log"), "");
  const server = spawn(PHP, ["-d", "display_errors=0", "-d", "log_errors=1", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  { cwd: ROOT, env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" },
    windowsHide: true, stdio: ["ignore", "ignore", "pipe"] });
  let log = "";
  server.stderr.on("data", (data) => log = (log + data.toString()).slice(-40000));
  let browser;
  const checks = [];
  const screenshots = [];
  const errors = [];
  let passwordGate = null;
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const fill = async (page, selector, value) =>
  {
    await page.$eval(selector, (element, text) =>
    {
      element.value = text;
      element.dispatchEvent(new Event("input", { bubbles: true }));
    }, value);
  };
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        if ((await fetch(origin + "/auth/config")).status === 200)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    browser = await runtime.launch({ headless: true, pipe: true });
    const open = async (code, remember = false) =>
    {
      const context = await browser.createBrowserContext();
      const page = await context.newPage();
      page.setDefaultTimeout(15000);
      await page.setViewport({ width: 1440, height: 1000 });
      await page.evaluateOnNewDocument(installCaptcha);
      await page.evaluateOnNewDocument(() =>
      {
        const originalInterval = window.setInterval;
        const originalNow = performance.now.bind(performance);
        let timeOffset = 0;
        let refresh;
        Object.defineProperty(performance, "now", { value: () => originalNow() + timeOffset });
        window.setInterval = (callback, delay, ...values) =>
        {
          if (delay === 60000)
          {
            refresh = callback;
          }
          return originalInterval(callback, delay, ...values);
        };
        window.runFixtureAccountRefresh = () =>
        {
          timeOffset += 6000;
          return refresh?.();
        };
      });
      page.on("pageerror", (error) =>
      {
        errors.push(error.message);
        fs.appendFileSync(path.join(output, "browser-errors.log"), error.stack + "\n");
      });
      await page.setRequestInterception(true);
      page.on("request", async (request) =>
      {
        const url = new URL(request.url());
        if (url.searchParams.get("route") === "/auth/google/link" && passwordGate)
        {
          await passwordGate;
        }
        if (url.origin === "https://accounts.google.com")
        {
          const callback = "/auth/google/callback?state=" + url.searchParams.get("state")
            + (code === "cancelled" ? "&error=access_denied" : "&code=" + code);
          request.respond({ status: 302, headers: { Location: route(callback) } });
        }
        else if (url.origin === origin || url.protocol === "data:")
        {
          request.continue();
        }
        else
        {
          request.abort();
        }
      });
      await page.goto(route(htmlPath));
      await page.waitForSelector('[data-auth-action="google"]');
      await page.waitForSelector("#auth-remember");
      check(!await page.$eval("#auth-remember", (element) => element.checked),
        "Remembered browser sign-in always requires a customer opt-in");
      if (remember)
      {
        await page.click("#auth-remember");
      }
      await page.click('[data-auth-action="google"]');
      await page.waitForFunction(() => new URL(location.href).searchParams.has("google")
        || new URL(location.href).searchParams.has("googleResult"));
      return { context, page };
    };
    const capture = async (page, name) =>
    {
      await page.evaluate(() => document.fonts.ready);
      for (const width of [1440, 390])
      {
        await page.setViewport({ width, height: width === 390 ? 844 : 1000 });
        check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
          "The Google flow has no horizontal overflow at " + width + "px: " + name);
        const file = name + "-" + width + ".png";
        await page.screenshot({ path: path.join(output, file), fullPage: true });
        screenshots.push(file);
      }
      await page.setViewport({ width: 1440, height: 1000 });
    };
    let { context, page } = await open("browser-new", true);
    await page.waitForSelector("#google-consent");
    check(await page.$eval(".auth-preview-note", (element) => element.hidden), "The live Google flow never presents prototype controls");
    await capture(page, "google-consent");
    await page.click("[data-google-test-captcha]");
    await page.waitForFunction(() => !document.querySelector("#google-form [type='submit']").disabled);
    await page.click("#google-form [type='submit']");
    check(await page.$("#google-consent") !== null, "Native required consent prevents accidental Google registration");
    await page.click("#google-consent");
    await Promise.all([page.waitForNavigation(), page.click("#google-form [type='submit']")]);
    check(new URL(page.url()).searchParams.get("route") === "/pages/customer/account.html", "Successful Google signup preserves query routing to the customer account");
    await page.waitForSelector('[data-account-action="profile"]');
    const rememberedCookie = (await page.cookies()).find((cookie) => cookie.name === "__Host-rg_remember");
    check(rememberedCookie?.httpOnly && rememberedCookie.secure && rememberedCookie.expires > Date.now() / 1000 + 13 * 86400,
      "Google login through the browser sets a secure persistent device cookie");
    const secondTab = await context.newPage();
    await secondTab.setRequestInterception(true);
    secondTab.on("request", (request) =>
    {
      if (new URL(request.url()).origin === origin || request.url().startsWith("data:"))
      {
        request.continue();
      }
      else
      {
        request.abort();
      }
    });
    await page.deleteCookie({ name: "__Host-rg_sid", url: origin });
    await Promise.all([page.reload(), secondTab.goto(route("/pages/customer/account.html"))]);
    await Promise.all([
      page.waitForSelector('[data-account-action="profile"]'),
      secondTab.waitForSelector('[data-account-action="profile"]')
    ]);
    check((await page.cookies()).some((cookie) => cookie.name === "__Host-rg_remember" && cookie.value !== rememberedCookie.value),
      "Two restored browser tabs recover after losing their session cookie and rotate their remembered device token");
    await secondTab.close();
    check(await page.$$eval('[data-account-action="refresh"]', (elements) => elements.length === 0),
      "A healthy customer profile has no routine manual refresh controls");
    check(await page.$$eval('[data-account-action="profile"]', (elements) => elements.length === 1),
      "Name and phone use one clearly placed Edit profile action");
    await capture(page, "google-account-profile");
    await page.evaluate(() =>
    {
      const read = window.RylvaAccountAdapter.getSnapshot;
      window.fixtureAccountReads = 0;
      window.RylvaAccountAdapter.getSnapshot = async (options) =>
      {
        window.fixtureAccountReads++;
        const account = await read(options);
        return { ...account, name: "Automatically Updated Owner" };
      };
    });
    await page.evaluate(() => window.runFixtureAccountRefresh());
    check(await page.$eval(".account-person strong", (element) => element.textContent === "Automatically Updated Owner"),
      "Scheduled background reads update profile data without a manual button");
    await page.evaluate(() => window.savedProfileControl = document.querySelector('[data-account-action="profile"]'));
    await page.evaluate(() => window.runFixtureAccountRefresh());
    check(await page.evaluate(() => window.savedProfileControl === document.querySelector('[data-account-action="profile"]')),
      "An unchanged background snapshot preserves the existing controls");
    await page.click('[data-account-panel="security"]');
    await page.waitForSelector(".account-sessions");
    check(await page.$$eval('[data-account-action="refresh"]', (elements) => elements.length === 0)
      && await page.$eval(".account-session strong", (element) => !element.textContent.includes("Mozilla/")),
    "Security shows readable device names without routine activity refresh controls");
    await capture(page, "google-account-security");
    await page.click('[data-account-panel="profile"]');
    await page.click('[data-account-action="profile"]');
    await page.waitForSelector("#account-name");
    await fill(page, "#account-name", "Unsaved Profile Draft");
    const readsBeforeDraft = await page.evaluate(() => window.fixtureAccountReads);
    await page.evaluate(() => window.runFixtureAccountRefresh());
    check(await page.$eval("#account-name", (element) => element.value === "Unsaved Profile Draft")
      && await page.evaluate(() => window.fixtureAccountReads) === readsBeforeDraft,
    "Automatic refresh pauses while a profile draft is being edited");
    await context.close();

    ({ context, page } = await open("browser-password"));
    await page.waitForSelector("#google-password");
    await page.waitForSelector("[data-google-test-captcha]");
    check(await page.$eval("#google-form [type='submit']", (element) => element.disabled),
      "Google linking prepares CAPTCHA before the first password submission");
    check(await page.evaluate(() =>
    {
      const field = document.querySelector("#google-form .auth-field").getBoundingClientRect();
      const captcha = document.getElementById("google-captcha-area").getBoundingClientRect();
      const submit = document.querySelector("#google-form [type='submit']").getBoundingClientRect();
      return captcha.top - field.bottom >= 20 && submit.top - captcha.bottom >= 20;
    }), "Google linking separates the password, CAPTCHA and submit action with consistent spacing");
    await page.click("[data-google-test-captcha]");
    await page.waitForFunction(() => !document.querySelector("#google-form [type='submit']").disabled);
    await fill(page, "#google-password", "wrong-password");
    let releasePasswordCheck;
    passwordGate = new Promise((resolve) => releasePasswordCheck = resolve);
    await page.click("#google-form [type='submit']");
    check(await page.$eval("#google-progress", (element) => !element.hidden
      && element.textContent.includes("Memeriksa kata sandi")),
    "A pending password check gives immediate feedback before the server responds");
    releasePasswordCheck();
    passwordGate = null;
    await page.waitForFunction(() => document.getElementById("google-feedback").textContent.includes("belum sesuai"));
    check(!await page.$eval("#google-password", (element) => element.readOnly || element.disabled), "Wrong ownership proof leaves the password editable");
    await page.waitForSelector("[data-google-test-captcha]");
    await page.click('[data-google-live="password"]');
    check(await page.$eval("#google-password", (element) => element.type === "text")
      && await page.$eval("[data-google-slash]", (element) => element.hasAttribute("hidden")),
      "The password visibility icon follows the actual field state");
    await capture(page, "google-password-error");
    await fill(page, "#google-password", fixture.password);
    await page.click("[data-google-test-captcha]");
    await page.waitForFunction(() => !document.querySelector("#google-form [type='submit']").disabled);
    await Promise.all([page.waitForNavigation(), page.click("#google-form [type='submit']")]);
    check(new URL(page.url()).searchParams.get("route") === "/pages/customer/account.html", "Correct local proof links Google and opens the customer account");
    await context.close();

    ({ context, page } = await open("browser-proof"));
    await page.waitForSelector('[data-google-live="request-code"]');
    await page.click('[data-google-live="request-code"]');
    await page.waitForSelector("#google-code");
    const entries = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    const mail = entries.findLast((entry) => entry.recipient === "google-browser-proof@auth.example.test");
    const code = mail.body.match(/\b([0-9]{6})\b/)[1];
    const wrong = (code[0] === "0" ? "1" : "0") + code.slice(1);
    let attempts = 0;
    page.on("request", (request) =>
    {
      if (new URL(request.url()).searchParams.get("route") === "/auth/google/link")
      {
        attempts++;
      }
    });
    await fill(page, "#google-code", wrong);
    await page.waitForFunction(() => document.getElementById("google-feedback").textContent.includes("belum sesuai"));
    check(attempts === 1 && !await page.$eval("#google-code", (element) => element.readOnly),
      "Six digits trigger exactly one check and an incorrect code remains editable");
    check(await page.$$eval("#google-feedback", (elements) => elements.length === 1), "Wrong OTP has one feedback region");
    await capture(page, "google-code-error");
    await page.setOfflineMode(true);
    await fill(page, "#google-code", code);
    await page.waitForFunction(() => !document.querySelector('[data-google-live="retry-code"]').hidden);
    await page.setOfflineMode(false);
    await Promise.all([page.waitForNavigation(), page.click('[data-google-live="retry-code"]')]);
    check(attempts === 2 && new URL(page.url()).searchParams.get("route") === "/pages/customer/account.html",
      "An offline interruption preserves the six digits and retry completes verification once");
    await context.close();

    ({ context, page } = await open("cancelled"));
    await page.waitForSelector("#auth-email");
    check(await page.evaluate(() => document.body.textContent.includes("Google dibatalkan")), "Google cancellation returns to a usable login form with a concise message");
    await context.close();
    check(errors.length === 0, "Reviewed Google flows have no JavaScript exceptions: " + errors.join(" | "));
    check(!log.includes("PHP Warning") && !log.includes("PHP Fatal"), "Rendered Google flows have no PHP warnings or fatal errors");
    const files = ["public/assets/js/storefront/google-auth.js", "public/assets/js/storefront/customer-auth.js",
      "public/assets/js/storefront/account.js", "public/assets/css/storefront/customer-auth.css", "public/assets/css/storefront/account.css"];
    const sourceHashes = Object.fromEntries(files.map((file) => [file,
      crypto.createHash("sha256").update(fs.readFileSync(path.join(ROOT, file))).digest("hex")]));
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify({ passed: true, count: checks.length, checks, screenshots, sourceHashes,
      realGoogleAccountsUsed: false, realEmailsSent: 0, routingMode: "query", browserErrors: errors }, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, screenshots: screenshots.length }));
  }
  catch (error)
  {
    fs.writeFileSync(path.join(fixture.directory, "google-browser.log"), log);
    throw error;
  }
  finally
  {
    await browser?.close();
    server.kill();
  }
}
verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
