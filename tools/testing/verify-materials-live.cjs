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
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const env = { ...environment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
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
  for (const logical of ["/pages/staff/production-materials.html", "/pages/auth/staff-login.html"])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
    { env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }, windowsHide: true, stdio: "ignore" });
  let browser;
  const errors = [];
  const output = path.join("storage/reports/foundation/materials", engine);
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
    browser = await runtime.launch({ headless: true, pipe: true });
    const api = (page, endpoint, body = null) => page.evaluate(async ({ endpoint, body }) =>
    {
      const client = window.RylvaBackend.channel("/staff/auth/config");
      return client.request(endpoint, body);
    }, { endpoint, body });
    async function login(role)
    {
      const context = await browser.createBrowserContext();
      const page = await context.newPage();
      page.on("pageerror", (error) => errors.push(error.message));
      await page.setViewport({ width: 1440, height: 900 });
      await page.goto(route("/pages/auth/staff-login.html"));
      await page.waitForFunction(() => Boolean(window.RylvaBackend));
      await api(page, "/staff/auth/login", { email: `${role}@auth.example.test`, password: fixture.password, captchaToken: "local-fixture-staff-login" });
      const code = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
      assert.equal((await api(page, "/staff/auth/mfa", { method: "totp", code, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
      return page;
    }
    async function fill(page, values)
    {
      await page.evaluate((values) =>
      {
        for (const [name, value] of Object.entries(values))
        {
          const field = document.getElementById("material-" + name);
          if (!field)
          {
            throw new Error("Missing field " + name);
          }
          field.value = String(value);
          field.dispatchEvent(new Event("input", { bubbles: true }));
          if (field.tagName === "SELECT")
          {
            field.dispatchEvent(new Event("change", { bubbles: true }));
          }
        }
      }, values);
    }
    async function confirm(page)
    {
      await page.waitForSelector('#material-confirm[open]');
      await page.click('#material-confirm-submit');
    }
    const owner = await login("superadmin");
    await owner.goto(route("/pages/staff/production-materials.html"));
    await owner.waitForSelector("#material-search", { visible: true });
    assert.equal((await api(owner, "/api/staff/materials")).materials.length, 0);
    assert.equal(await owner.$eval(".product-preview-controls", (node) => node.hidden), true);
    await owner.click('[data-material-action="new"]');
    await owner.waitForSelector("#material-name");
    await fill(owner, { name: "Mawar Browser", code: "BHN-BROWSER", minimum: 6, cost: 4500, shelfLife: 7, storage: "Simpan dalam tempat dingin dan bersih." });
    await owner.click('#material-save');
    await owner.waitForSelector('[data-material-action="edit"]', { visible: true });
    let data = await api(owner, "/api/staff/materials");
    const id = data.materials[0].id;
    assert.equal(data.materials[0].cost, 4500);
    assert.equal(data.materials[0].batchTracked, true);
    await owner.click('.product-detail-actions [data-material-action="receipt"]');
    await owner.waitForSelector('#material-batchId');
    const expiry = new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10);
    await fill(owner, { batchId: "BHN-LOT-1", expires: expiry, quantity: 5, reference: "DOK-BROWSER", reason: "Penerimaan bahan melalui antarmuka" });
    await owner.click('#material-save:not(:disabled)');
    await confirm(owner);
    await owner.waitForFunction(() => document.getElementById("material-feedback")?.textContent.includes("Pencatatan tersimpan"));
    data = await api(owner, "/api/staff/materials");
    const locationId = String(data.locations[0].id);
    assert.equal(data.materials[0].balances[locationId].balance, 500);
    const admin = await login("admin");
    await admin.goto(route(`/pages/staff/production-materials.html?material=${id}&tab=batches&location=${locationId}`));
    await admin.waitForSelector('[data-material-action="adjustment"]', { visible: true });
    await admin.click('[data-material-action="adjustment"]');
    await admin.waitForSelector('#material-batchId');
    await fill(admin, { batchId: "BHN-LOT-1", quantity: 25, reference: "OPNAME-BROWSER", reason: "Pengajuan stok dari Admin" });
    await admin.click('#material-save:not(:disabled)');
    await confirm(admin);
    await admin.waitForFunction(() => document.getElementById("material-feedback")?.textContent.includes("Pengajuan dicatat"));
    assert.equal((await api(owner, "/api/staff/materials")).materials[0].balances[locationId].balance, 500);
    await owner.goto(route(`/pages/staff/production-materials.html?workspace=approvals&location=${locationId}`));
    await owner.waitForSelector('[data-material-action="review"]', { visible: true });
    await owner.click('[data-material-action="review"]');
    await owner.waitForSelector('#material-currentPassword');
    await fill(owner, { reason: "SuperAdmin memeriksa stok fisik", currentPassword: fixture.password });
    await owner.click('#material-save');
    await confirm(owner);
    await owner.waitForFunction(() => document.getElementById("material-feedback")?.textContent.includes("Keputusan tersimpan"));
    data = await api(owner, "/api/staff/materials");
    assert.equal(data.materials[0].balances[locationId].balance, 3000);
    assert.equal(data.approvals[0].status, "approved");
    await owner.goto(route(`/pages/staff/production-materials.html?location=${locationId}`));
    await owner.waitForSelector('#material-search');
    for (const width of [390, 1440])
    {
      await owner.setViewport({ width, height: 900 });
      assert.ok(await owner.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      await owner.screenshot({ path: path.join(output, `materials-${width}.png`), fullPage: true });
    }
    await owner.click('[data-material-action="workspace"][data-workspace="movements"]');
    await owner.waitForFunction(() => document.querySelector("#material-view")?.textContent.includes("OPNAME-BROWSER"));
    assert.equal(errors.length, 0, errors.join("; "));
    console.log("Live materials: authenticated CRUD, actual batch receipt, P-23 approval, history and responsive layout verified via query routing.");
  }
  finally
  {
    await browser?.close();
    server.kill();
  }
}

verify().catch((error) =>
{
  console.error(error.stack);
  process.exitCode = 1;
});
