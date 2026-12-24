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
  const seeded = JSON.parse(runPhp("tests/integration/sensitive-approvals.php", ["--seed"], env));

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
    "/pages/auth/customer-login.html",
    "/pages/superadmin/sensitive-approvals.html",
    "/pages/superadmin/payment-reconciliation.html",
    "/pages/staff/orders-queue.html",
    "/pages/staff/admin-dashboard.html"
  ])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }

  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
    { env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }, windowsHide: true, stdio: "ignore" });
  let browser;
  const errors = [];
  const output = path.join("storage/reports/foundation/sensitive-approvals", engine);
  fs.mkdirSync(output, { recursive: true });

  try
  {
    for (let count = 0; count < 60; count++)
    {
      try
      {
        if ((await fetch(route("/staff/auth/config"))).ok)
        {
          break;
        }
      }
      catch {}
      await new Promise((resolve) => setTimeout(resolve, 100));
    }

    // 1. Anonymous denied on all endpoints
    assert.ok([401, 403].includes((await fetch(route("/api/superadmin/sensitive-approvals"))).status));
    assert.ok([401, 403].includes((await fetch(route("/api/superadmin/sensitive-approvals/detail?id=" + seeded.refundApprovalId))).status));
    assert.ok([401, 403].includes((await fetch(route("/api/superadmin/sensitive-approvals/evidence?id=" + seeded.reconNumericId))).status));

    browser = await runtime.launch({ headless: true, pipe: true });

    // 2. Admin is denied both UI access & API access
    const adminPage = await (await browser.createBrowserContext()).newPage();
    adminPage.on("pageerror", (error) => errors.push("admin:" + error.message));
    await adminPage.goto(route("/pages/auth/staff-login.html"));
    await adminPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const adminApi = (endpoint, body = null) => adminPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await adminApi("/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const adminCode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await adminApi("/staff/auth/mfa", { method: "totp", code: adminCode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
    const adminListStatus = await adminPage.evaluate(async (url) => (await fetch(url, { credentials: "same-origin" })).status,
      route("/api/superadmin/sensitive-approvals"));
    assert.equal(adminListStatus, 403);
    await adminPage.goto(route("/pages/superadmin/sensitive-approvals.html"));
    await adminPage.waitForFunction(() => document.documentElement.dataset.staffSession === "denied");
    assert.match(await adminPage.$eval("#staff-session-status", (el) => el.textContent), /Akses tidak diizinkan/);
    await adminPage.close();

    // 3. SuperAdmin A full UI inspection, search typing, own-proposal blocker, material approval, T-19 proposal
    const superAPage = await (await browser.createBrowserContext()).newPage();
    superAPage.on("pageerror", (error) => errors.push("superA:" + error.message));
    await superAPage.setViewport({ width: 1440, height: 900 });
    await superAPage.goto(route("/pages/auth/staff-login.html"));
    await superAPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const superAApi = (endpoint, body = null) => superAPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await superAApi("/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const superACode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await superAApi("/staff/auth/mfa", { method: "totp", code: superACode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");

    // Verify CSRF required on POST
    const csrfStatus = await superAPage.evaluate(async (url) => (await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id: "sen-1", approve: true, reason: "tanpa csrf", currentPassword: "x", version: "x" })
    })).status, route("/api/superadmin/sensitive-approvals/decide"));
    assert.equal(csrfStatus, 403);

    await superAPage.goto(route("/pages/superadmin/sensitive-approvals.html"));
    await superAPage.waitForSelector(".review-table tbody tr");
    assert.equal(await superAPage.$eval(".product-preview-controls", (el) => el.hidden), true);
    assert.doesNotMatch(await superAPage.$eval("#support-root", (el) => el.textContent), /Data contoh dua halaman ini|Kode MFA contoh/);
    assert.equal(await superAPage.$$eval(".review-stats .catalog-stat strong", (nodes) => nodes.map((n) => n.textContent).join(",")), "5,2,3,0");
    assert.equal(await superAPage.$$eval(".review-table tbody tr", (rows) => rows.length), 5);
    await superAPage.screenshot({ path: path.join(output, "list-desktop.png"), fullPage: true });

    // Non-blocking continuous typing in #approval-search
    await superAPage.evaluate(() =>
    {
      window.__approvalSearchRef = document.getElementById("approval-search");
    });
    await superAPage.focus("#approval-search");
    await superAPage.type("#approval-search", "RV-261224-SENRF1", { delay: 35 });
    await superAPage.waitForFunction(() => document.querySelectorAll(".review-table tbody tr").length === 1);
    const searchCheck = await superAPage.evaluate(() =>
    {
      const el = document.getElementById("approval-search");
      return {
        sameNode: el === window.__approvalSearchRef,
        focused: document.activeElement === el,
        value: el?.value || ""
      };
    });
    assert.equal(searchCheck.sameNode, true);
    assert.equal(searchCheck.focused, true);
    assert.equal(searchCheck.value, "RV-261224-SENRF1");

    // Open own refund proposal -> buttons disabled + blocker banner visible + all 4 tabs work
    await superAPage.click(".review-table tbody tr button");
    await superAPage.waitForSelector(".report-tabs");
    const ownDetailText = await superAPage.$eval("#support-root", (el) => el.textContent);
    assert.match(ownDetailText, /Batas keputusan/);
    assert.match(ownDetailText, /Pengaju tidak dapat memutuskan usulannya sendiri/);
    const disabledStates = await superAPage.$$eval(".report-heading .support-actions button", (btns) => btns.map((b) => b.disabled));
    assert.deepEqual(disabledStates, [true, true]);
    for (const label of ["Dampak", "Bukti", "Aktivitas", "Ringkasan"])
    {
      await superAPage.evaluate((text) =>
      {
        const btn = Array.from(document.querySelectorAll(".report-tabs button")).find((b) => b.textContent === text);
        btn.click();
      }, label);
      await superAPage.waitForFunction((text) =>
        document.querySelector('.report-tabs [aria-current="page"]')?.textContent === text, {}, label);
    }
    await superAPage.screenshot({ path: path.join(output, "detail-own-blocked.png"), fullPage: true });

    // SuperAdmin A approves material-stock proposal submitted by Admin via modal dialog
    await superAPage.goto(route("/pages/superadmin/sensitive-approvals.html?item=" + seeded.materialApprovalId));
    await superAPage.waitForSelector(".report-tabs");
    await superAPage.click(".report-heading .queue-button--primary");
    await superAPage.waitForSelector("#approval-decision-reason");
    // Test wrong password shows error inside dialog without closing
    await superAPage.type("#approval-decision-reason", "Jumlah mawar opname sudah diverifikasi di ruang dingin.");
    await superAPage.type("#approval-currentPassword", "salah-sandi");
    await superAPage.click('input[name="acknowledgement"]');
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() => document.querySelector(".support-errors")?.textContent.includes("Kata sandi SuperAdmin tidak cocok"));
    // Fix password and submit
    await superAPage.$eval("#approval-currentPassword", (el) =>
    {
      el.value = "";
      el.focus();
    });
    await superAPage.type("#approval-currentPassword", fixture.password);
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("disetujui dan dicatat pada audit log"));
    assert.match(await superAPage.$eval(".review-note", (el) => el.textContent), /Disetujui/);

    // Verify unpaid cancelled order shows honest block banner instead of dead-end PH-06 option
    await superAPage.goto(route("/pages/superadmin/sensitive-approvals.html?source=" + seeded.terminalUnpaidOrder));
    await superAPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Koreksi status langsung belum dapat diajukan"));
    assert.equal(await superAPage.$(".report-heading .queue-button--primary"), null);

    // Verify orders-queue shows clear nextAction & recovery button for unpaid PH-06 order and navigates cleanly to T-19 recovery
    await superAPage.goto(route("/pages/staff/orders-queue.html?tab=attention&order=" + seeded.terminalRecoveryOrder));
    await superAPage.waitForSelector("#open-case-action");
    assert.match(await superAPage.$eval("#detail-action-copy", (el) => el.textContent), /belum lunas/);
    assert.match(await superAPage.$eval("#detail-case-title", (el) => el.textContent), /Pembayaran belum terverifikasi lunas/);
    await superAPage.screenshot({ path: path.join(output, "orders-queue-attention.png"), fullPage: true });
    await Promise.all([
      superAPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
      superAPage.click("#open-case-action")
    ]);
    await superAPage.waitForFunction(() => document.getElementById("support-root")?.textContent.includes("Pemulihan status hasil koreksi T-19"));

    // Propose T-19 terminal correction via UI flow
    await superAPage.goto(route("/pages/superadmin/sensitive-approvals.html?source=select"));
    await superAPage.waitForSelector("#correction-source");
    await superAPage.select("#correction-source", seeded.terminalPaidOrder);
    await superAPage.waitForFunction((orderNo) => document.getElementById("support-root").textContent.includes(orderNo), {}, seeded.terminalPaidOrder);
    await superAPage.click(".report-heading .queue-button--primary");
    await superAPage.waitForSelector("#correction-target-status");
    await superAPage.select("#correction-target-status", "TERKIRIM");
    await superAPage.type("#correction-reference", "BA-UAT-T19-001");
    await superAPage.type("#correction-reason", "Pesanan perlu dikembalikan ke status Terkirim untuk pemeriksaan komplain.");
    await superAPage.type("#approval-currentPassword", fixture.password);
    await superAPage.click('input[name="acknowledgement"]');
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("berhasil dibuat"));
    const correctionId = await superAPage.evaluate(() => new URL(location.href).searchParams.get("item"));
    assert.match(correctionId || "", /^sen-[0-9]+$/);
    // Maker cannot approve own T-19
    assert.deepEqual(await superAPage.$$eval(".report-heading .support-actions button", (btns) => btns.map((b) => b.disabled)), [true, true]);

    // Mobile responsive check (390px)
    await superAPage.goto(route("/pages/superadmin/sensitive-approvals.html"));
    await superAPage.waitForSelector(".review-table tbody tr");
    await superAPage.setViewport({ width: 390, height: 844 });
    await new Promise((resolve) => setTimeout(resolve, 150));
    assert.equal(await superAPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1), false);
    await superAPage.screenshot({ path: path.join(output, "list-mobile.png"), fullPage: true });
    await superAPage.setViewport({ width: 1440, height: 900 });

    // Simulated 503 failure & recovery
    await superAPage.setRequestInterception(true);
    const failReq = (request) => new URL(request.url()).searchParams.get("route") === "/api/superadmin/sensitive-approvals"
      ? request.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "SENSITIVE_APPROVALS_UNAVAILABLE", message: "Simulasi layanan tidak tersedia." } }) })
      : request.continue();
    superAPage.on("request", failReq);
    await superAPage.evaluate(() =>
    {
      const btn = Array.from(document.querySelectorAll(".report-tools button")).find((b) => b.textContent === "Muat ulang");
      btn.click();
    });
    await superAPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Pengajuan belum dapat dimuat"));
    superAPage.off("request", failReq);
    await superAPage.setRequestInterception(false);
    await superAPage.click('.report-state button');
    await superAPage.waitForSelector(".review-table tbody tr");
    await superAPage.close();

    // 4. SuperAdmin B logs in and approves Refund, Manual Payment Evidence (verifying WebP proof link), and T-19 correction
    const superBPage = await (await browser.createBrowserContext()).newPage();
    superBPage.on("pageerror", (error) => errors.push("superB:" + error.message));
    await superBPage.setViewport({ width: 1440, height: 900 });
    await superBPage.goto(route("/pages/auth/staff-login.html"));
    await superBPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const superBApi = (endpoint, body = null) => superBPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await superBApi("/staff/auth/login", { email: "recovery-owner@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const superBCode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await superBApi("/staff/auth/mfa", { method: "totp", code: superBCode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");

    // Approve Refund > P-18
    await superBPage.goto(route("/pages/superadmin/sensitive-approvals.html?item=" + seeded.refundApprovalId));
    await superBPage.waitForSelector(".report-tabs");
    await superBPage.click(".report-heading .queue-button--primary");
    await superBPage.waitForSelector("#approval-decision-reason");
    await superBPage.type("#approval-decision-reason", "SuperAdmin kedua menyetujui refund di atas P-18.");
    await superBPage.type("#approval-currentPassword", fixture.password);
    await superBPage.click('input[name="acknowledgement"]');
    await superBPage.click('#support-dialog-actions button[type="submit"]');
    await superBPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("disetujui dan dicatat pada audit log"));

    // Inspect evidence tab of manual reconciliation & verify evidence endpoint returns WebP, then approve
    await superBPage.goto(route("/pages/superadmin/sensitive-approvals.html?item=" + seeded.reconApprovalId + "&tab=evidence"));
    await superBPage.waitForSelector('.review-attachment a');
    const proofHref = await superBPage.$eval(".review-attachment a", (a) => a.href);
    assert.match(proofHref, /route=%2Fapi%2Fsuperadmin%2Fsensitive-approvals%2Fevidence/);
    const proofCheck = await superBPage.evaluate(async (url) =>
    {
      const res = await fetch(url, { credentials: "same-origin" });
      return { status: res.status, type: res.headers.get("content-type") };
    }, proofHref);
    assert.equal(proofCheck.status, 200);
    assert.equal(proofCheck.type, "image/webp");
    await superBPage.click(".report-heading .queue-button--primary");
    await superBPage.waitForSelector("#approval-decision-reason");
    await superBPage.type("#approval-decision-reason", "Foto bukti dasbor Midtrans sesuai tagihan dan referensi.");
    await superBPage.type("#approval-currentPassword", fixture.password);
    await superBPage.click('input[name="acknowledgement"]');
    await superBPage.click('#support-dialog-actions button[type="submit"]');
    await superBPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("disetujui dan dicatat pada audit log"));

    // Approve T-19 terminal correction proposed by SuperAdmin A
    await superBPage.goto(route("/pages/superadmin/sensitive-approvals.html?item=" + correctionId));
    await superBPage.waitForSelector(".report-tabs");
    await superBPage.click(".report-heading .queue-button--primary");
    await superBPage.waitForSelector("#approval-decision-reason");
    await superBPage.type("#approval-decision-reason", "Koreksi T-19 diverifikasi oleh SuperAdmin kedua.");
    await superBPage.type("#approval-currentPassword", fixture.password);
    await superBPage.click('input[name="acknowledgement"]');
    await superBPage.click('#support-dialog-actions button[type="submit"]');
    await superBPage.waitForFunction(() => document.getElementById("support-feedback")?.textContent.includes("disetujui dan dicatat pada audit log"));
    await superBPage.screenshot({ path: path.join(output, "detail-approved-t19.png"), fullPage: true });
    await superBPage.close();

    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed: true, engine, errors }));
  }
  finally
  {
    await browser?.close();
    server.kill();
  }
}

verify().catch((error) =>
{
  console.error(error);
  process.exit(1);
});
