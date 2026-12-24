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
  const seeded = JSON.parse(runPhp("tests/integration/reconciliation-financial-report.php", ["--seed"], env));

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
    "/pages/superadmin/payment-reconciliation.html",
    "/pages/superadmin/financial-report.html",
    "/pages/superadmin/sensitive-approvals.html",
    "/pages/staff/orders-queue.html",
    "/pages/staff/admin-dashboard.html"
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
  const output = path.join("storage/reports/uat-rekonsiliasi-keuangan/screenshots", engine);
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

    // 1. Anonymous denied on reconciliation & financial report APIs
    assert.ok([401, 403].includes((await fetch(route("/api/superadmin/payment-reconciliation"))).status));
    assert.ok([401, 403].includes((await fetch(route("/api/superadmin/financial-report"))).status));

    browser = await runtime.launch({ headless: true, pipe: true });

    // 2. Admin denied on both APIs & both HTML pages
    const adminPage = await (await browser.createBrowserContext()).newPage();
    adminPage.on("pageerror", (error) => errors.push("admin:" + error.message));
    await loginStaff(adminPage, "admin@auth.example.test");
    assert.equal(await adminPage.evaluate(async (url) => (await fetch(url, { credentials: "same-origin" })).status,
      route("/api/superadmin/payment-reconciliation")), 403);
    assert.equal(await adminPage.evaluate(async (url) => (await fetch(url, { credentials: "same-origin" })).status,
      route("/api/superadmin/financial-report")), 403);
    await adminPage.goto(route("/pages/superadmin/payment-reconciliation.html"));
    await adminPage.waitForFunction(() => document.documentElement.dataset.staffSession === "denied");
    await adminPage.goto(route("/pages/superadmin/financial-report.html"));
    await adminPage.waitForFunction(() => document.documentElement.dataset.staffSession === "denied");
    await adminPage.close();

    // 3. SuperAdmin A on payment-reconciliation.html
    const superAPage = await (await browser.createBrowserContext()).newPage();
    superAPage.on("pageerror", (error) => errors.push("superA:" + error.message));
    await superAPage.setViewport({ width: 1440, height: 900 });
    await loginStaff(superAPage, "superadmin@auth.example.test");

    // Verify CSRF required on POST endpoints
    assert.equal(await superAPage.evaluate(async (url) => (await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id: "1", reference: "x", reason: "tanpa csrf" })
    })).status, route("/api/superadmin/payment-reconciliation/verify")), 403);
    assert.equal(await superAPage.evaluate(async (url) => (await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ period: "current", reason: "tanpa csrf", currentPassword: "x" })
    })).status, route("/api/superadmin/financial-report/export")), 403);
    assert.equal(await superAPage.evaluate(async (url) => (await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ period: "current", reason: "tanpa csrf", currentPassword: "x" })
    })).status, route("/api/superadmin/financial-report/export-pdf")), 403);

    await superAPage.goto(route("/pages/superadmin/payment-reconciliation.html"));
    await superAPage.waitForSelector(".review-table tbody tr");
    assert.equal(await superAPage.$eval(".product-preview-controls", (el) => el.hidden), true);
    assert.doesNotMatch(await superAPage.$eval("#support-root", (el) => el.textContent), /Data contoh dua halaman ini|Kode MFA contoh/);
    assert.equal(await superAPage.$$eval(".review-stats .catalog-stat strong", (nodes) => nodes.map((n) => n.textContent).join(",")), "4,0,0,4");
    await superAPage.screenshot({ path: path.join(output, "recon-list-desktop.png"), fullPage: true });

    // Non-blocking search: typing multiple chars must keep focus on search input
    await superAPage.focus("#live-reconciliation-search");
    await superAPage.type("#live-reconciliation-search", "PH03", { delay: 40 });
    assert.equal(await superAPage.evaluate(() => document.activeElement?.id), "live-reconciliation-search");
    await superAPage.waitForFunction(() => document.querySelectorAll(".review-table tbody tr").length === 1);
    assert.equal(await superAPage.evaluate(() => document.activeElement?.id), "live-reconciliation-search");
    assert.match(await superAPage.$eval(".review-table tbody", (el) => el.textContent), /RVG-P3-PH03/);

    // Open PH_03 detail, check all 4 tabs
    await superAPage.click(`.review-table button[data-case-id="${seeded.attemptPh03}"]`);
    await superAPage.waitForSelector(".product-detail-tabs button[data-tab='comparison']");
    await superAPage.click(".product-detail-tabs button[data-tab='comparison']");
    assert.match(await superAPage.$eval("#support-root", (el) => el.textContent), /Perbandingan transaksi/);
    await superAPage.click(".product-detail-tabs button[data-tab='evidence']");
    assert.match(await superAPage.$eval("#support-root", (el) => el.textContent), /Belum ada lampiran bukti manual/);
    await superAPage.click(".product-detail-tabs button[data-tab='activity']");
    assert.match(await superAPage.$eval("#support-root", (el) => el.textContent), /Aktivitas pemeriksaan/);
    await superAPage.click(".product-detail-tabs button[data-tab='overview']");

    // Manual button initially disabled until gateway check fails with 503
    const manualDisabledBefore = await superAPage.evaluate(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Ajukan bukti manual");
      return btn?.disabled;
    });
    assert.equal(manualDisabledBefore, true);

    // Click Periksa gateway -> 503 outage unlocks Ajukan bukti manual
    await superAPage.evaluate(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Periksa gateway");
      btn.click();
    });
    await superAPage.waitForSelector("#reconciliation-live-form");
    await superAPage.type("#recon-verify-reason", "Pemeriksaan E2E saat API gateway gangguan 503.");
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() =>
      !document.querySelector("#reconciliation-live-form [role='alert']").hidden
    );
    await superAPage.click("#support-dialog-close");
    await superAPage.waitForFunction(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Ajukan bukti manual");
      return btn && !btn.disabled;
    });
    await superAPage.screenshot({ path: path.join(output, "recon-detail-outage.png"), fullPage: true });

    // Submit manual evidence via modal
    await superAPage.evaluate(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Ajukan bukti manual");
      btn.click();
    });
    await superAPage.waitForSelector("#recon-manual-file");
    const fileInput = await superAPage.$("#recon-manual-file");
    await fileInput.uploadFile(path.resolve("public/assets/images/products/plant.jpg"));
    await superAPage.type("#recon-manual-reason", "Unggah bukti pelunasan dasbor Midtrans 270000.");
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Menunggu SuperAdmin berbeda"));

    // Verify Evidence tab shows uploaded photo (HTTP 200 image/webp) and cross-link to sensitive-approvals
    await superAPage.click(".product-detail-tabs button[data-tab='evidence']");
    const photoHref = await superAPage.$eval("a[href*='evidence']", (a) => a.href);
    const photoCheck = await superAPage.evaluate(async (url) =>
    {
      const res = await fetch(url, { credentials: "same-origin" });
      return { status: res.status, type: res.headers.get("content-type") };
    }, photoHref);
    assert.equal(photoCheck.status, 200);
    assert.match(photoCheck.type || "", /image\/webp/i);
    assert.ok(await superAPage.$("a[href*='sensitive-approvals']"));

    // Test gateway match auto-resolution on RVG-P3-MATCH
    await superAPage.goto(route(`/pages/superadmin/payment-reconciliation.html?item=${seeded.attemptMatch}`));
    await superAPage.waitForSelector(".product-detail-tabs");
    await superAPage.evaluate(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Periksa gateway");
      btn.click();
    });
    await superAPage.waitForSelector("#recon-verify-reason");
    await superAPage.type("#recon-verify-reason", "Konfirmasi settlement QRIS yang sudah masuk.");
    await superAPage.click('#support-dialog-actions button[type="submit"]');
    await superAPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Rekonsiliasi selesai"));

    // 4. SuperAdmin B approves manual proposal on PH_03 directly from payment-reconciliation.html
    const superBPage = await (await browser.createBrowserContext()).newPage();
    superBPage.on("pageerror", (error) => errors.push("superB:" + error.message));
    await superBPage.setViewport({ width: 1440, height: 900 });
    await loginStaff(superBPage, "recovery-owner@auth.example.test");
    await superBPage.goto(route(`/pages/superadmin/payment-reconciliation.html?item=${seeded.attemptPh03}`));
    await superBPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Siap diputuskan oleh Anda"));
    await superBPage.evaluate(() =>
    {
      const btn = [...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "Setujui bukti");
      btn.click();
    });
    await superBPage.waitForSelector("#recon-decide-password");
    await superBPage.type("#recon-decide-reason", "Bukti dasbor Midtrans cocok 270000 dan disetujui.");
    await superBPage.$eval("#recon-decide-password", (el) => { el.value = ""; el.focus(); });
    await superBPage.type("#recon-decide-password", fixture.password);
    await superBPage.click('#support-dialog-actions button[type="submit"]');
    await superBPage.waitForFunction(() => document.getElementById("support-root").textContent.includes("Rekonsiliasi selesai"));
    await superBPage.close();

    // 5. SuperAdmin A on financial-report.html (desktop + period switching + CSV export + mobile)
    await superAPage.goto(route("/pages/superadmin/financial-report.html"));
    await superAPage.waitForFunction(() => document.getElementById("finance-report-content")?.dataset.ready === "true");
    const financeText = await superAPage.$eval("#laporan-keuangan", (el) => el.textContent);
    assert.doesNotMatch(financeText, /Data ilustrasi|DEMO-006|Oktober 2026/);
    assert.match(await superAPage.$eval("#gross-total", (el) => el.textContent), /Rp\s*1\.510\.000/);
    assert.match(await superAPage.$eval("#refund-total", (el) => el.textContent), /Rp\s*100\.000/);
    assert.match(await superAPage.$eval("#after-refund-total", (el) => el.textContent), /Rp\s*1\.410\.000/);
    assert.match(await superAPage.$eval("#pending-cod", (el) => el.textContent), /Rp\s*240\.000/);
    assert.match(await superAPage.$eval("#finance-extra-notes", (el) => el.textContent), /Refund belum cair: Rp 75\.000/);
    assert.match(await superAPage.$eval("#finance-extra-notes", (el) => el.textContent), /Sengketa pembayaran: Rp 195\.000/);
    assert.equal(await superAPage.$eval("#finance-export-btn", (el) => el.hidden), false);
    assert.equal(await superAPage.$eval("#finance-export-pdf-btn", (el) => el.hidden), false);
    assert.equal(await superAPage.$eval("#finance-custom-range", (el) => el.hidden), true);
    await superAPage.screenshot({ path: path.join(output, "finance-desktop.png"), fullPage: true });

    // Switch to previous 28d period
    await superAPage.select("#period-select", "previous");
    await superAPage.waitForFunction(() =>
      document.getElementById("finance-report-content")?.dataset.ready === "true"
      && /Rp\s*400\.000/.test(document.getElementById("gross-total").textContent)
    );

    // Switch back to current & test audited CSV export
    await superAPage.select("#period-select", "current");
    await superAPage.waitForFunction(() =>
      document.getElementById("finance-report-content")?.dataset.ready === "true"
      && /Rp\s*1\.510\.000/.test(document.getElementById("gross-total").textContent)
    );
    await superAPage.click("#finance-export-btn");
    await superAPage.waitForSelector("#finance-export-dialog[open]");
    assert.equal(await superAPage.$eval("#finance-export-format", (el) => el.value), "csv");
    await superAPage.type("#finance-export-reason", "Ekspor CSV laporan keuangan E2E SuperAdmin.");
    await superAPage.$eval("#finance-export-password", (el) => { el.value = ""; el.focus(); });
    await superAPage.type("#finance-export-password", fixture.password);
    await superAPage.click("#finance-export-submit");
    await superAPage.waitForFunction(() =>
      !document.getElementById("finance-export-dialog").open
      && document.getElementById("finance-data-note").textContent.includes(".csv")
      && document.getElementById("finance-data-note").textContent.includes("dicatat pada audit log")
    );

    // Test audited designed PDF export
    await superAPage.click("#finance-export-pdf-btn");
    await superAPage.waitForSelector("#finance-export-dialog[open]");
    assert.equal(await superAPage.$eval("#finance-export-format", (el) => el.value), "pdf");
    await superAPage.type("#finance-export-reason", "Ekspor PDF berdesain laporan keuangan E2E SuperAdmin.");
    await superAPage.$eval("#finance-export-password", (el) => { el.value = ""; el.focus(); });
    await superAPage.type("#finance-export-password", fixture.password);
    await superAPage.click("#finance-export-submit");
    await superAPage.waitForFunction(() =>
      !document.getElementById("finance-export-dialog").open
      && document.getElementById("finance-data-note").textContent.includes(".pdf")
      && document.getElementById("finance-data-note").textContent.includes("dicatat pada audit log")
    );

    // 6. Check zero horizontal overflow at desktop (1440) and mobile (390) on both pages
    for (const [label, targetUrl, shot] of [
      ["finance-mobile", route("/pages/superadmin/financial-report.html"), "finance-mobile.png"],
      ["recon-mobile", route("/pages/superadmin/payment-reconciliation.html"), "recon-mobile.png"]
    ])
    {
      await superAPage.setViewport({ width: 390, height: 844 });
      await superAPage.goto(targetUrl);
      if (label === "finance-mobile")
      {
        await superAPage.waitForFunction(() => document.getElementById("finance-report-content")?.dataset.ready === "true");
      }
      else
      {
        await superAPage.waitForSelector(".review-stats .catalog-stat");
      }
      const overflow = await superAPage.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
      assert.equal(overflow, false, `${label} horizontal overflow`);
      await superAPage.screenshot({ path: path.join(output, shot), fullPage: true });
    }

    await superAPage.close();
    assert.deepEqual(errors, []);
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
