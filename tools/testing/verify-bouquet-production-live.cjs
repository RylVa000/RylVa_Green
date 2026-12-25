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
  runPhp("tests/integration/bouquet-production.php", ["--seed"], { RYLVA_AUTH_FIXTURE_FILE: fixtureFile });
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
      const raw = fs.readFileSync(source, "utf8");
      fs.writeFileSync(target, entry.name === "konva.min.js" ? raw : adaptJavaScript(raw));
    }
  }
  for (const logical of ["/pages/staff/products.html", "/pages/staff/bouquet-production.html", "/pages/auth/staff-login.html",
    "/pages/customer/bouquet-customizer.html", "/pages/auth/customer-login.html", "/pages/public/catalog.html",
    "/pages/public/product-detail.html", "/pages/customer/cart.html", "/pages/customer/checkout.html", "/pages/public/home.html",
    "/pages/staff/orders-queue.html"])
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
    { env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }, windowsHide: true, stdio: "ignore" });
  let browser;
  const errors = [];
  const output = path.join("storage/reports/foundation/bouquet-production", engine);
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
    await owner.goto(route("/pages/staff/products.html"));
    await owner.waitForSelector("#product-search");
    await owner.click('[data-product-live="add"]');
    await owner.waitForSelector("#product-type");
    assert.equal(await owner.$eval("#product-type", (select) => [...select.options].find((option) => option.value === "customBouquet")?.textContent), "Buket Kustom");
    await owner.select("#product-type", "customBouquet");
    assert.equal(await owner.$eval('#edit-variants select[id$="-unit"]', (select) => select.value), "buket");
    assert.equal(await owner.$('[data-action="add-variant"]'), null);
    const catalog = await api(owner, "/api/staff/products");
    const category = catalog.metadata.categories.find((item) => item.name === "Buket Uji");
    assert.ok(category);
    await owner.evaluate((categoryId) =>
    {
      const values = { name: "Buket R2 Browser", description: "Produk buket khusus dari formulir UAT.",
        skuName: "BUKETR2", status: "inactive", price: 20000, weight: 250, length: 20, width: 15, height: 15 };
      for (const [key, value] of Object.entries(values))
      {
        const field = ["price", "weight", "length", "width", "height"].includes(key) ? productDraft.variants[0].id + "-" + key : key;
        const control = document.getElementById("product-" + field);
        control.value = String(value);
        control.dispatchEvent(new Event("input", { bubbles: true }));
      }
      document.getElementById("product-category-" + categoryId).click();
    }, category.id);
    const photo = await owner.$("#product-photo-files");
    await photo.uploadFile(path.resolve("public/assets/images/products/bouquet.jpg"));
    await owner.waitForSelector(".product-photo-grid img");
    await owner.waitForSelector("#save-product:not(:disabled)");
    await owner.screenshot({ path: path.join(output, "product-type-r2.png"), fullPage: true });
    await owner.click("#save-product");
    await owner.waitForSelector('[data-product-live="edit"]');
    const productId = await owner.evaluate(() => new URL(location.href).searchParams.get("product"));
    const product = (await api(owner, "/api/staff/products?id=" + productId)).item;
    assert.equal(product.type, "BUKET_KUSTOM");
    assert.equal(product.unit, "BUKET");
    assert.equal(product.hasVariants, false);
    assert.equal(product.active, false);
    await owner.click('[data-product-live="edit"]');
    await owner.waitForSelector("#product-type");
    assert.equal(await owner.$eval("#product-type", (select) => select.value), "customBouquet");
    // The new product can be selected immediately in the real recipe editor.
    await owner.goto(route("/pages/staff/bouquet-production.html"));
    await owner.waitForSelector("#bouquet-search", { visible: true });
    const result = await api(owner, "/api/staff/bouquets");
    assert.equal(result.recipes.length, 1);
    assert.equal(result.jobs.length, 1);
    assert.equal(result.jobs[0].status, "complete");
    assert.equal(await owner.$eval(".product-preview-controls", (node) => node.hidden), true);
    assert.match(await owner.$eval("#bouquet-view", (node) => node.textContent), /Buket Uji/);
    await owner.click('[data-bouquet-action="job"]');
    await owner.waitForFunction(() => document.getElementById("bouquet-view").textContent.includes("Kebutuhan bahan"));
    await owner.screenshot({ path: path.join(output, "job.png"), fullPage: true });
    const completedOrder = result.jobs[0].orderId;
    await owner.click('a[href*="order="]');
    await owner.waitForSelector("#open-bouquet-production", { visible: true });
    assert.equal(await owner.$eval("#detail-order-id", (node) => node.textContent), completedOrder);
    assert.match(await owner.$eval("#open-bouquet-production", (node) => node.textContent), /Lihat hasil produksi/);
    assert.equal(await owner.$eval("#handoff-order", (button) => button.hidden), false);
    // Exercise the booking form's validation without requesting a real courier.
    const originalFlags = await owner.evaluate(() =>
    {
      const flags = { biteshipBookingAvailable: liveDetail.biteshipBookingAvailable, perishable: liveDetail.perishable };
      liveDetail.biteshipBookingAvailable = true;
      liveDetail.perishable = true;
      return flags;
    });
    await owner.click("#handoff-order");
    await owner.waitForSelector("#order-fulfillment-dialog[open]");
    const checkbox = '#order-fulfillment-dialog input[name="bookWithBiteship"]';
    await owner.click(checkbox);
    await owner.click('#order-fulfillment-dialog button[type="submit"]');
    assert.match(await owner.$eval("#order-fulfillment-error", (node) => node.textContent), /nomor HP gudang/i);
    assert.match(await owner.$eval("#order-fulfillment-error", (node) => node.textContent), /Unggah foto bukti/);
    assert.equal(await owner.$eval(checkbox, (node) => getComputedStyle(node.parentElement).gridTemplateColumns.split(" ").length), 2);
    await owner.screenshot({ path: path.join(output, "booking-validation.png") });
    await owner.click("[data-fulfillment-cancel]");
    await owner.evaluate((flags) => Object.assign(liveDetail, flags), originalFlags);
    const productionLink = await owner.$eval("#open-bouquet-production", (node) => node.href);
    assert.equal(new URL(productionLink).searchParams.get("job"), result.jobs[0].id);
    await owner.screenshot({ path: path.join(output, "order-production-link.png"), fullPage: true });
    await Promise.all([owner.waitForNavigation(), owner.click("#open-bouquet-production")]);
    await owner.waitForFunction(() => document.getElementById("bouquet-view").textContent.includes("Kebutuhan bahan"));
    assert.equal(await owner.evaluate(() => new URL(location.href).searchParams.get("job")), result.jobs[0].id);
    await owner.click('[data-bouquet-action="back"]');
    await owner.click('[data-bouquet-action="workspace"][data-workspace="configuration"]');
    await owner.waitForSelector('[data-bouquet-action="new-recipe"]');
    await owner.click('[data-bouquet-action="new-recipe"]');
    await owner.waitForSelector("#bouquet-product");
    assert.match(await owner.$eval("#bouquet-product", (node) => node.textContent), /Buket R2 Browser/);
    await owner.screenshot({ path: path.join(output, "recipe.png"), fullPage: true });
    await owner.select("#bouquet-product", productId);
    const setFields = (values) => owner.evaluate((fields) =>
    {
      for (const [id, value] of Object.entries(fields))
      {
        const field = document.getElementById(id);
        field.value = String(value);
        field.dispatchEvent(new Event("input", { bubbles: true }));
      }
    }, values);
    await setFields({ "bouquet-name": "Buket R2 Browser", "bouquet-code": "RESEP-R2-BROWSER",
      "bouquet-price": 20000 });
    await owner.select("#bouquet-active", "true");
    await owner.$eval('[data-bouquet-action="add-ingredient"][data-key="base"]', (button) => button.click());
    const material = result.materials.find((entry) => entry.name.includes("Mawar"));
    await owner.select("#base-material-0", material.id);
    await owner.$eval('[data-bouquet-action="add-group"]', (button) => button.click());
    const groupId = await owner.$eval('[data-bouquet-action="add-option"]', (control) => control.dataset.id);
    await setFields({ [groupId + "-name"]: "Bunga utama" });
    await owner.$eval('[data-bouquet-action="add-option"]', (button) => button.click());
    await owner.waitForSelector('[data-option-id]');
    const optionId = await owner.$eval('[data-option-id]', (control) => control.dataset.optionId);
    await setFields({
      [optionId + "-name"]: "Mawar tambahan R2",
      [optionId + "-price"]: 10000,
      [optionId + "-pack"]: "Paket 5 tangkai",
      [optionId + "-max"]: 3,
      [optionId + "-visualColor"]: "#B8293D"
    });
    await owner.select('select[id="' + optionId + '-visualType"]', "flower-rose");
    await owner.$eval('[data-bouquet-action="add-ingredient"][data-key="' + optionId + '"]', (button) => button.click());
    await owner.select('select[id="' + optionId + '-material-0"]', material.id);
    await setFields({ "bouquet-change-reason": "Resep pengujian R2 melalui antarmuka" });
    await owner.$eval('#bouquet-editor-form button[type="submit"]', (button) => button.click());
    await owner.waitForSelector('[data-bouquet-action="edit-recipe"]');
    const newRecipe = (await api(owner, "/api/staff/bouquets")).recipes.find((entry) => entry.productId === productId);
    assert.equal(newRecipe.active, true);
    assert.equal(newRecipe.base[0].units, 100);
    assert.equal(newRecipe.groups[0].options[0].pack, "Paket 5 tangkai");
    assert.equal(newRecipe.groups[0].options[0].max, 3);
    assert.equal(newRecipe.groups[0].options[0].visualType, "flower-rose");
    assert.equal(newRecipe.groups[0].options[0].visualColor, "#B8293D");
    await owner.goto(route("/pages/staff/products.html?product=" + productId));
    await owner.waitForSelector('[data-product-live="edit"]');
    await owner.click('[data-product-live="edit"]');
    await owner.waitForSelector("#product-status");
    await owner.evaluate(() =>
    {
      const status = document.getElementById("product-status");
      status.value = "active";
      status.dispatchEvent(new Event("input", { bubbles: true }));
      const reason = document.getElementById("product-editReason");
      reason.value = "Aktifkan produk setelah resep disiapkan";
      reason.dispatchEvent(new Event("input", { bubbles: true }));
    });
    await owner.click("#save-product");
    await owner.waitForSelector('[data-product-live="edit"]');
    const activated = (await api(owner, "/api/staff/products?id=" + productId)).item;
    assert.equal(activated.active, true);
    assert.equal(activated.type, "BUKET_KUSTOM");

    // Uji mode tamu pada halaman Buket Kustom (Konva.js + harga real-time + pemulihan draft setelah login)
    const guestContext = await browser.createBrowserContext();
    const guestPage = await guestContext.newPage();
    guestPage.on("pageerror", (error) => errors.push("guest:" + error.message));
    await guestPage.setViewport({ width: 1440, height: 900 });
    await guestPage.goto(route("/pages/customer/bouquet-customizer.html?product=" + productId));
    await guestPage.waitForSelector('#bouquet-stage [data-renderer="konva-bouquet"] canvas', { visible: true });
    assert.match(await guestPage.$eval("#bouquet-submit", (node) => node.textContent), /Masuk & Tambah ke Keranjang/);
    await guestPage.click('[data-bq-option="' + optionId + '"]');
    await guestPage.evaluate(() =>
    {
      const msg = document.getElementById("bouquet-message");
      const sender = document.getElementById("bouquet-sender");
      msg.value = "Selamat Ulang Tahun!";
      msg.dispatchEvent(new Event("input", { bubbles: true }));
      sender.value = "Berryl Tamu";
      sender.dispatchEvent(new Event("input", { bubbles: true }));
    });
    await guestPage.waitForFunction(() => !document.getElementById("bouquet-submit").disabled);
    // Uji tombol Perbesar merender PNG dari kanvas Konva.js
    await guestPage.click('[data-bq-action="zoom"]');
    await guestPage.waitForSelector(".bq-zoom-image");
    const zoomSrc = await guestPage.$eval(".bq-zoom-image", (img) => img.getAttribute("src") || "");
    assert.match(zoomSrc, /^data:image\/png;base64,/);
    await guestPage.click('#home-dialog [data-home-close]');
    await guestPage.screenshot({ path: path.join(output, "guest-konva.png"), fullPage: true });
    await Promise.all([guestPage.waitForNavigation(), guestPage.click("#bouquet-submit")]);
    const loginUrlAfterGuest = await guestPage.evaluate(() => location.href);
    assert.match(loginUrlAfterGuest, /customer-login\.html/);
    const returnToAfterGuest = await guestPage.evaluate(() => new URL(location.href).searchParams.get("returnTo") || "");
    assert.match(returnToAfterGuest, /recovery=[a-f0-9-]{36}/);
    const guestLoginRes = await guestPage.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    assert.equal(guestLoginRes.outcome, "authenticated");
    await guestPage.goto(route(returnToAfterGuest));
    await guestPage.waitForSelector('#bouquet-stage [data-renderer="konva-bouquet"] canvas');
    assert.equal(await guestPage.$eval("#bouquet-message", (node) => node.value), "Selamat Ulang Tahun!");
    assert.equal(await guestPage.$eval("#bouquet-sender", (node) => node.value), "Berryl Tamu");
    assert.match(await guestPage.$eval("#bouquet-submit", (node) => node.textContent), /Tambah ke Keranjang/);
    // Uji responsif seluler (390x844) pada kanvas Konva.js tanpa overflow horizontal
    await guestPage.setViewport({ width: 390, height: 844 });
    await new Promise((resolve) => setTimeout(resolve, 180));
    const mobileOverflow = await guestPage.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert.ok(mobileOverflow <= 1, "Horizontal overflow on 390px mobile bouquet studio: " + mobileOverflow);
    await guestPage.screenshot({ path: path.join(output, "mobile-konva.png"), fullPage: true });
    await guestContext.close();

    const customerContext = await browser.createBrowserContext();
    const customer = await customerContext.newPage();
    customer.on("pageerror", (error) => errors.push(error.message));
    await customer.setViewport({ width: 1440, height: 900 });
    await customer.goto(route("/pages/auth/customer-login.html"));
    await customer.waitForFunction(() => Boolean(window.RylvaBackend));
    const authenticated = await customer.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    assert.equal(authenticated.outcome, "authenticated");
    const publicProduct = await customer.evaluate((slug) => window.RylvaBackend.request("/api/catalog/product?slug=" + encodeURIComponent(slug)), activated.slug);
    assert.equal(publicProduct.product.customBouquet, true);
    assert.equal(publicProduct.product.customizationAvailable, true);
    assert.equal(publicProduct.product.stockLabel, "Dibuat sesuai pesanan");
    assert.equal(publicProduct.product.price, 20000);
    await customer.goto(route("/pages/public/catalog.html?q=Buket R2 Browser"));
    await customer.waitForSelector('[data-product-id="' + productId + '"]');
    const cardText = await customer.$eval('[data-product-id="' + productId + '"]', (card) => card.textContent);
    assert.match(cardText, /Dibuat sesuai pesanan/);
    assert.doesNotMatch(cardText, /Stok habis/);
    await customer.click('[data-product-id="' + productId + '"] [data-home-detail]');
    await customer.waitForSelector("#product-racik", { visible: true });
    assert.match(await customer.$eval("#product-racik", (link) => link.href), new RegExp("product=" + productId + "(?:&|$)"));
    assert.equal(await customer.$("#product-add"), null);
    assert.doesNotMatch(await customer.$eval("#product-content", (node) => node.textContent), /Stok habis|belum bisa ditambahkan/);
    assert.equal(await customer.$eval("#product-racik", (link) =>
      getComputedStyle(link).color === getComputedStyle(link).backgroundColor), false);
    await customer.waitForFunction(() => document.getElementById("product-main-image")?.complete === true);
    await customer.screenshot({ path: path.join(output, "product-detail-r3.png"), fullPage: true });
    await customer.click("#product-racik");
    await customer.waitForSelector('#bouquet-submit');
    await customer.waitForSelector('#bouquet-stage [data-renderer="konva-bouquet"] canvas');
    assert.equal(await customer.$eval("#live-bouquet-recipe", (select) => select.value), newRecipe.id);
    assert.match(await customer.$eval(".bq-base-materials", (section) => section.textContent), /Mawar uji buket/);
    await customer.click('[data-bq-option="' + optionId + '"]');
    // Uji stepper multi-paket (+1 -> 2 paket, lalu -1 -> 1 paket)
    await customer.waitForSelector('[data-bq-option-step="' + optionId + '"][data-step="1"]');
    await customer.click('[data-bq-option-step="' + optionId + '"][data-step="1"]');
    await customer.waitForFunction((id) =>
      document.querySelector('[data-bq-option-step="' + id + '"][data-step="-1"]')?.nextElementSibling?.textContent?.trim() === "2", {}, optionId);
    await customer.click('[data-bq-option-step="' + optionId + '"][data-step="-1"]');
    await customer.click('[data-bq-action="more-bouquets"]');
    await customer.waitForFunction(() => !document.getElementById("bouquet-submit").disabled);
    await customer.screenshot({ path: path.join(output, "customizer.png"), fullPage: true });
    await customer.click('#bouquet-submit');
    await customer.waitForFunction(() => document.getElementById("bouquet-submit").textContent.includes("Tersimpan"));
    const cart = await customer.evaluate(() => window.RylvaBackend.request("/api/cart"));
    const bouquet = cart.items.find((item) => item.configurationDraft?.selections[optionId] === 1);
    assert.ok(bouquet);
    assert.equal(bouquet.quantity, 2);
    assert.equal(bouquet.price, 30000);
    assert.equal(bouquet.basePrice, 30000);
    assert.equal(bouquet.configurationBasePrice, 20000);
    await customer.goto(route("/pages/public/catalog.html?q=Alat Uji Keranjang"));
    await customer.waitForSelector('[data-home-add="alat-uji-keranjang"]:not([disabled])');
    await customer.click('[data-home-add="alat-uji-keranjang"]');
    await customer.waitForFunction(() => document.body.textContent.includes("Alat Uji Keranjang ditambahkan ke keranjang"));
    const ordinary = (await customer.evaluate(() => window.RylvaBackend.request("/api/cart"))).items.find((item) => item.sku === "QUICK-UJI-1");
    assert.ok(ordinary?.variantId);
    await customer.goto(route("/pages/public/home.html"));
    await customer.waitForSelector('[data-home-add="alat-uji-keranjang"]:not([disabled])');
    await customer.click('[data-home-add="alat-uji-keranjang"]');
    await customer.waitForFunction(() => document.body.textContent.includes("Alat Uji Keranjang ditambahkan ke keranjang"));
    await customer.goto(route("/pages/public/catalog.html?q=Alat Uji Keranjang"));
    await customer.waitForSelector('header [data-storefront-page="Keranjang"]', { visible: true });
    await customer.click('header [data-storefront-page="Keranjang"]');
    await customer.waitForSelector('[data-header-bouquet-edit="' + bouquet.lineId + '"]');
    await customer.hover('[data-header-bouquet-edit="' + bouquet.lineId + '"]');
    await customer.click('[data-header-bouquet-edit="' + bouquet.lineId + '"]');
    await customer.waitForFunction(() => document.getElementById("bouquet-submit")?.textContent.includes("Simpan perubahan"));
    assert.equal(await customer.evaluate(() => new URL(location.href).searchParams.get("edit")), bouquet.lineId);
    await customer.goto(route("/pages/customer/cart.html"));
    await customer.waitForSelector('[data-cart-select="' + bouquet.lineId + '"]');
    assert.doesNotMatch(await customer.$eval("body", (body) => body.textContent), /Harga belum tersedia|Informasi produk perlu diperiksa/);
    const selected = await customer.$eval('[data-cart-select="' + bouquet.lineId + '"]', (box) => box.checked);
    if (!selected)
    {
      await customer.click('[data-cart-select="' + bouquet.lineId + '"]');
    }
    await customer.waitForSelector("#cart-checkout:not([disabled])");
    await customer.screenshot({ path: path.join(output, "cart-r4.png"), fullPage: true });
    await customer.click("#cart-checkout");
    await customer.waitForSelector("#checkout-submit", { visible: true });
    assert.match(await customer.$eval("#checkout-root", (node) => node.textContent), /Buket R2 Browser/);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed: true, jobs: result.jobs.length, recipes: result.recipes.length, errors }));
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
