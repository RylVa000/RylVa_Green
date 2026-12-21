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
  console.log(runPhp("tests/integration/bouquet-production.php", ["--seed"], env));
  console.log(runPhp("tests/integration/operational-report.php", [], env));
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
  for (const logical of ["/pages/auth/staff-login.html", "/pages/auth/customer-login.html", "/pages/staff/operational-report.html"])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
    { env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }, windowsHide: true, stdio: "ignore" });
  let browser;
  const errors = [];
  const output = path.join("storage/reports/foundation/operational-report", engine);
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
    assert.ok([401, 403].includes((await fetch(route("/api/staff/operational-report"))).status));
    browser = await runtime.launch({ headless: true, pipe: true });
    const page = await (await browser.createBrowserContext()).newPage();
    page.on("pageerror", (error) => errors.push(error.message));
    await page.setViewport({ width: 1440, height: 900 });
    await page.goto(route("/pages/auth/staff-login.html"));
    await page.waitForFunction(() => Boolean(window.RylvaBackend));
    const api = (endpoint, body = null) => page.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await api("/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const code = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await api("/staff/auth/mfa", { method: "totp", code, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
    await page.goto(route("/pages/staff/operational-report.html?role=superadmin"));
    await page.waitForSelector(".report-metrics");
    assert.equal(await page.$eval(".report-preview", (element) => element.hidden), true);
    assert.doesNotMatch(await page.$eval("#report-root", (element) => element.textContent), /Pratinjau data contoh|Muat data contoh/);
    const data = await api("/api/staff/operational-report");
    assert.equal(await page.$eval(".report-metric strong", (element) => Number(element.textContent)), data.orders.filter((order) => order.created >= data.start && order.created <= data.end).length);
    await page.screenshot({ path: path.join(output, "overview.png"), fullPage: true });
    await page.click('[data-tab="orders"]');
    await page.waitForSelector(".report-table");
    const id = data.orders[0].id;
    await page.type("#report-search", id);
    assert.equal(await page.$eval(".report-table tbody tr", (row) => row.cells[0].textContent), id);
    assert.match(await page.$eval(".report-row-link", (link) => link.href), new RegExp("order=" + id));
    await page.click('[data-tab="products"]');
    await page.waitForFunction(() => document.querySelector(".report-table")?.textContent.includes("BUKET-UJI"));
    await page.evaluate(() =>
    {
      const original = window.URL.createObjectURL.bind(window.URL);
      window.URL.createObjectURL = (blob) =>
      {
        blob.text().then((value) => window.reportCsvTest = value);
        return original(blob);
      };
    });
    await page.click('[data-report-action="export"]');
    await page.waitForFunction(() => window.reportCsvTest?.includes("BUKET-UJI"));
    await page.click('[data-tab="stock"]');
    await page.waitForFunction(() => document.querySelector(".report-table")?.textContent.includes("QUICK-UJI-1"));
    const studio = data.locations.find((location) => location.name === "Studio Uji");
    await page.select("#report-location", studio.id);
    assert.match(await page.$eval(".report-table", (table) => table.textContent), /Studio Uji/);
    await page.click('[data-stock="bahan"]');
    await page.waitForFunction(() => document.querySelector(".report-table")?.textContent.includes("Mawar uji buket"));
    await page.click('[data-stock="movements"]');
    await page.waitForFunction(() => document.querySelector(".report-table")?.textContent.includes("Mawar uji buket"));
    await page.click('[data-stock="production"]');
    await page.waitForFunction(() => document.querySelector(".report-table")?.textContent.includes("Selesai dirangkai"));
    assert.equal(await page.$eval(".report-row-link", (link) =>
      link.getBoundingClientRect().right <= link.closest(".report-sheet").getBoundingClientRect().right), true);
    await page.screenshot({ path: path.join(output, "production.png"), fullPage: true });
    await page.click('[data-tab="shipping"]');
    await page.waitForSelector(".report-table");
    await page.select("#report-period", "custom");
    await page.evaluate(() =>
    {
      document.getElementById("report-start").value = "2000-01-01";
      const end = document.getElementById("report-end");
      end.value = "2000-01-01";
      end.dispatchEvent(new Event("change", { bubbles: true }));
    });
    await page.waitForFunction(() => document.getElementById("report-root").textContent.includes("Tidak ada data yang cocok"));
    await page.click('[data-report-action="reset-period"]');
    await page.waitForSelector(".report-table");
    await page.setRequestInterception(true);
    const failReport = (request) => new URL(request.url()).searchParams.get("route") === "/api/staff/operational-report"
      ? request.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "REPORT_UNAVAILABLE", message: "Uji layanan tidak tersedia" } }) })
      : request.continue();
    page.on("request", failReport);
    await page.click('[data-report-action="reload"]');
    await page.waitForFunction(() => document.getElementById("report-root").textContent.includes("Laporan belum dapat dimuat"));
    assert.equal(await page.$(".report-table"), null);
    page.off("request", failReport);
    await page.setRequestInterception(false);
    await page.click('.report-state [data-report-action="reload"]');
    await page.waitForSelector(".report-table");
    const admin = await (await browser.createBrowserContext()).newPage();
    admin.on("pageerror", (error) => errors.push(error.message));
    await admin.goto(route("/pages/auth/staff-login.html"));
    await admin.waitForFunction(() => Boolean(window.RylvaBackend));
    const adminApi = (endpoint, body = null) => admin.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await adminApi("/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const adminCode = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await adminApi("/staff/auth/mfa", { method: "totp", code: adminCode, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
    await admin.goto(route("/pages/staff/operational-report.html?role=admin"));
    await admin.waitForSelector(".report-metrics");
    assert.equal((await adminApi("/api/staff/operational-report")).role, "ADMIN");
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed: true, errors }));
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
