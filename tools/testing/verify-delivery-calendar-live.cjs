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
  console.log(runPhp("tests/integration/bouquet-production.php", ["--seed"], env));
  console.log(runPhp("tests/integration/delivery-calendar.php", ["--browser"], env));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const data = JSON.parse(fs.readFileSync(path.join(fixture.directory, "delivery-calendar-fixture.json"), "utf8"));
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
      const version = entry.name.replace(/\.js$/, ".v20261220-kalender.js");
      const packaged = path.join("storage/reports/uat-kalender/rylva-uat-kalender-20261220/payload",
        path.dirname(path.relative("public", source)), version);
      const usePackage = process.argv.includes("--package") && fs.existsSync(packaged);
      fs.writeFileSync(target, usePackage ? fs.readFileSync(packaged, "utf8") : adaptJavaScript(fs.readFileSync(source, "utf8")));
    }
  }
  for (const logical of ["/pages/auth/staff-login.html", "/pages/auth/customer-login.html", "/pages/staff/closure-calendar.html",
    "/pages/staff/orders-queue.html", "/pages/staff/bouquet-production.html", "/pages/customer/order-detail.html",
    "/pages/customer/cart.html", "/pages/customer/checkout.html"])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
    { env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true", RYLVA_CHECKOUT_PAYMENT_FIXTURE: "true" }, windowsHide: true, stdio: "ignore" });
  let browser;
  const errors = [];
  const output = path.join("storage/reports/foundation/delivery-calendar", engine);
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
    const staff = await (await browser.createBrowserContext()).newPage();
    staff.on("pageerror", (error) => errors.push(error.message));
    await staff.setViewport({ width: 1440, height: 900 });
    const api = (endpoint, body = null) => staff.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await staff.goto(route("/pages/auth/staff-login.html"));
    await staff.waitForFunction(() => Boolean(window.RylvaBackend));
    await api("/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    const code = runPhp("tests/fixtures/auth-control.php", ["totp"], env);
    assert.equal((await api("/staff/auth/mfa", { method: "totp", code, captchaToken: "local-fixture-staff-mfa" })).outcome, "authenticated");
    const setField = (id, value) => staff.$eval("#" + id, (control, value) =>
    {
      control.value = String(value);
      control.dispatchEvent(new Event("input", { bubbles: true }));
      control.dispatchEvent(new Event("change", { bubbles: true }));
    }, value);
    await staff.goto(route("/pages/staff/orders-queue.html?order=" + data.order));
    await staff.waitForSelector("#open-delivery-calendar", { visible: true });
    assert.equal(await staff.$eval("#handoff-order", (node) => node.hidden), true);
    await Promise.all([staff.waitForNavigation(), staff.click("#open-delivery-calendar")]);
    await staff.waitForSelector("#closure-dialog[open]");
    assert.equal(await staff.$eval(".product-preview-controls", (node) => node.hidden), true);
    assert.deepEqual(await staff.$$eval("#closure-form-channel option", (options) => options.map((option) => option.value)),
      ["", "Email", "Telepon", "WhatsApp", "Tatap muka"]);
    await setField("closure-form-date", data.newDate);
    await staff.select("#closure-form-slot", "PAGI");
    await staff.select("#closure-form-channel", "WhatsApp");
    await setField("closure-form-reason", "Pelanggan menyetujui penjadwalan ulang melalui browser uji");
    await staff.click("#closure-form-ack");
    assert.equal(await staff.$eval("#closure-form-ack", (checkbox) => checkbox.checked), true);
    await staff.screenshot({ path: path.join(output, "reschedule.png"), fullPage: true });
    await staff.click("#closure-submit");
    await staff.waitForFunction(() => document.getElementById("closure-feedback").textContent.includes("Jadwal pesanan diperbarui"));
    const detail = await api("/api/staff/orders/detail?order=" + data.order);
    assert.equal(detail.deliveryDay, data.newDate);
    assert.equal(detail.scheduleClosed, false);
    assert.equal(detail.production.completed, 0);
    await staff.waitForSelector("#closure-date-detail");
    await staff.screenshot({ path: path.join(output, "calendar.png"), fullPage: true });
    await staff.click('[data-closure-action="view"][data-view="slots"]');
    await staff.waitForSelector('[data-closure-action="capacity"][data-code="PAGI"]');
    await setField("closure-slot-date", data.newDate);
    await staff.waitForSelector('[data-closure-action="capacity"][data-code="PAGI"]');
    await staff.click('[data-closure-action="capacity"][data-code="PAGI"]');
    assert.equal(await staff.$eval("#closure-form-capacity-scope", (input) => input.value), "date");
    await setField("closure-form-capacity", 2);
    await setField("closure-form-reason", "Tambahkan kuota slot untuk pengujian");
    await staff.click("#closure-submit");
    await staff.waitForFunction(() => document.getElementById("closure-feedback").textContent.includes("Kapasitas slot berhasil"));
    const schedule = await api("/api/staff/calendar?month=" + data.newDate.slice(0, 7));
    assert.equal(schedule.slots.find((slot) => slot.code === "PAGI").capacity, 1);
    assert.equal(schedule.capacityOverrides[data.newDate].PAGI, 2);
    await staff.screenshot({ path: path.join(output, "capacity.png"), fullPage: true });
    const nextDate = new Date(Date.parse(data.newDate + "T12:00:00Z") + 86400000).toISOString().slice(0, 10);
    await staff.click("#closure-add");
    await setField("closure-form-date", nextDate);
    await setField("closure-form-reason", "Penutupan uji antarmuka");
    await staff.waitForSelector("#closure-submit:not([disabled])");
    await staff.click("#closure-submit");
    await staff.waitForSelector('[data-closure-action="edit"][data-date="' + nextDate + '"]');
    await staff.click('[data-closure-action="edit"][data-date="' + nextDate + '"]');
    await setField("closure-form-reason", "Perubahan alasan penutupan uji");
    await staff.waitForSelector("#closure-submit:not([disabled])");
    await staff.click("#closure-submit");
    await staff.waitForFunction(() => document.getElementById("closure-date-detail")?.textContent.includes("Perubahan alasan penutupan uji"));
    await staff.click('[data-closure-action="reopen"][data-date="' + nextDate + '"]');
    await setField("closure-form-reason", "Tanggal dibuka kembali melalui uji");
    await staff.waitForSelector("#closure-submit:not([disabled])");
    await staff.click("#closure-submit");
    await staff.waitForSelector('[data-closure-action="add"][data-date="' + nextDate + '"]');
    await staff.click('[data-closure-action="view"][data-view="history"]');
    await staff.waitForFunction(() => document.getElementById("closure-view").textContent.includes("Tanggal dibuka kembali"));
    await staff.screenshot({ path: path.join(output, "history.png"), fullPage: true });

    const customer = await (await browser.createBrowserContext()).newPage();
    customer.on("pageerror", (error) => errors.push(error.message));
    await customer.setViewport({ width: 1440, height: 900 });
    await customer.goto(route("/pages/auth/customer-login.html"));
    await customer.waitForFunction(() => Boolean(window.RylvaBackend));
    const authenticated = await customer.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    assert.equal(authenticated.outcome, "authenticated");
    await customer.goto(route("/pages/customer/cart.html"));
    await customer.waitForSelector("#cart-checkout:not([disabled])");
    await customer.click("#cart-checkout");
    await customer.waitForSelector("#checkout-date", { visible: true });
    await customer.click("#checkout-date");
    await customer.waitForSelector(".checkout-date-dialog[open]");
    const closedDay = '[data-checkout-action="select-date"][data-date="' + data.date + '"]';
    for (let attempt = 0; attempt < 3 && !await customer.$(closedDay); attempt++)
    {
      const firstDay = await customer.$eval("[data-checkout-action='select-date']", (button) => button.dataset.date);
      await customer.click('[data-checkout-action="calendar-' + (data.date > firstDay ? "next" : "previous") + '"]');
    }
    assert.equal(await customer.$eval(closedDay, (button) => button.disabled && button.title === "Toko tutup"), true);
    assert.equal(await customer.$eval("#checkout-date", (button) => button.textContent.includes("Pilih tanggal")), true);
    await customer.screenshot({ path: path.join(output, "checkout-closed.png"), fullPage: true });
    await customer.click('[data-checkout-action="select-date"]:not([disabled])');
    await customer.waitForSelector("#checkout-slot:not([disabled])");
    assert.equal(await customer.$eval("#checkout-submit", (button) => button.disabled), true);
    await customer.click('[data-checkout-action="methods"]');
    await customer.waitForSelector(".checkout-payment-dialog[open]");
    assert.equal(await customer.$$eval('[data-payment-category="va"] .checkout-payment-logos img', (images) => images.length), 6);
    assert.equal(await customer.$$eval('[data-payment-category="wallet"] .checkout-payment-logos img', (images) => images.length), 4);
    await customer.waitForFunction(() => [...document.querySelectorAll('.checkout-payment-logos img')].every((image) => image.complete && image.naturalWidth > 0));
    assert.equal(await customer.$eval('[data-payment-category="card"] img', (image) => image.naturalWidth > 0), true);
    await customer.screenshot({ path: path.join(output, "checkout-payment-methods.png") });
    await customer.click('#payment-category-wallet');
    await customer.click('input[data-provider-id="dana"]');
    await customer.click('[data-checkout-action="use-choice"]');
    assert.match(await customer.$eval('#payment-wallet', (input) => input.closest('label').textContent), /DANA/);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed: true, errors }));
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
