"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { runPhp, freePort } = require("./verify-auth-http.cjs");
const browserRuntime = require("./browser-runtime.cjs");
const { adaptJavaScript, adaptHtml } = require("../maintenance/prepare-query-routing.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const QUERY_MODE = process.argv.includes("--query");

function installCaptchaFixture()
{
  const widgets = new Map();
  window.turnstile =
  {
    render(container, options)
    {
      const id = "fixture-" + widgets.size;
      const button = document.createElement("button");
      button.type = "button";
      button.dataset.localCaptcha = options.action;
      button.textContent = "Selesaikan pemeriksaan lokal";
      button.addEventListener("click", () => options.callback("local-fixture-" + options.action));
      container.append(button);
      widgets.set(id, { button, options });
      return id;
    },
    reset()
    {
    },
    remove(id)
    {
      widgets.delete(id);
    },
    expireFixture()
    {
      for (const widget of widgets.values())
      {
        widget.options["expired-callback"]();
      }
    }
  };
}

async function verify()
{
  const output = path.join(ROOT, "storage/reports/foundation/staff-auth-navigation", ENGINE,
    QUERY_MODE ? "query" : "direct");
  fs.mkdirSync(output, { recursive: true });
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [ENGINE]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [ENGINE]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const logicalPath = (value) => new URL(value).searchParams.get("route") || new URL(value).pathname;
  const route = (value) =>
  {
    const logical = new URL(value, baseUrl);
    if (!QUERY_MODE)
    {
      return logical.href;
    }
    const physical = new URL("/index.php", baseUrl);
    physical.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((entry, key) => physical.searchParams.append(key, entry));
    return physical.href;
  };
  if (QUERY_MODE)
  {
    const prepareScripts = (directory) =>
    {
      for (const entry of fs.readdirSync(path.join(ROOT, "public", directory), { withFileTypes: true }))
      {
        const relative = directory + "/" + entry.name;
        if (entry.isDirectory())
        {
          prepareScripts(relative);
        }
        else if (relative.endsWith(".js") && !relative.endsWith("/query-routing.js"))
        {
          const target = path.join(fixture.directory, "query", relative);
          fs.mkdirSync(path.dirname(target), { recursive: true });
          fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(path.join(ROOT, "public", relative), "utf8")));
        }
      }
    };
    prepareScripts("assets/js");
    for (const pagePath of ["/pages/auth/staff-login.html", "/pages/staff/admin-dashboard.html"])
    {
      const target = path.join(fixture.directory, "query", pagePath);
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(ROOT, "public", pagePath), "utf8"), pagePath, baseUrl));
    }
  }
  const server = spawn(PHP, ["-d", "display_errors=0", "-S", new URL(baseUrl).host, "tests/fixtures/auth-router.php"],
  {
    cwd: ROOT,
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: baseUrl, RYLVA_AUTH_QUERY_MODE: String(QUERY_MODE) },
    windowsHide: true,
    stdio: "ignore"
  });
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  let browser;
  try
  {
    for (let attempt = 0; attempt < 40; attempt++)
    {
      try
      {
        if ((await fetch(route("/staff/auth/config"))).ok)
        {
          break;
        }
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    browser = await browserRuntime.launch({ headless: true });
    const page = await browser.newPage();
    await page.setViewport({ width: 1440, height: 1000 });
    await page.evaluateOnNewDocument(installCaptchaFixture);
    const errors = [];
    const requests = { login: 0, mfa: 0 };
    let failSessionOnce = false;
    page.on("pageerror", (error) => errors.push(error.message));
    await page.setRequestInterception(true);
    page.on("request", (request) =>
    {
      const target = logicalPath(request.url());
      if (new URL(request.url()).origin !== baseUrl)
      {
        request.respond({ status: 200, contentType: "text/javascript", body: "" });
        return;
      }
      if (request.method() === "POST" && target === "/staff/auth/login")
      {
        requests.login++;
      }
      if (request.method() === "POST" && target === "/staff/auth/mfa")
      {
        requests.mfa++;
      }
      if (failSessionOnce && target === "/staff/auth/session")
      {
        failSessionOnce = false;
        request.respond({ status: 503, contentType: "application/json",
          body: JSON.stringify({ error: { code: "TEST_SESSION_UNAVAILABLE", message: "Gangguan sesi uji lokal." } }) });
        return;
      }
      request.continue();
    });
    const captcha = async (action) =>
    {
      await page.waitForSelector(`[data-local-captcha="staff-${action}"]`);
      await page.click(`[data-local-captcha="staff-${action}"]`);
    };
    const dashboardReady = () => page.waitForFunction(() => document.documentElement.dataset.staffSession === "ready");
    await page.goto(route("/pages/staff/admin-dashboard.html?role=superadmin"));
    await page.waitForSelector('[data-local-captcha="staff-login"]');
    check(logicalPath(page.url()) === "/pages/auth/staff-login.html", "Anonymous dashboard visitors return to staff login");
    check(requests.login === 0, "Cloudflare is mounted before the first staff login request");
    await page.type("#email", "superadmin@auth.example.test");
    await page.type("#password", fixture.password);
    await page.evaluate(() => document.querySelector('[data-form="login"]').requestSubmit());
    check(requests.login === 0, "Submitting without a CAPTCHA token sends no credentials to the login API");
    await captcha("login");
    await page.click('[data-form="login"] [type="submit"]');
    await page.waitForSelector('[data-local-captcha="staff-mfa"]');
    check(await page.$eval("#code", (input) => input.disabled), "TOTP entry waits for the security check instead of aging while CAPTCHA loads");
    check(requests.mfa === 0, "Mounting the MFA security check consumes no MFA attempts");
    check(await page.evaluate(() => Boolean(document.getElementById("staff-captcha")
      .compareDocumentPosition(document.getElementById("code")) & Node.DOCUMENT_POSITION_FOLLOWING)),
    "The security check appears before the authenticator input");
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "MFA and CAPTCHA fit at " + width + "px");
      await page.screenshot({ path: path.join(output, "mfa-captcha-" + width + ".png"), fullPage: true });
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await captcha("mfa");
    check(await page.$eval("#code", (input) => !input.disabled), "A completed CAPTCHA enables fresh authenticator entry");
    await page.evaluate(() => window.turnstile.expireFixture());
    check(await page.$eval('[data-form="mfa"] [type="submit"]', (button) => button.disabled), "An expired CAPTCHA prevents MFA submission");
    check(await page.$eval("#code", (input) => input.disabled) && requests.mfa === 0, "CAPTCHA expiration consumes no authentication attempt");
    await captcha("mfa");
    const correctCode = control("totp");
    const incorrectCode = (correctCode[0] === "0" ? "1" : "0") + correctCode.slice(1);
    await page.type("#code", incorrectCode);
    await page.click('[data-form="mfa"] [type="submit"]');
    await page.waitForFunction(() => document.getElementById("staff-auth-feedback")?.textContent.includes("tidak valid"));
    check(logicalPath(page.url()) === "/pages/auth/staff-login.html", "An incorrect authenticator code cannot open the dashboard");
    await captcha("mfa");
    await page.$eval("#code", (input) => input.value = "");
    await page.type("#code", control("totp"));
    failSessionOnce = true;
    await page.click('[data-form="mfa"] [type="submit"]');
    await page.waitForSelector("#staff-session-check:not([disabled])");
    check(await page.$('[data-form="mfa"]') === null, "A session-read failure after accepted MFA offers read-only recovery instead of resubmitting the code");
    const mfaBeforeRecovery = requests.mfa;
    await page.click("#staff-session-check");
    await dashboardReady();
    check(requests.mfa === mfaBeforeRecovery, "Session recovery reaches the dashboard without another MFA request");
    check(logicalPath(page.url()) === "/pages/staff/admin-dashboard.html", "Successful MFA automatically opens the dashboard");
    check(await page.evaluate(() => document.documentElement.dataset.staffRole === "SUPERADMIN"), "Dashboard privileges come from the verified server session");
    check(await page.$eval("#profile-name", (element) => element.textContent === "Local Test superadmin"), "Dashboard profile displays the authenticated identity");
    check(await page.$eval('[title="Pengaturan Sistem"]', (element) => !element.hidden), "A real SuperAdmin sees the system settings navigation");
    check(await page.$eval(".dashboard-footer", (element) => element.textContent.includes("Data ilustrasi")), "Operational sample data remains labeled as illustrative");
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "Authenticated dashboard fits at " + width + "px");
      await page.screenshot({ path: path.join(output, "dashboard-" + width + ".png"), fullPage: true });
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await page.reload();
    await dashboardReady();
    check(true, "A verified staff session survives dashboard reload");
    failSessionOnce = true;
    await page.reload();
    await page.waitForSelector("#staff-session-retry:not([hidden])");
    check(await page.$eval(".app-shell", (element) => getComputedStyle(element).display === "none"), "An unavailable session hides dashboard content until it is verified");
    await page.click("#staff-session-retry");
    await dashboardReady();
    check(true, "Dashboard session loading recovers through a read-only retry");
    await page.click("#dashboard-staff-logout");
    await page.waitForSelector('[data-local-captcha="staff-login"]');
    await page.goto(route("/pages/auth/staff-login.html?role=superadmin"));
    await page.waitForSelector('[data-local-captcha="staff-login"]');
    check(await page.evaluate(async () =>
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
    }), "Dashboard logout revokes the actual staff session");
    control("reset-rate-fixture");
    await page.type("#email", "admin@auth.example.test");
    await page.type("#password", fixture.password);
    await captcha("login");
    await page.click('[data-form="login"] [type="submit"]');
    await page.waitForSelector('[data-local-captcha="staff-mfa"]');
    check(await page.$('[data-view="backup-code"]') === null, "A role query parameter cannot expose SuperAdmin backup login to an Admin");
    await captcha("mfa");
    await page.type("#code", control("totp"));
    await page.click('[data-form="mfa"] [type="submit"]');
    await dashboardReady();
    check(true, "Login refreshes the CSRF context after an unauthenticated session probe changes the cookie");
    await page.goto(route("/pages/staff/admin-dashboard.html?role=superadmin"));
    await dashboardReady();
    check(await page.evaluate(() => document.documentElement.dataset.staffRole === "ADMIN"), "A forged dashboard role parameter does not change the server role");
    check(await page.$eval('[title="Pengaturan Sistem"]', (element) => element.hidden), "An Admin cannot reveal SuperAdmin navigation through the URL");
    check(await page.evaluate((password) => ![...Object.values(localStorage), ...Object.values(sessionStorage)]
      .some((value) => value.includes(password)), fixture.password), "Passwords stay outside browser storage");
    check(errors.length === 0, "Staff authentication and dashboard recovery complete without browser exceptions");
    const files = ["public/assets/js/staff/auth/staff-auth.js", "public/pages/staff/admin-dashboard.html",
      "public/assets/js/staff/dashboard/staff-dashboard-session.js", "public/assets/css/staff/dashboard/dashboard.css"];
    const sourceHashes = Object.fromEntries(files.map((file) => [file,
      crypto.createHash("sha256").update(fs.readFileSync(path.join(ROOT, file))).digest("hex")]));
    const report = { passed: true, engine: ENGINE, queryMode: QUERY_MODE, count: checks.length, checks,
      sourceHashes, realProviderTested: false, hostingOperations: 0 };
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, engine: ENGINE, queryMode: QUERY_MODE, count: checks.length }));
  }
  catch (error)
  {
    const active = (await browser?.pages())?.at(-1);
    const state = await active?.evaluate(() => ({
      title: document.getElementById("auth-title")?.textContent,
      form: document.querySelector("#auth-view form")?.dataset.form,
      feedback: document.getElementById("staff-auth-feedback")?.textContent,
      sessionMessage: document.getElementById("staff-session-message")?.textContent,
      submitDisabled: document.querySelector('#auth-view [type="submit"]')?.disabled,
      captchaStatus: document.querySelector('#staff-captcha [role="status"]')?.textContent,
      staffSession: document.documentElement.dataset.staffSession
    })).catch(() => ({}));
    fs.writeFileSync(path.join(output, "failure-state.json"), JSON.stringify({ checks, state }, null, 2));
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
