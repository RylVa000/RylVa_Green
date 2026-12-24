"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp, php, environment } = require("./catalog-test-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptHtml, adaptJavaScript } = require("../maintenance/prepare-query-routing.cjs");

async function verify()
{
  const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const env = { ...environment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const seeded = JSON.parse(runPhp("tests/integration/staff-support-status-recovery.php", ["--seed"], env));

  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logical) =>
  {
    const source = new URL(logical, origin);
    const target = new URL("/index.php", origin);
    target.searchParams.set("route", source.pathname);
    source.searchParams.forEach((value, key) => target.searchParams.set(key, value));
    return target.href;
  };

  for (const entry of fs.readdirSync("public/assets/js", { recursive: true, withFileTypes: true }))
  {
    if (entry.isFile() && entry.name.endsWith(".js") && entry.name !== "query-routing.js")
    {
      const source = path.join(entry.parentPath || entry.path, entry.name);
      const target = path.join(fixture.directory, "query", path.relative("public", source));
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(source, "utf8")));
    }
  }
  for (const logical of [
    "/pages/auth/staff-login.html",
    "/pages/staff/admin-dashboard.html",
    "/pages/staff/staff-help.html",
    "/pages/staff/staff-status.html",
    "/pages/staff/staff-profile.html",
    "/pages/staff/staff-notifications.html",
    "/pages/staff/orders-queue.html",
    "/pages/superadmin/audit-log.html",
    "/pages/superadmin/staff-accounts.html",
    "/pages/superadmin/sensitive-approvals.html"
  ])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }

  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"], {
    env: {
      ...process.env,
      ...env,
      RYLVA_AUTH_FIXTURE_ORIGIN: origin,
      RYLVA_AUTH_QUERY_MODE: "true",
      RYLVA_CHECKOUT_PAYMENT_FIXTURE: "true"
    },
    windowsHide: true,
    stdio: "ignore"
  });

  let browser;
  const errors = [];
  const output = path.join("storage/reports/uat-area-staf-p4/screenshots", engine);
  fs.mkdirSync(output, { recursive: true });

  async function loginStaff(page, email)
  {
    await page.goto(route("/pages/auth/staff-login.html"));
    await page.waitForFunction(() => Boolean(window.RylvaBackend));
    const api = (endpoint, body = null) => page.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await api("/staff/auth/login", { email, password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const code = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await api("/staff/auth/mfa", { method: "totp", code, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
    return api;
  }

  async function assertNoOverflow(page, label)
  {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    assert.equal(overflow, false, `Horizontal overflow detected on ${label}`);
  }

  try
  {
    for (let count = 0; count < 60; count++)
    {
      try
      {
        const probe = await fetch(origin + "/index.php?route=%2Fstaff%2Fauth%2Fconfig");
        if (probe.ok)
        {
          break;
        }
      }
      catch
      {
        // Tunggu server PHP siap
      }
      await new Promise((resolve) => setTimeout(resolve, 150));
    }

    // 1. Akses anonim API system-status ditolak 401
    const anonRes = await fetch(origin + "/index.php?route=%2Fapi%2Fstaff%2Fsystem-status");
    assert.equal(anonRes.status, 401, "Anonymous /api/staff/system-status must return 401");

    browser = await runtime.launch();

    // 2. Uji panduan lupa kata sandi (banding SuperAdmin hilang sandi/MFA) & bantuan di staff-login.html
    const loginCtx = await browser.createBrowserContext();
    const loginPage = await loginCtx.newPage();
    loginPage.on("pageerror", (error) => errors.push("login-pageerror: " + error.message));
    await loginPage.evaluateOnNewDocument(() =>
    {
      window.turnstile =
      {
        render(container, options)
        {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.textContent = "Verifikasi lokal";
          btn.dataset.localCaptcha = options.action;
          btn.addEventListener("click", () => options.callback("local-fixture-" + options.action));
          container.append(btn);
          return "local-widget";
        },
        reset() {},
        remove() {}
      };
    });
    await loginPage.setViewport({ width: 1440, height: 900 });
    await loginPage.goto(route("/pages/auth/staff-login.html"));
    await loginPage.waitForSelector('button[data-view="recovery"]');
    await loginPage.click('button[data-view="recovery"]');
    await loginPage.waitForSelector('[data-form="lost-access-code"]');
    await loginPage.waitForSelector('[data-local-captcha="staff-recovery"]');
    const recoveryText = await loginPage.$eval("#auth-view", (el) => el.textContent);
    assert.equal(recoveryText.includes("Gunakan email contoh"), false, "Live staff recovery must not show sample email copy");
    assert.equal(recoveryText.includes("Akun Staf"), true, "Live staff recovery explains Admin reset path");
    assert.equal(recoveryText.includes("bin/staff-recovery.php"), true, "Live staff recovery explains SuperAdmin CLI path");
    await loginPage.screenshot({ path: path.join(output, "staff-login-lost-access-desktop.png"), fullPage: true });

    // Ajukan banding SuperAdmin kedua (lost password & MFA) end-to-end lewat UI!
    await loginPage.type("#email", seeded.secondSuperAdminEmail);
    await loginPage.click('[data-local-captcha="staff-recovery"]');
    await loginPage.waitForFunction(() => !document.querySelector('[data-form="lost-access-code"] [type="submit"]')?.disabled);
    await loginPage.click('[data-form="lost-access-code"] [type="submit"]');
    await loginPage.waitForSelector('[data-form="lost-access-request"]');

    // Ambil kode 6 digit dari mail.jsonl fixture lokal
    const mailLog = path.join(fixture.directory, "mail.jsonl");
    assert.equal(fs.existsSync(mailLog), true, "Lost-access email must be dispatched to fixture mail.jsonl");
    const mailLines = fs.readFileSync(mailLog, "utf8").trim().split(/\r?\n/);
    const lastMail = JSON.parse(mailLines[mailLines.length - 1]);
    assert.equal(lastMail.recipient, seeded.secondSuperAdminEmail, "Lost-access email must go strictly to target SuperAdmin email");
    const codeMatch = String(lastMail.body || "").match(/Kode konfirmasi Anda:\s*([0-9]{6})/);
    assert.ok(codeMatch, "Dispatched lost-access mail must include 6-digit confirmation code");

    await loginPage.type("#code", codeMatch[1]);
    await loginPage.type("#recovery-reason", "Uji banding SuperAdmin kedua lupa sandi dan kehilangan autentikator.");
    await loginPage.click('[data-form="lost-access-request"] [type="submit"]');
    await loginPage.waitForFunction(() => document.getElementById("auth-view")?.textContent.includes("Permintaan pemulihan tercatat"));

    // Cek tampilan bantuan akses staf (dan verifikasi tombol tertata rapi)
    await loginPage.goto(route("/pages/auth/staff-login.html?view=help"));
    await loginPage.waitForFunction(() => document.getElementById("auth-view")?.textContent.includes("kode cadangan 20 karakter"));
    const authHelpText = await loginPage.$eval("#auth-view", (el) => el.textContent);
    assert.equal(authHelpText.includes("pratinjau"), false, "Live staff auth help must not contain preview copy");
    await loginPage.screenshot({ path: path.join(output, "staff-login-help-desktop.png"), fullPage: true });
    await loginCtx.close();

    // 3. Uji peran ADMIN pada staff-status.html & staff-help.html
    const adminCtx = await browser.createBrowserContext();
    const adminPage = await adminCtx.newPage();
    adminPage.on("pageerror", (error) => errors.push("admin-pageerror: " + error.message));
    await adminPage.setViewport({ width: 1440, height: 900 });
    await loginStaff(adminPage, seeded.adminEmail);

    await adminPage.goto(route("/pages/staff/staff-status.html"));
    await adminPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("Status layanan & integrasi"));
    const adminStatusText = await adminPage.$eval("#support-root", (el) => el.textContent);
    assert.equal(adminStatusText.includes("Pratinjau lokal"), false, "Admin staff-status has no prototype banner");
    assert.equal(adminStatusText.includes("30 menit idle"), true, "Admin sees 30m idle session policy");
    assert.equal(adminStatusText.includes("Rantai hash Audit Log"), false, "Admin does not see SuperAdmin audit integrity");
    assert.equal(adminStatusText.includes("SMTP_RATE_LIMITED"), false, "Admin does not see SuperAdmin outbox error code");
    const previewHiddenAdmin = await adminPage.$eval(".product-preview-controls", (el) => el.hidden);
    assert.equal(previewHiddenAdmin, true, "Preview controls hidden on live staff-status");
    await assertNoOverflow(adminPage, "admin-status-desktop");

    // Uji mode kondisi gangguan ?state=unavailable&return=orders
    await adminPage.goto(route("/pages/staff/staff-status.html?state=unavailable&return=orders"));
    await adminPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("Kondisi 503"));
    const unavailableText = await adminPage.$eval("#support-root", (el) => el.textContent);
    assert.equal(unavailableText.includes("Kondisi pratinjau"), false, "Unavailable condition has no preview disclaimer");
    assert.equal(unavailableText.includes("Status layanan & integrasi"), true, "Unavailable view still shows live service health below");
    const ordersHref = await adminPage.$eval('a.queue-button--primary', (el) => el.getAttribute("href"));
    assert.equal(ordersHref.includes("orders-queue.html"), true, "Return link resolves to orders-queue.html");

    // Uji staff-help.html untuk ADMIN + non-blocking search typing
    await adminPage.goto(route("/pages/staff/staff-help.html"));
    await adminPage.waitForSelector("#help-live-search");
    const adminHelpText = await adminPage.$eval("#support-root", (el) => el.textContent);
    assert.equal(adminHelpText.includes("Pratinjau lokal"), false, "Admin staff-help has no prototype banner");
    assert.equal(adminHelpText.includes("Rekonsiliasi pembayaran"), false, "Admin does not see SuperAdmin-only finance guide");

    await adminPage.focus("#help-live-search");
    await adminPage.type("#help-live-search", "pemulihan darurat SuperAdmin", { delay: 20 });
    const searchStillFocused = await adminPage.evaluate(() => document.activeElement?.id === "help-live-search");
    assert.equal(searchStillFocused, true, "Search input stays focused while typing continuously (non-blocking)");
    await adminPage.waitForFunction(() =>
    {
      const rows = document.querySelectorAll("#help-list-results .support-row");
      return rows.length >= 1 && rows.length <= 2
        && Boolean(document.querySelector('#help-list-results button[data-help-action="open-article"][data-id="mfa"]'));
    });

    await adminPage.click('#help-list-results button[data-help-action="open-article"][data-id="mfa"]');
    await adminPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("bin/staff-recovery.php"));
    const mfaGuideText = await adminPage.$eval("#support-root", (el) => el.textContent);
    assert.equal(mfaGuideText.includes("kode cadangan 20 karakter"), true, "MFA guide documents backup codes");
    assert.equal(mfaGuideText.includes("bin/staff-recovery.php"), true, "MFA guide documents SuperAdmin CLI emergency recovery");
    await adminPage.click('button[data-help-action="copy-report"]');
    await adminPage.waitForFunction(() => !document.getElementById("support-feedback")?.hidden);
    await adminPage.screenshot({ path: path.join(output, "help-mfa-guide-desktop.png"), fullPage: true });
    await assertNoOverflow(adminPage, "admin-help-article-desktop");
    await adminCtx.close();

    // 4. Uji peran SUPERADMIN pada staff-status.html & staff-help.html (Desktop + Mobile)
    const superCtx = await browser.createBrowserContext();
    const superPage = await superCtx.newPage();
    superPage.on("pageerror", (error) => errors.push("superadmin-pageerror: " + error.message));
    await superPage.setViewport({ width: 1440, height: 900 });
    await loginStaff(superPage, seeded.superAdminEmail);

    await superPage.goto(route("/pages/staff/staff-status.html"));
    await superPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("Rantai hash Audit Log"));
    const superStatusText = await superPage.$eval("#support-root", (el) => el.textContent);
    assert.equal(superStatusText.includes("15 menit idle"), true, "SuperAdmin sees 15m idle policy");
    assert.equal(superStatusText.includes("Utuh"), true, "SuperAdmin sees healthy audit hash chain badge");
    assert.equal(superStatusText.includes("Persetujuan sensitif menunggu"), true, "SuperAdmin sees sensitive approvals count");
    assert.equal(superStatusText.includes("SMTP_RATE_LIMITED"), true, "SuperAdmin sees safe outbox error code");
    await superPage.screenshot({ path: path.join(output, "status-superadmin-desktop.png"), fullPage: true });
    await assertNoOverflow(superPage, "superadmin-status-desktop");

    // Uji tombol Muat ulang
    await superPage.click('button[data-status-action="reload"]');
    await superPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("diperbarui"));

    // Uji mobile 390x844 pada staff-status.html
    await superPage.setViewport({ width: 390, height: 844 });
    await new Promise((resolve) => setTimeout(resolve, 150));
    await superPage.screenshot({ path: path.join(output, "status-superadmin-mobile.png"), fullPage: true });
    await assertNoOverflow(superPage, "superadmin-status-mobile");

    // Uji staff-help.html untuk SUPERADMIN (melihat panduan keuangan + filter topik)
    await superPage.setViewport({ width: 1440, height: 900 });
    await superPage.goto(route("/pages/staff/staff-help.html"));
    await superPage.waitForSelector("#help-live-category");
    await superPage.select("#help-live-category", "finance");
    await superPage.waitForFunction(() => document.getElementById("help-list-results")?.textContent.includes("PDF berdesain"));
    await superPage.screenshot({ path: path.join(output, "help-superadmin-desktop.png"), fullPage: true });
    await assertNoOverflow(superPage, "superadmin-help-desktop");

    // Uji mobile 390x844 pada staff-help.html
    await superPage.setViewport({ width: 390, height: 844 });
    await new Promise((resolve) => setTimeout(resolve, 150));
    await assertNoOverflow(superPage, "superadmin-help-mobile");

    // 5. Verifikasi SuperAdmin pertama melihat banding hilang sandi/MFA di Akun Staf & Persetujuan Sensitif
    await superPage.setViewport({ width: 1440, height: 900 });
    await superPage.goto(route("/pages/superadmin/staff-accounts.html"));
    await superPage.waitForFunction(() => document.getElementById("staff-accounts-root")?.textContent.includes("Banding hilang sandi / MFA"));
    const accountsText = await superPage.$eval("#staff-accounts-root", (el) => el.textContent);
    assert.equal(accountsText.includes("Setujui pemulihan"), true, "Second SuperAdmin sees approve button on staff-accounts");
    await superPage.screenshot({ path: path.join(output, "staff-accounts-appeal-desktop.png"), fullPage: true });

    await superPage.goto(route("/pages/superadmin/sensitive-approvals.html"));
    await superPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("Banding hilang sandi/MFA"));
    await superCtx.close();

    assert.equal(errors.length, 0, "Browser errors found: " + errors.join("; "));
    console.log(JSON.stringify({ passed: true, engine, errors }));
  }
  finally
  {
    if (browser)
    {
      await browser.close();
    }
    server.kill();
  }
}

verify().catch((error) =>
{
  console.error(error);
  process.exit(1);
});
