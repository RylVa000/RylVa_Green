"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp, freePort, currentTotp } = require("./verify-auth-http.cjs");
const browserRuntime = require("./browser-runtime.cjs");

const ROOT = path.resolve(__dirname, "../..");
const QUERY_MODE = process.argv.includes("--query");
const OUTPUT = path.join(ROOT, "storage/reports/foundation/staff-management-browser", QUERY_MODE ? "query" : "direct");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");

function installCaptchaFixture()
{
  window.turnstile =
  {
    render(container, options)
    {
      queueMicrotask(() => options.callback("local-fixture-" + options.action));
      return "local-staff-fixture";
    },
    reset()
    {
    },
    remove()
    {
    }
  };
}

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", ["mysql"]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", ["mysql"]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const route = (logicalPath) =>
  {
    const logical = new URL(logicalPath, baseUrl);
    if (!QUERY_MODE)
    {
      return logical.href;
    }
    const url = new URL("/index.php", baseUrl);
    url.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => url.searchParams.set(key, value));
    return url.href;
  };
  if (QUERY_MODE)
  {
    const { adaptHtml, adaptJavaScript } = require("../maintenance/prepare-query-routing.cjs");
    function prepare(directory)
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
    }
    prepare("assets/js");
    for (const logicalPath of ["pages/superadmin/staff-accounts.html", "pages/auth/staff-login.html",
      "pages/customer/account.html", "pages/staff/customers.html", "pages/superadmin/audit-log.html"])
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
    stdio: "ignore"
  });
  let browser;
  const checks = [];
  function check(condition, message)
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  }
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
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
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    browser = await browserRuntime.launch({ headless: true, pipe: true });
    const page = await browser.newPage();
    await page.evaluateOnNewDocument(installCaptchaFixture);
    const errors = [];
    page.on("pageerror", (error) => errors.push(error.message));
    await page.setViewport({ width: 1440, height: 1000 });
    await page.goto(route("/pages/superadmin/staff-accounts.html?role=superadmin"));
    await page.waitForSelector('#auth-view [data-form="login"]');
    check(await page.$("[data-staff-action='detail']") === null, "Anonymous visitors never see fixture staff data");

    async function signIn(email)
    {
      return page.evaluate(async (loginPath, mfaPath, configPath, email, password, code) =>
      {
        const config = await (await fetch(configPath)).json();
        const request = async (url, values, csrf) => (await fetch(url,
        {
          method: "POST",
          headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
          body: JSON.stringify(values)
        })).json();
        const login = await request(loginPath, { email, password }, config.csrfToken);
        const mfa = await request(mfaPath, { code }, login.csrfToken || config.csrfToken);
        return mfa.outcome;
      }, route("/staff/auth/login"), route("/staff/auth/mfa"), route("/staff/auth/config"), email, fixture.password, control("totp"));
    }
    check(await signIn("superadmin@auth.example.test") === "authenticated", "A real MFA verified SuperAdmin session is established");
    await page.goto(route("/pages/superadmin/staff-accounts.html"));
    await page.waitForSelector("[data-staff-action='detail']");
    check(await page.$eval(".staff-preview-controls", (element) => element.hidden), "Backend mode hides the preview controls");
    check(!await page.evaluate(() => Boolean(window.staffAccountsDemo)), "Backend mode exposes no demo mutation state");
    const body = await page.$eval("#staff-accounts-root", (element) => element.textContent);
    check(body.includes("admin@auth.example.test") && !body.includes("Data contoh"), "The list renders database staff accounts");
    check(!new URL(page.url()).searchParams.has("role"), "Backend navigation removes the URL role override");
    check(!QUERY_MODE || new URL(page.url()).searchParams.get("route") === "/pages/superadmin/staff-accounts.html", "Navigation preserves the hosting query route");
    fs.mkdirSync(OUTPUT, { recursive: true });
    await page.screenshot({ path: path.join(OUTPUT, "desktop.png"), fullPage: true });

    await page.click("[data-staff-action='open-invite']");
    await page.type("#staff-invite-name", "Admin Browser");
    await page.type("#staff-invite-email", "browser-staff@auth.example.test");
    await page.click("#staff-invite-form [type='submit']");
    check(await page.$eval("#staff-dialog-errors", (element) => element.textContent.includes("kata sandi")), "Invitation requires SuperAdmin password confirmation");
    await page.type("#staff-current-password", "wrong-fixture-password");
    await page.click("#staff-invite-form [type='submit']");
    await page.waitForFunction(() => !document.getElementById("staff-dialog").hasAttribute("aria-busy"));
    check(await page.$eval("#staff-invite-email", (element) => element.value === "browser-staff@auth.example.test"), "A rejected password preserves invitation fields");
    await page.type("#staff-current-password", fixture.password);
    await page.click("#staff-invite-form [type='submit']");
    await page.waitForFunction(() => !document.getElementById("staff-dialog").open);
    await page.waitForFunction(() => document.getElementById("staff-accounts-root").textContent.includes("browser-staff@auth.example.test"));
    check(await page.$eval("#staff-feedback", (element) => element.textContent.includes("diantrekan")), "Invitation success reports queuing rather than email receipt");
    const id = await page.evaluate(() => [...document.querySelectorAll(".staff-table tbody tr, tbody tr")]
      .find((row) => row.textContent.includes("browser-staff@auth.example.test"))
      ?.querySelector("[data-staff-action='detail']")?.dataset.userId);
    check(Boolean(id), "The new invitation has a database account id");
    await page.click(`[data-staff-action='detail'][data-user-id='${id}']`);
    await page.click("[data-staff-action='revoke']");
    await page.type("#staff-action-reason", "Pembatalan undangan pengujian browser");
    await page.click("#staff-action-confirm");
    await page.type("#staff-current-password", fixture.password);
    await page.click("#staff-action-form [type='submit']");
    await page.waitForFunction(() => !document.getElementById("staff-dialog").open);
    await page.waitForFunction(() => !document.querySelector("[data-staff-action='revoke']"));
    await page.waitForSelector("[data-staff-action='reissue']");
    check(true, "Invitation revocation refreshes the persisted account state");

    await page.click("[data-staff-action='reissue']");
    await page.type("#staff-current-password", fixture.password);
    let failOnce = true;
    await page.setRequestInterception(true);
    page.on("request", (request) =>
    {
      const url = new URL(request.url());
      const logicalPath = url.searchParams.get("route") || url.pathname;
      if (failOnce && logicalPath.endsWith("/resend-invitation") && request.method() === "POST")
      {
        failOnce = false;
        request.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "STAFF_MANAGEMENT_UNAVAILABLE", message: "Gangguan layanan uji. Periksa daftar sebelum mencoba kembali." } }) });
      }
      else
      {
        request.continue();
      }
    });
    await page.click("#staff-action-form [type='submit']");
    await page.waitForSelector("[data-staff-action='check-server-state']");
    check(await page.$eval("#staff-action-form [type='submit']", (element) => element.disabled), "An uncertain mutation requires a read before another submission");
    await page.click("[data-staff-action='check-server-state']");
    await page.waitForSelector("[data-staff-action='reissue']");
    await page.click("[data-staff-action='reissue']");
    await page.type("#staff-current-password", fixture.password);
    await page.click("#staff-action-form [type='submit']");
    await page.waitForFunction(() => !document.getElementById("staff-dialog").open);
    await page.waitForSelector("[data-staff-action='revoke']");
    check(true, "An explicit resend succeeds after the state has been checked");
    await page.setViewport({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(OUTPUT, "mobile.png"), fullPage: true });
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "The staff detail fits a mobile viewport");
    await page.click("[data-staff-action='reissue']");
    await page.screenshot({ path: path.join(OUTPUT, "mobile-dialog.png"), fullPage: true });
    check(await page.$eval("#staff-dialog", (element) => element.getBoundingClientRect().width <= innerWidth), "The confirmation dialog fits mobile");
    await page.keyboard.press("Escape");
    check(!await page.$eval("#staff-dialog", (element) => element.open), "Keyboard Escape closes an idle dialog");
    await page.reload();
    await page.waitForSelector("[data-staff-action='revoke']");
    check(true, "Account changes persist after a full page reload");
    await page.click("[data-staff-action='back-list']");
    const adminId = await page.evaluate(() => [...document.querySelectorAll("tbody tr")]
      .find((row) => [...row.querySelectorAll("span, a, p")].some((element) => element.textContent === "admin@auth.example.test"))
      .querySelector("[data-staff-action='detail']").dataset.userId);
    await page.click(`[data-staff-action='detail'][data-user-id='${adminId}']`);
    async function confirmAction(action)
    {
      await page.waitForSelector(`[data-staff-action='${action}']`);
      await page.click(`[data-staff-action='${action}']`);
      await page.type("#staff-action-reason", "Tindakan akun pada pengujian browser lokal");
      await page.click("#staff-action-confirm");
      await page.type("#staff-current-password", fixture.password);
      await page.click("#staff-action-form [type='submit']");
      await page.waitForFunction(() => !document.getElementById("staff-dialog").open);
    }
    await confirmAction("deactivate");
    await page.waitForSelector("[data-staff-action='reactivate']");
    check(true, "The UI deactivates an Admin and offers reactivation from the refreshed state");
    await confirmAction("reactivate");
    await page.waitForSelector("[data-staff-action='reset-mfa']");
    check(true, "The UI restores an Admin account through the server");
    await confirmAction("reset-mfa");
    await page.waitForSelector("[data-staff-action='revoke']");
    check(!await page.$("[data-staff-action='deactivate']"), "MFA reset changes the UI to pending activation and removes active-account actions");
    const securityText = await page.$eval("#staff-accounts-root", (element) => element.textContent);
    check(!securityText.includes("Chrome · Windows") && !securityText.includes("data contoh"), "Backend detail shows no fabricated devices or fixture copy");

    async function api(target, logicalPath, values = null)
    {
      return target.evaluate(async (url, configUrl, values) =>
      {
        const config = await (await fetch(configUrl)).json();
        const response = await fetch(url,
        {
          method: values === null ? "GET" : "POST",
          headers: values === null ? {} : { "Content-Type": "application/json", "X-CSRF-Token": config.csrfToken },
          body: values === null ? undefined : JSON.stringify(values)
        });
        return { status: response.status, data: await response.json() };
      }, route(logicalPath), route(logicalPath.startsWith("/auth/") || logicalPath.startsWith("/me") ? "/auth/config" : "/staff/auth/config"), values);
    }

    control("recovery-owner");
    const ownerContext = await browser.createBrowserContext();
    const owner = await ownerContext.newPage();
    await owner.evaluateOnNewDocument(installCaptchaFixture);
    owner.on("pageerror", (error) => errors.push(error.message));
    await owner.goto(route("/pages/auth/staff-login.html"));
    check((await api(owner, "/staff/auth/login", { email: "recovery-owner@auth.example.test", password: fixture.password })).data.outcome === "mfaRequired",
      "The recovering owner proves the password without receiving a staff session");
    check((await api(owner, "/api/staff/accounts")).status === 401, "A pending MFA owner cannot list staff accounts");
    await owner.goto(route("/pages/auth/staff-login.html?view=mfa"));
    await owner.waitForSelector("[data-view='recovery-code']");
    await owner.click("[data-view='recovery-code']");
    await owner.click("[data-form='recovery-code'] [type='submit']");
    await owner.waitForSelector("[data-form='recovery-request']");
    await owner.setViewport({ width: 390, height: 844 });
    await owner.screenshot({ path: path.join(OUTPUT, "recovery-mobile.png"), fullPage: true });
    control("deliver");
    const latestMail = (recipient, pattern) => fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8")
      .trim().split("\n").map(JSON.parse).findLast((entry) => entry.recipient === recipient && pattern.test(entry.body));
    const proofMail = latestMail("recovery-owner@auth.example.test", /Kode konfirmasi/);
    const proofCode = proofMail.body.match(/\b[0-9]{6}\b/)[0];
    await owner.type("#code", proofCode);
    await owner.type("#recovery-reason", "Autentikator hilang pada pengujian lokal dua pemegang akun");
    await owner.click("[data-form='recovery-request'] [type='submit']");
    await owner.waitForFunction(() => document.querySelector("h1")?.textContent === "Permintaan pemulihan tercatat");
    check(true, "The owner submits a recovery request through the real password and email proof UI");
    const requests = (await api(page, "/api/staff/accounts")).data.recoveries;
    check(requests.length === 1, "The other SuperAdmin receives one pending recovery request");
    await page.goto(route("/pages/superadmin/staff-accounts.html"));
    await page.waitForSelector("[data-staff-action='approve-recovery']");
    await confirmAction("approve-recovery");
    await page.waitForFunction(() => !document.querySelector("[data-staff-action='approve-recovery']"));
    await page.waitForSelector("[data-staff-action='detail']");
    check((await api(page, "/api/staff/accounts")).data.recoveries.length === 0,
      "Approval by the other MFA verified SuperAdmin executes once and removes the pending request");
    control("deliver");
    const activationMail = latestMail("recovery-owner@auth.example.test", /#activation=/);
    const activationToken = activationMail.body.match(/#activation=([a-f0-9]{64})/)[1];
    const enrollment = await api(owner, "/staff/auth/enrollment-begin", { token: activationToken,
      password: fixture.password, confirmPassword: fixture.password });
    check(enrollment.data.outcome === "enrollmentRequired", "The recovered owner receives a single use activation link");
    const activated = await api(owner, "/staff/auth/enrollment-complete", { code: currentTotp(enrollment.data.secret) });
    check(activated.data.outcome === "activated" && activated.data.backupCodes.length === 10,
      "The recovered SuperAdmin enrolls fresh MFA and receives ten new backup codes");
    check((await api(owner, "/staff/auth/session")).status === 401, "Recovery activation never grants a staff session automatically");
    check((await api(owner, "/staff/auth/enrollment-begin", { token: activationToken,
      password: fixture.password, confirmPassword: fixture.password })).status === 422, "The recovery activation link cannot be replayed");

    const customerContext = await browser.createBrowserContext();
    const customer = await customerContext.newPage();
    await customer.evaluateOnNewDocument(installCaptchaFixture);
    customer.on("pageerror", (error) => errors.push(error.message));
    await customer.goto(route("/pages/customer/account.html"));
    await customer.waitForSelector("#account-root [data-account-action='accessHelp']");
    check((await api(customer, "/auth/login", { email: "customer@auth.example.test", password: fixture.password })).data.outcome === "authenticated",
      "The customer uses a separate real customer session");
    await customer.goto(route("/pages/customer/account.html?section=privacy"));
    await customer.waitForSelector("[data-account-action='deletion']", { timeout: 15000 });
    await customer.click("[data-account-action='deletion']");
    await customer.waitForSelector("#account-currentPassword");
    await customer.type("#account-currentPassword", fixture.password);
    await customer.click("#account-submit");
    await customer.waitForFunction(() => document.body.textContent.includes("Permintaan sudah tercatat"));
    check(true, "The customer submits deletion through the account UI and sees persisted pending status");
    await page.goto(route("/pages/staff/customers.html"));
    await page.waitForSelector("#customer-view .product-panel button");
    await page.click("#customer-view .product-panel button");
    await page.type("#privacy-reason", "Permintaan pelanggan telah ditinjau pada fixture browser lokal");
    await page.type("#privacy-currentPassword", fixture.password);
    await page.click("#privacy-confirmed");
    await page.setViewport({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(OUTPUT, "privacy-mobile.png"), fullPage: true });
    await page.click("#customer-dialog-submit");
    await page.waitForFunction(() => !document.getElementById("customer-dialog").open);
    await page.waitForFunction(() => document.getElementById("customer-view").textContent.includes("Belum ada permintaan"));
    check(true, "The SuperAdmin reviews and anonymizes a requested customer through the server UI");
    check((await api(customer, "/me")).status === 401, "Anonymization immediately invalidates the existing customer session");
    await page.goto(route("/pages/superadmin/audit-log.html?role=admin"));
    await page.waitForSelector(".audit-table tbody tr");
    check(await page.$eval("#audit-title", (element) => element.textContent === "Audit Log"),
      "The audit page derives its scope and title from the authenticated server session");
    check(await page.$eval(".product-preview-controls", (element) => element.hidden),
      "The live audit page hides fixture role and integrity simulations");
    await page.setViewport({ width: 1440, height: 1000 });
    await page.screenshot({ path: path.join(OUTPUT, "audit-desktop.png"), fullPage: true });
    const ownEntry = (await api(page, "/api/staff/audit")).data.entries[0];
    await page.click(".audit-table tbody tr button");
    await page.waitForSelector(".audit-server-snapshot");
    check(await page.$eval("#audit-view", (element) => element.textContent.includes("Sebelum") && element.textContent.includes("Sesudah")),
      "The audit detail displays recorded snapshots rather than fixture changes");
    await page.setViewport({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(OUTPUT, "audit-mobile-detail.png"), fullPage: true });
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
      "The live audit detail fits a mobile viewport");
    await page.click("#audit-view > button");
    await page.waitForSelector("#audit-server-search");
    await page.type("#audit-server-search", "no-such-event-fixture");
    await page.click(".audit-server-filters [type='submit']");
    await page.waitForFunction(() => document.getElementById("audit-view").textContent.includes("Belum ada catatan yang sesuai"));
    check(true, "Audit filters are applied by the server and offer a genuine empty result");
    check((await api(page, "/api/staff/audit/entry?id=" + ownEntry.id)).status === 200,
      "A SuperAdmin can read a recorded audit entry through the real detail endpoint");
    fs.writeFileSync(path.join(OUTPUT, "browser-errors.json"), JSON.stringify(errors, null, 2));
    check(errors.length === 0, "The browser reports no JavaScript errors");
    const report = { passed: true, count: checks.length, checks, queryMode: QUERY_MODE, realEmailSent: false, productionDatabaseTouched: false };
    fs.writeFileSync(path.join(OUTPUT, "tests.json"), JSON.stringify(report, null, 2) + "\n");
    console.log(JSON.stringify({ passed: true, count: checks.length, queryMode: QUERY_MODE }));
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
