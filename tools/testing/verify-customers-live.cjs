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
  const seeded = JSON.parse(runPhp("tests/integration/customer-management.php", ["--seed"], env));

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
    "/pages/staff/customers.html",
    "/pages/staff/orders-queue.html"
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
  const output = path.join("storage/reports/foundation/customer-management", engine);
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

    // 1. Anonymous HTTP access denied
    assert.ok([401, 403].includes((await fetch(route("/api/staff/customers"))).status));
    assert.ok([401, 403].includes((await fetch(route("/api/staff/customers/detail?id=" + seeded.customerId))).status));

    browser = await runtime.launch({ headless: true, pipe: true });

    // 2. Customer session cannot access staff customer endpoints
    const customerPage = await (await browser.createBrowserContext()).newPage();
    customerPage.on("pageerror", (error) => errors.push("customer:" + error.message));
    await customerPage.goto(route("/pages/auth/customer-login.html"));
    await customerPage.waitForFunction(() => Boolean(window.RylvaBackend));
    await customerPage.evaluate(async (password) =>
    {
      await window.RylvaBackend.request("/auth/login",
      {
        email: "customer@auth.example.test",
        password,
        captchaToken: "local-fixture-login"
      });
    }, fixture.password);
    const customerProbe = await customerPage.evaluate(async (url) => (await fetch(url, { credentials: "same-origin" })).status,
      route("/api/staff/customers"));
    assert.ok([401, 403].includes(customerProbe));

    // 3. SuperAdmin full E2E flow in query-routing mode
    const superPage = await (await browser.createBrowserContext()).newPage();
    superPage.on("pageerror", (error) => errors.push("superadmin:" + error.message));
    await superPage.setViewport({ width: 1440, height: 900 });
    await superPage.goto(route("/pages/auth/staff-login.html"));
    await superPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const superApi = (endpoint, body = null) => superPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });

    await superApi("/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const superCode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await superApi("/staff/auth/mfa", { method: "totp", code: superCode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");

    // Verify CSRF enforcement on POST without token
    const csrfStatus = await superPage.evaluate(async (url) =>
    {
      const response = await fetch(url,
      {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ accountId: 1, note: "Uji tanpa CSRF" })
      });
      return response.status;
    }, route("/api/staff/customers/note"));
    assert.equal(csrfStatus, 403);

    await superPage.goto(route("/pages/staff/customers.html"));
    await superPage.waitForSelector(".customer-directory tbody tr");
    assert.equal(await superPage.$eval(".product-preview-controls", (el) => el.hidden), true);
    assert.doesNotMatch(await superPage.$eval("#customer-view", (el) => el.textContent), /snapshot 4 November 2026|Pratinjau data contoh/);
    assert.equal(await superPage.$$eval(".customer-summary strong", (nodes) => nodes.map((n) => n.textContent).join(",")), "7,1,5,1");
    assert.equal(await superPage.$$eval(".customer-directory tbody tr", (rows) => rows.length), 5);
    await superPage.screenshot({ path: path.join(output, "list-desktop.png"), fullPage: true });

    // Search by order reference with simultaneous continuous typing (input must stay mounted & focused without dropping chars!)
    await superPage.evaluate(() =>
    {
      window.__searchInputRef = document.getElementById("customer-search");
    });
    await superPage.focus("#customer-search");
    await superPage.type("#customer-search", seeded.orderReference, { delay: 35 });
    await superPage.waitForFunction(() => document.querySelectorAll(".customer-directory tbody tr").length === 1);
    const searchCheck = await superPage.evaluate(() =>
    {
      const el = document.getElementById("customer-search");
      return {
        sameNode: el === window.__searchInputRef,
        focused: document.activeElement === el,
        value: el?.value || ""
      };
    });
    assert.equal(searchCheck.sameNode, true);
    assert.equal(searchCheck.focused, true);
    assert.equal(searchCheck.value, seeded.orderReference);
    assert.match(await superPage.$eval(".customer-directory", (el) => el.textContent), /cu\*\*\*@auth\.example\.test/);
    assert.doesNotMatch(await superPage.$eval(".customer-directory", (el) => el.textContent), /customer@auth\.example\.test/);

    // Open customer detail and check all 5 tabs
    await superPage.click('[data-customer-action="open"]');
    await superPage.waitForSelector(".customer-detail-heading");
    assert.match(await superPage.$eval("#customer-view", (el) => el.textContent), /PH-06/);
    assert.match(await superPage.$eval("#customer-view", (el) => el.textContent), /KP-CUST-OVERDUE1/);
    await superPage.screenshot({ path: path.join(output, "detail-overview.png"), fullPage: true });

    // Orders tab with real query-routed order link
    await superPage.click('[data-customer-action="tab"][data-tab="orders"]');
    await superPage.waitForSelector(".customer-orders");
    const ordersText = await superPage.$eval(".customer-orders", (el) => el.textContent);
    assert.match(ordersText, /RV-261224-CUST01/);
    assert.match(ordersText, /COD \/ UNPAID/);
    assert.match(await superPage.$eval(".customer-orders a", (a) => a.href), /route=%2Fpages%2Fstaff%2Forders-queue\.html&order=RV-261224-CUST/);

    // Addresses tab (read-only)
    await superPage.click('[data-customer-action="tab"][data-tab="addresses"]');
    await superPage.waitForSelector(".customer-address");
    assert.match(await superPage.$eval(".customer-address", (el) => el.textContent), /Kota Bandung/);

    // Notes tab: add & resolve follow-up note
    await superPage.click('[data-customer-action="tab"][data-tab="notes"]');
    await superPage.waitForSelector("#customer-note-text");
    await superPage.click('.customer-note-form button[type="submit"]');
    assert.equal(await superPage.$eval("#customer-note-text", (el) => el.getAttribute("aria-invalid")), "true");
    await superPage.type("#customer-note-text", "Hubungi pelanggan terkait pengiriman ulang bunga.");
    await superPage.click('.customer-note-form input[name="followup"]');
    await superPage.click('.customer-note-form button[type="submit"]');
    await superPage.waitForFunction(() => document.getElementById("customer-feedback")?.textContent.includes("Catatan operasional berhasil disimpan"));
    assert.match(await superPage.$eval("#customer-view", (el) => el.textContent), /Perlu tindak lanjut/);
    await superPage.click('[data-customer-action="resolve"]');
    await superPage.waitForSelector("#customer-action-reason");
    await superPage.type("#customer-action-reason", "Sudah dikonfirmasi penerima siap menerima besok pagi.");
    await superPage.click("#customer-dialog-submit");
    await superPage.waitForFunction(() => document.getElementById("customer-feedback")?.textContent.includes("Hasil tindak lanjut catatan berhasil disimpan"));
    assert.match(await superPage.$eval("#customer-view", (el) => el.textContent), /Sudah ditindaklanjuti/);

    // Deactivate then verify blocked login notices (email + Google), then reactivate customer via dialogs
    await superPage.click('[data-customer-action="deactivate"]');
    await superPage.waitForSelector("#customer-action-reason");
    await superPage.type("#customer-action-reason", "Penonaktifan sementara uji browser E2E.");
    await superPage.click("#customer-dialog-submit");
    await superPage.waitForFunction(() => document.getElementById("customer-feedback")?.textContent.includes("dinonaktifkan sementara"));
    assert.match(await superPage.$eval(".customer-detail-heading", (el) => el.textContent), /Dinonaktifkan/);

    // Verify deactivated customer sees explicit blocked notice on email+password login AND Google login redirect
    const blockedPage = await (await browser.createBrowserContext()).newPage();
    blockedPage.on("pageerror", (error) => errors.push("blocked-customer:" + error.message));
    await blockedPage.setRequestInterception(true);
    blockedPage.on("request", (request) =>
    {
      if (request.url().startsWith("https://challenges.cloudflare.com/turnstile/"))
      {
        request.respond(
        {
          status: 200,
          contentType: "text/javascript",
          body: "window.turnstile={render(c,o){const b=document.createElement('button');b.type='button';b.dataset.localCaptcha='true';b.onclick=()=>o.callback('local-fixture-'+o.action);c.append(b);return 'w';},reset(){},remove(){}};"
        });
      }
      else
      {
        request.continue();
      }
    });
    await blockedPage.goto(route("/pages/auth/customer-login.html"));
    await blockedPage.waitForSelector("#auth-email");
    await blockedPage.type("#auth-email", "customer@auth.example.test");
    await blockedPage.type("#auth-password", fixture.password);
    await blockedPage.waitForSelector("[data-local-captcha]");
    await blockedPage.click("[data-local-captcha]");
    await blockedPage.waitForFunction(() => !document.getElementById("auth-submit").disabled);
    await blockedPage.click("#auth-submit");
    await blockedPage.waitForFunction(() => document.getElementById("auth-notice")?.textContent.includes("Hubungi RylVa Green"));
    await blockedPage.goto(route("/pages/auth/customer-login.html?googleResult=blocked"));
    await blockedPage.waitForFunction(() => document.getElementById("auth-notice")?.textContent.includes("Hubungi RylVa Green"));
    await blockedPage.close();

    await superPage.click('[data-customer-action="reactivate"]');
    await superPage.waitForSelector("#customer-action-password");
    await superPage.type("#customer-action-reason", "Aktivasi ulang setelah pemeriksaan selesai.");
    await superPage.type("#customer-action-password", fixture.password);
    await superPage.click("#customer-dialog-submit");
    await superPage.waitForFunction(() => document.getElementById("customer-feedback")?.textContent.includes("berhasil diaktifkan kembali"));
    assert.match(await superPage.$eval(".customer-detail-heading", (el) => el.textContent), /Aktif/);

    // Activity tab shows real audit entries
    await superPage.click('[data-customer-action="tab"][data-tab="activity"]');
    await superPage.waitForSelector(".customer-activity li");
    const activityText = await superPage.$eval(".customer-activity", (el) => el.textContent);
    assert.match(activityText, /Akun diaktifkan kembali/);
    assert.match(activityText, /Akun dinonaktifkan sementara/);

    // Anonymize eligible customer Yuni
    await superPage.goto(route("/pages/staff/customers.html?customer=" + seeded.yuniId));
    await superPage.waitForSelector(".customer-detail-heading");
    await superPage.click('[data-customer-action="anonymize"]');
    await superPage.waitForSelector("#customer-action-phrase");
    await superPage.type("#customer-action-reason", "Permintaan penghapusan akun Yuni telah diverifikasi.");
    await superPage.type("#customer-action-password", fixture.password);
    await superPage.type("#customer-action-phrase", "ANONIMKAN");
    await superPage.click("#customer-action-confirmed");
    await superPage.click("#customer-dialog-submit");
    await superPage.waitForFunction(() => document.getElementById("customer-feedback")?.textContent.includes("telah dianonimkan"));
    assert.match(await superPage.$eval(".customer-detail-heading", (el) => el.textContent), /Dianonimkan/);

    // Return to list and test CSV export
    await superPage.click('[data-customer-action="back"]');
    await superPage.waitForSelector(".customer-directory tbody tr");
    await superPage.evaluate(() =>
    {
      const original = window.URL.createObjectURL.bind(window.URL);
      window.URL.createObjectURL = (blob) =>
      {
        blob.text().then((value) => window.customerExportCsv = value);
        return original(blob);
      };
    });
    await superPage.click('[data-customer-action="export"]');
    await superPage.waitForSelector("#customer-action-password");
    await superPage.type("#customer-action-reason", "Ekspor berkala operasional untuk audit.");
    await superPage.type("#customer-action-password", fixture.password);
    await superPage.click("#customer-dialog-submit");
    await superPage.waitForFunction(() => Boolean(window.customerExportCsv));
    const csv = await superPage.evaluate(() => window.customerExportCsv);
    assert.match(csv, /cu\*\*\*@auth\.example\.test/);
    assert.doesNotMatch(csv, /customer@auth\.example\.test/);
    assert.match(csv, /'=SUM\(1,2\) Budi Santoso/);

    // Mobile responsive check (390px, zero horizontal overflow)
    await superPage.setViewport({ width: 390, height: 844 });
    await superPage.waitForTimeout?.(100);
    await new Promise((resolve) => setTimeout(resolve, 150));
    assert.equal(await superPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1), false);
    await superPage.screenshot({ path: path.join(output, "list-mobile.png"), fullPage: true });
    await superPage.setViewport({ width: 1440, height: 900 });

    // Simulated 503 failure -> honest error state & recovery
    await superPage.setRequestInterception(true);
    const failList = (request) => new URL(request.url()).searchParams.get("route") === "/api/staff/customers"
      ? request.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "CUSTOMER_SERVICE_UNAVAILABLE", message: "Simulasi gangguan database." } }) })
      : request.continue();
    superPage.on("request", failList);
    await superPage.click('[data-customer-action="reload"]');
    await superPage.waitForFunction(() => document.getElementById("customer-view").textContent.includes("Data pelanggan gagal dimuat"));
    assert.equal(await superPage.$(".customer-directory"), null);
    superPage.off("request", failList);
    await superPage.setRequestInterception(false);
    await superPage.click('.customer-empty [data-customer-action="reload"]');
    await superPage.waitForSelector(".customer-directory tbody tr");

    // 4. Admin role checks: cannot see SuperAdmin buttons, API rejects SuperAdmin actions, Activity scoped to self
    const adminPage = await (await browser.createBrowserContext()).newPage();
    adminPage.on("pageerror", (error) => errors.push("admin:" + error.message));
    await adminPage.setViewport({ width: 1440, height: 900 });
    await adminPage.goto(route("/pages/auth/staff-login.html"));
    await adminPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const adminApi = (endpoint, body = null) => adminPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });

    await adminApi("/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const adminCode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await adminApi("/staff/auth/mfa", { method: "totp", code: adminCode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");

    await adminPage.goto(route("/pages/staff/customers.html"));
    await adminPage.waitForSelector(".customer-directory tbody tr");
    assert.equal(await adminPage.$('[data-customer-action="export"]'), null);
    await adminPage.goto(route("/pages/staff/customers.html?customer=" + seeded.customerId));
    await adminPage.waitForSelector(".customer-detail-heading");
    assert.ok(await adminPage.$('[data-customer-action="deactivate"]'));
    assert.equal(await adminPage.$('[data-customer-action="reactivate"]'), null);
    assert.equal(await adminPage.$('[data-customer-action="anonymize"]'), null);
    await adminPage.click('[data-customer-action="tab"][data-tab="activity"]');
    await adminPage.waitForSelector(".customer-activity li");
    const adminActivityText = await adminPage.$eval(".customer-activity", (el) => el.textContent);
    assert.doesNotMatch(adminActivityText, /Akun diaktifkan kembali/);

    // Verify Admin HTTP call to export is rejected with 403
    const adminExportError = await adminPage.evaluate(async (password) =>
    {
      try
      {
        await window.RylvaBackend.channel("/staff/auth/config").request("/api/staff/customers/export",
        {
          reason: "Admin mencoba ekspor via API langsung",
          currentPassword: password
        });
        return 200;
      }
      catch (error)
      {
        return error.status;
      }
    }, fixture.password);
    assert.equal(adminExportError, 403);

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
  process.exitCode = 1;
});
