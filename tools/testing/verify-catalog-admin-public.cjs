"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { createHash } = require("node:crypto");
const { runPhp, php, environment: phpEnvironment } = require("./catalog-test-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const realSandbox = process.argv.includes("--live-sandbox");

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine, "--with-order-reader"]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { ...phpEnvironment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile, BACKEND_ENABLED: "true",
    DB_HOST: "127.0.0.1", DB_PORT: String(fixture.connection.port), DB_NAME: fixture.database,
    DB_USER: fixture.connection.user, DB_PASSWORD: fixture.connection.password, SHIPPING_TRACKING_ENABLED: "true" };
  const { catalogFile } = JSON.parse(runPhp("tests/integration/products.php", ["--seed"], environment));
  const seed = JSON.parse(fs.readFileSync(catalogFile, "utf8"));
  const origin = "http://127.0.0.1:" + await freePort();
  const output = path.join(root, "storage/reports/foundation/public-catalog", engine, realSandbox ? "live-sandbox" : "admin-public");
  fs.mkdirSync(output, { recursive: true });
  let server;
  let browser;
  let checkoutPage;
  const errors = [];
  const checkoutErrors = [];
  const checks = [];
  const check = (passed, label) =>
  {
    if (!passed)
    {
      throw new Error(label);
    }
    checks.push(label);
  };
  const checkPreview = (preview, showPurchaseBar = true) => preview.evaluate((showPurchaseBar) =>
  {
    const controls = [...document.querySelectorAll(
      "#product-postcode, #product-shipping button, #product-add, #product-buy, #product-quantity, [data-product-step]"
    )];
    return controls.length === 7 && controls.every((control) =>
    {
      const visible = control.getClientRects().length > 0;
      const shouldBeVisible = showPurchaseBar || !control.closest(".product-actions");
      return control.disabled && visible === shouldBeVisible;
    })
      && !document.getElementById("product-variant").disabled;
  }, showPurchaseBar);
  const stopServer = async () =>
  {
    server.kill();
    if (server.exitCode === null)
    {
      await new Promise((resolve) => server.once("exit", resolve));
    }
  };
  const startServer = async (enabled, overrides = {}) =>
  {
    server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tools/preview/catalog-review-router.php"],
    {
      cwd: root, windowsHide: true, stdio: "ignore",
      env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin,
        RYLVA_CHECKOUT_PAYMENT_FIXTURE: realSandbox ? "false" : "true", RYLVA_MIDTRANS_SANDBOX: realSandbox ? "true" : "false",
        RYLVA_AUTH_QUERY_MODE: "false", RYLVA_LOCAL_CATALOG_REVIEW: enabled ? "1" : "0", ...overrides }
    });
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        await fetch(origin + "/__local/catalog-admin", { signal: AbortSignal.timeout(1000) });
        return;
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    throw new Error("Local review server did not start.");
  };
  try
  {
    await startServer(false);
    check((await fetch(origin + "/__local/catalog-admin")).status === 404,
      "Local Admin entry is absent unless the dedicated development flag is enabled");
    await stopServer();
    await startServer(true);
    check((await fetch(origin + "/__local/catalog-admin", { headers: { "Sec-Fetch-Site": "cross-site" } })).status === 404,
      "Cross-site requests cannot use the local Admin entry");
    check((await fetch(origin + "/__local/catalog-admin", { method: "POST", headers: { Origin: "https://example.test" } })).status === 404,
      "Cross-origin POST cannot create a review session");
    check((await fetch(origin + "/api/staff/products")).status === 401,
      "Anonymous staff API access still requires authentication");
    browser = await runtime.launch({ headless: true, pipe: true });
    const page = await browser.newPage();
    page.setDefaultTimeout(20000);
    page.on("pageerror", (error) => errors.push(error.message));
    await page.setViewport({ width: 1440, height: 1000 });
    await page.goto(origin + "/__local/catalog-admin");
    await Promise.all([page.waitForNavigation({ waitUntil: "networkidle0" }), page.click('button[type="submit"]')]);
    await page.waitForSelector("#catalog-live-content #product-search");
    check(await page.$eval("html", (element) => element.dataset.backendEnabled === "true"),
      "The review link opens the PHP Admin rather than the in-memory prototype");
    const session = await page.evaluate(async () => (await fetch("/staff/auth/session")).json());
    check(session.isPreview === false && session.account.role === "SUPERADMIN",
      "The fixture completes the normal password and TOTP staff session");
    const fill = async (values) => page.evaluate((values) =>
    {
      for (const [key, value] of Object.entries(values))
      {
        const control = document.getElementById("product-" + key);
        if (!control)
        {
          throw new Error("Missing editor field: " + key);
        }
        control.value = String(value);
        control.dispatchEvent(new Event("input", { bubbles: true }));
      }
    }, values);
    const wibDate = (timestamp) => new Date(timestamp + 7 * 3600000).toISOString().slice(0, 10);
    await page.click('[data-product-live="add"]');
    await page.waitForSelector("#product-editor-form");
    check(await page.$$eval("#edit-basics [name]", (fields) => fields.map((field) => field.name).join("|"))
      === "name|type|brand|description", "The authenticated form uses the original four Information fields");
    check(await page.$$eval(".product-editor-nav a", (tab) => tab.map((link) => link.textContent).join("|"))
      === "Informasi|Kategori & atribut|Varian & harga|Foto|Penanganan", "The authenticated form preserves the approved tab order");
    const variant = await page.evaluate(() => productDraft.variants[0].id);
    await page.click("#save-product");
    const categoryError = '#product-editor-errors a[href="#product-category-search"]';
    const priceReadiness = `#product-readiness a[href="#product-${variant}-price"]`;
    await page.waitForSelector(categoryError, { visible: true });
    await page.click(categoryError);
    check(await page.evaluate(() => document.activeElement.id === "product-category-search"),
      "Saving an incomplete PHP product opens a validation link that focuses the missing category");
    await page.click(priceReadiness);
    check(await page.evaluate((id) => document.activeElement.id === `product-${id}-price`, variant),
      "The readiness checklist focuses the missing price because a new SKU can be generated");
    check(await page.$eval(`#product-${variant}-sku`, (field) => !field.required && field.value === ""),
      "A new product may leave the existing SKU field empty");
    await page.$eval("#product-category-" + seed.input.primaryCategory, (control) => control.click());
    await fill({ name: "Produk Admin ke Publik", description: "Produk disimpan melalui formulir PHP lokal.", status: "active",
      skuName: "Produk Admin", skuSuffix: "RG", shippingNote: "Dikemas dengan bubble wrap tebal.",
      [variant + "-name"]: "50ml",
      [variant + "-price"]: 10000, [variant + "-salePrice"]: 8000,
      [variant + "-saleStart"]: wibDate(Date.now() - 86400000), [variant + "-saleEnd"]: wibDate(Date.now() + 86400000),
      [variant + "-weight"]: 500, [variant + "-length"]: 20, [variant + "-width"]: 25, [variant + "-height"]: 30 });
    let gateRejectsPhoto = true;
    await page.setRequestInterception(true);
    page.on("request", (request) =>
    {
      if (gateRejectsPhoto && request.method() === "POST" && request.url().endsWith("/api/staff/products/upload"))
      {
        gateRejectsPhoto = false;
        request.respond({ status: 413, contentType: "text/html", body: "<h1>Payload Too Large</h1>" });
      }
      else
      {
        request.continue();
      }
    });
    await (await page.$("#product-photo-files")).uploadFile(seed.photoFile);
    await page.waitForFunction(() => document.getElementById("product-photo-error")?.textContent.includes("Batas ukuran unggahan hosting"));
    check(await page.evaluate(() => document.querySelector("#product-photo-error").closest("#edit-photos") !== null
      && document.getElementById("product-name").value === "Produk Admin ke Publik"),
    "A non-JSON hosting upload rejection is shown in the Photo tab and preserves the draft");
    await (await page.$("#product-photo-files")).uploadFile(seed.photoFile);
    await page.waitForSelector(".product-photo-grid img");
    check(await page.$eval("#product-photo-status", (element) => element.textContent === "1 foto berhasil diunggah."),
      "Retrying an accepted photo shows the thumbnail and a success status in the dialog");
    await page.waitForSelector("#save-product:not(:disabled)");
    const care = [
      ["Penyiraman", "water", "Periksa dahulu.\nSiram saat media mulai kering."],
      ["Cahaya", "sun", "Letakkan pada cahaya terang tidak langsung."]
    ];
    for (const [index, [title, icon, description]] of care.entries())
    {
      const add = await page.$('[data-action="add-care"]');
      await add.evaluate((node) => node.scrollIntoView({ block: "center" }));
      await add.click();
      await fill({ ["care-" + index + "-title"]: title, ["care-" + index + "-icon"]: icon, ["care-" + index + "-text"]: description });
    }
    const previewLink = await page.$(".product-draft-preview-link");
    await previewLink.evaluate((node) => node.scrollIntoView({ block: "center" }));
    const previewTarget = browser.waitForTarget((target) => target.url().includes("preview=staff-draft"));
    await previewLink.click();
    const preview = await (await previewTarget).page();
    await preview.waitForSelector("#product-title");
    check(await preview.$eval("#product-title", (element) => element.textContent === "Produk Admin ke Publik")
      && await checkPreview(preview)
      && await preview.$eval("#product-main-image", (element) => element.decode().then(() => element.naturalWidth > 0)),
      "The staff draft keeps shipping and purchase controls visible and read-only");
    check(await preview.$eval(".product-labels", (element) => !element.textContent.includes("Pot nursery"))
      && await preview.$eval(".product-packaging", (element) => element.textContent.includes("bubble wrap tebal")),
      "The staff draft preserves packaging notes without adding an unrelated nursery pot badge");
    const draftUrl = preview.url();
    await preview.reload({ waitUntil: "domcontentloaded" });
    await preview.waitForSelector("#product-title");
    await preview.close();
    await page.bringToFront();
    await page.click("#save-product");
    await page.waitForSelector('[data-product-live="edit"]');
    const productId = new URL(page.url()).searchParams.get("product");
    check(Boolean(productId), "Saving the form returns a persistent database product ID");
    const product = await page.evaluate(async (id) => (await (await fetch("/api/staff/products?id=" + id)).json()).item, productId);
    check(product.sku === "P" + productId.padStart(3, "0") + "-PRODUKTEST-PRODUKADMIN-50ML-RG",
      "Saving with the SKU blank uses the category code and the chosen short name and brand code");
    check(product.active && product.price === 10000 && product.salePrice === 8000 && product.stock.balance === 0 && product.width === 250,
      "The database preserves activation, regular price, discount and zero initial stock");
    const savedPreviewUrl = await page.$eval(".product-detail-actions a", (element) => element.href);
    const savedPreview = await browser.newPage();
    await savedPreview.setViewport({ width: 390, height: 850 });
    await savedPreview.goto(savedPreviewUrl);
    await savedPreview.waitForSelector("#product-title");
    check(new URL(savedPreviewUrl).searchParams.get("preview") === "staff-published"
      && await checkPreview(savedPreview, false)
      && await savedPreview.$eval(".product-actions", (bar) => getComputedStyle(bar).display === "none"
        && getComputedStyle(document.body).paddingBottom === "0px"),
    "The saved staff preview hides the mobile purchase bar and keeps the remaining controls read-only");
    await savedPreview.screenshot({ path: path.join(output, "staff-preview-390.png"), fullPage: true });
    await savedPreview.close();
    await page.bringToFront();
    const guestContext = await browser.createBrowserContext();
    const guest = await guestContext.newPage();
    guest.on("pageerror", (error) => errors.push(error.message));
    await guest.setViewport({ width: 390, height: 850 });
    await guest.goto(draftUrl);
    await guest.waitForSelector(".product-state");
    check(await guest.$("#product-title") === null, "The draft is unavailable from a separate unauthenticated browser profile");
    await guest.goto(origin + "/pages/public/catalog.html?q=" + encodeURIComponent(product.sku));
    await guest.waitForSelector('.home-product[data-product-id="' + productId + '"]');
    await guest.goto(origin + "/pages/public/product-detail.html?product=" + product.slug);
    await guest.waitForSelector(".product-care details:nth-of-type(2)");
    check(await guest.$eval("#product-shipping", (element) => getComputedStyle(element).display !== "none"
      && [...element.elements].every((control) => control.disabled))
      && await guest.$eval("#product-add", (element) => element.disabled && element.getBoundingClientRect().width > 0),
    "A product without stock keeps the existing purchase controls visible and prevents addition");
    const carePanel = await guest.$(".product-care");
    check(await carePanel.evaluate((panel, expected) =>
    {
      const sections = [...panel.querySelectorAll("details")];
      return sections.length === 2 && sections[0].open && !sections[1].open
        && sections.every((section, index) => section.querySelector("summary span").textContent === expected[index][0]
          && section.querySelector(".product-care-body p").textContent === expected[index][2]);
    }, care), "A separate browser profile sees the saved product and ordered care sections without an admin session");
    await guest.click(".product-care details:nth-of-type(2) summary");
    check(await guest.$eval(".product-care details:nth-of-type(2)", (section) => section.open),
      "The second care section opens independently in the public view");
    await carePanel.screenshot({ path: path.join(output, "care-390.png") });
    await guestContext.close();
    for (const name of ["catalog", "new-collection", "special-offers"])
    {
      await page.goto(origin + "/pages/public/" + name + ".html", { waitUntil: "networkidle0" });
      await page.waitForSelector('.home-product[data-product-id="' + productId + '"]');
      check(await page.$eval(".home-product", (element) => element.textContent.includes("Produk Admin ke Publik")
        && element.querySelector(".home-price").textContent.includes("8.000")
        && element.querySelector(".home-original-price").textContent.includes("10.000")
        && element.querySelector(".home-product-discount").textContent === "-20%"),
        "The saved product and its effective discount appear in " + name);
      check(!await page.$(".policy-banner"), "The " + name + " heading remains compact");
      await page.screenshot({ path: path.join(output, name + "-1440.png"), fullPage: true });
    }
    for (const width of [320, 390])
    {
      await page.setViewport({ width, height: 900 });
      check(await page.evaluate(() =>
      {
        const photo = document.querySelector(".home-product-picture").getBoundingClientRect();
        const stock = document.querySelector(".home-stock").getBoundingClientRect();
        const discount = document.querySelector(".home-product-discount").getBoundingClientRect();
        return document.documentElement.scrollWidth <= innerWidth + 1
          && Math.abs(stock.top - discount.top) <= 1 && stock.left >= discount.right
          && stock.bottom <= photo.bottom + 1 && stock.right <= photo.right + 1;
      }), "Stock and discount badges fit the photo without overlap at " + width);
      await page.screenshot({ path: path.join(output, "promo-" + width + ".png"), fullPage: true });
    }
    await page.goto(origin + "/pages/staff/products.html?product=" + productId);
    await page.waitForSelector('[data-product-live="edit"]');
    check(await page.$eval("#queue-main", (element) => element.textContent.includes("Produk Admin ke Publik")),
      "Saved product survives navigating back to the same Admin database");
    check(await page.evaluate(() =>
    {
      document.querySelector('[data-detail-tab="variants"]').click();
      return !document.querySelector('[data-product-live="stock-receipt"]').closest("section").hidden;
    }), "The SKU in Varian & harga offers the stock action before a location exists");
    await page.$eval('[data-detail-tab="stock"]', (tab) => tab.click());
    const receiptAction = '#product-detail-content section:not([hidden]) [data-product-live="stock-receipt"]';
    await page.click(receiptAction);
    await page.waitForSelector("#product-stock-form");
    await page.click('#product-stock-form [data-action="cancel-task"]');
    await page.waitForSelector(receiptAction);
    await page.click(receiptAction);
    await fill({ "task-quantity": 6 });
    await page.click("#save-movement");
    const referenceError = '#product-stock-form a[href="#product-task-reference"]';
    await page.waitForSelector(referenceError, { visible: true });
    await page.click(referenceError);
    check(await page.evaluate(() => document.activeElement.id === "product-task-reference"),
      "The receipt validates missing document details and focuses the corresponding field");
    await fill({ "task-reference": "PENERIMAAN-UJI-001", "task-reason": "Barang diterima di gudang pengujian" });
    await page.click("#save-movement");
    check(await page.$eval("#product-confirm[open]", (dialog) => dialog.textContent.includes("Gudang Pusat akan dibuat")),
      "Confirmation explains that the first stock location will be created");
    const stockRequest = page.waitForRequest((request) => request.url().endsWith("/api/staff/products/stock-receipt") && request.method() === "POST");
    await page.click("#product-confirm-submit");
    const sent = JSON.parse((await stockRequest).postData());
    await page.waitForSelector('[data-detail-tab="stock"][aria-current="page"]');
    check(await page.$eval("#catalog-live-feedback", (element) => element.textContent.includes("saldo diperbarui")),
      "A confirmed receipt returns to the stock tab with a success message");
    await page.$eval('[data-detail-tab="activity"]', (tab) => tab.click());
    check(await page.$$eval(".product-movement", (rows) => rows.filter((row) => row.textContent.includes("PENERIMAAN-UJI-001")).length === 1),
      "The stock receipt appears in the product activity log");
    const replay = await page.evaluate(async (body) => window.RylvaBackend.channel("/staff/auth/config")
      .request("/api/staff/products/stock-receipt", body), sent);
    const saved = await page.evaluate(async (id) => (await fetch("/api/staff/products?id=" + id)).json(), productId);
    check(sent.locationId === null && replay.replayed === true && saved.item.stock.balance === 6
      && saved.metadata.locations.length === 1 && saved.metadata.locations[0].name === "Gudang Pusat",
    "The first receipt creates one real location and retries leave the original receipt unchanged");
    const storefront = await fetch(origin + "/api/catalog/product?slug=" + product.slug).then((response) => response.json());
    check(storefront.product.variants[0].stock === 6, "The public API reads the updated stock without an Admin session");
    const cartProduct = await page.evaluate(async ({ input, attributeId, options, locationId }) =>
    {
      const client = window.RylvaBackend.channel("/staff/auth/config");
      const skuFields = Object.fromEntries(["unit", "weight", "length", "width", "height", "lowStock"].map((key) => [key, input[key]]));
      const variants = options.map((option, index) =>
      ({
        ...skuFields, name: index === 0 ? "100 ml" : "1 Liter", sku: index === 0 ? "CART-100ML" : "CART-1L",
        price: index === 0 ? 25000 : 99000, active: true,
        attributes: [{ attributeId, optionIds: [option.id] }]
      }));
      const definition = { ...input, sku: "CART-FIXTURE", name: "Produk Uji Keranjang", slug: "produk-uji-keranjang",
        hasVariants: true, variants };
      const { id } = await client.request("/api/staff/products/save", definition);
      const { item } = await client.request("/api/staff/products?id=" + id);
      for (const [index, variant] of item.variants.entries())
      {
        await client.request("/api/staff/products/stock-receipt",
        {
          productId: id, variantId: variant.id, locationId, quantity: index === 0 ? 3 : 4,
          reference: "STOK-UJI-KERANJANG", reason: "Siapkan stok uji keranjang per SKU", idempotencyKey: crypto.randomUUID()
        });
      }
      return { id, definition, variants: item.variants };
    }, { ...seed, locationId: saved.metadata.locations[0].id });
    const cartPath = "/pages/customer/cart.html";
    const detailPath = "/pages/public/product-detail.html?product=produk-uji-keranjang";
    const freshGuest = realSandbox ? browser.defaultBrowserContext() : await browser.createBrowserContext();
    const shopper = await freshGuest.newPage();
    checkoutPage = shopper;
    shopper.setDefaultTimeout(15000);
    let failSnap = false;
    let holdCarrierRequest = false;
    const isTrack = (request) =>
    {
      const url = new URL(request.url());
      return url.pathname === "/api_shipping.php" && url.searchParams.get("action") === "track";
    };
    if (!realSandbox)
    {
      await shopper.setRequestInterception(true);
      shopper.on("request", (request) =>
      {
        if (holdCarrierRequest && isTrack(request))
        {
          return;
        }
        if (request.url() !== "https://app.sandbox.midtrans.com/snap/snap.js")
        {
          return request.continue();
        }
        if (failSnap)
        {
          return request.abort();
        }
        return request.respond({ status: 200, contentType: "application/javascript", body: `
          window.snap = {
            embed(token, options)
            {
              const container = document.getElementById(options.embedId);
              container.dataset.fixtureSnap = options.uiMode;
              container.dataset.fixtureClient = document.currentScript?.dataset.clientKey
                || document.querySelector('script[src*="snap/snap.js"]').dataset.clientKey;
              window.reportFixturePayment = options.onSuccess;
            }
          };` });
      });
    }
    shopper.on("response", async (response) =>
    {
      if (new URL(response.url()).pathname.startsWith("/api/checkout") && !response.ok())
      {
        const body = await response.json().catch(() => ({}));
        checkoutErrors.push([response.status(), body.error?.code, body.error?.message]);
      }
    });
    shopper.on("pageerror", (error) => errors.push(error.message));
    await shopper.goto(origin + detailPath);
    await shopper.waitForSelector("#product-add:not(:disabled)", { visible: true });
    check(await shopper.$eval("#product-buy", (button) => !button.disabled), "Buy now is enabled when live checkout is available");
    async function addFromDetail(target, variantId, expectedTotal)
    {
      await target.waitForSelector("#product-variant");
      await target.select("#product-variant", variantId);
      await target.waitForSelector("#product-add:not(:disabled)");
      await target.click("#product-add");
      await target.waitForFunction((count) => document.querySelector(".storefront-cart-count")?.textContent === String(count)
        && document.querySelector("#product-add")?.getAttribute("aria-busy") !== "true", {}, expectedTotal);
    }
    const [small, large] = cartProduct.variants;
    await addFromDetail(shopper, small.id, 1);
    await addFromDetail(shopper, large.id, 2);
    await addFromDetail(shopper, small.id, 3);
    await Promise.all([
      shopper.waitForNavigation({ waitUntil: "domcontentloaded" }),
      shopper.click("#product-feedback a")
    ]);
    await shopper.waitForSelector(".cart-item:not(.cart-skeleton)");
    const expectedLines = "CART-100ML:2|CART-1L:1";
    const lineSummary = (target) => target.$$eval(".cart-item", (items) => items.map((item) =>
      item.querySelector(".cart-variant span").textContent + ":" + item.querySelector("[data-cart-quantity]").value).join("|"));
    check(await lineSummary(shopper) === expectedLines, "Two variants use distinct lines and repeated additions increment the same SKU");
    check(await shopper.$eval("#cart-total, .cart-total", (item) => item.textContent.includes("149.000")),
      "The server's current SKU prices produce the correct cart total");
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector(".cart-item:not(.cart-skeleton)");
    check(await lineSummary(shopper) === expectedLines, "The guest cart is restored after reload");
    const guestState = await shopper.evaluate(async ({ productId, variantId }) =>
    {
      const cart = window.RylvaCartLiveRepository;
      const stored = JSON.parse(localStorage.getItem(cart.guestKey));
      let rejection;
      try
      {
        await cart.add(productId, variantId, 2);
      }
      catch (error)
      {
        rejection = error.code;
      }
      return { rejection, onlyIdentity: stored.items.every((item) => Object.keys(item).sort().join() === "productId,quantity,variantId") };
    }, { productId: cartProduct.id, variantId: small.id });
    check(guestState.rejection === "stock" && guestState.onlyIdentity, "Server rejects quantity over the SKU stock and the guest only stores IDs and quantities");
    await page.evaluate(async ({ id, definition }) =>
    {
      const client = window.RylvaBackend.channel("/staff/auth/config");
      const { item } = await client.request("/api/staff/products?id=" + id);
      await client.request("/api/staff/products/save",
      {
        ...definition, id, expectedVersion: item.version, reason: "Uji harga terkini pada keranjang",
        variants: definition.variants.map((variant, index) =>
          ({ ...variant, id: item.variants[index].id, price: index === 0 ? 27000 : variant.price }))
      });
    }, cartProduct);
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector(".cart-item:not(.cart-skeleton)");
    check(await shopper.$eval(".cart-total", (item) => item.textContent.includes("153.000")),
      "The restored cart recalculates its total when an admin changes the SKU price");
    const registered = await browser.createBrowserContext();
    const customer = await registered.newPage();
    customer.on("pageerror", (error) => errors.push(error.message));
    await customer.goto(origin + cartPath);
    await customer.waitForSelector(".cart-empty");
    const login = await customer.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    check(login.outcome === "authenticated", "The fixture uses the real customer sign-in route");
    const checkAccountPanel = async (label) =>
    {
      await customer.evaluate(() => sessionStorage.setItem("rylva-account-preview-access-v1", "signed-out"));
      await customer.click('[data-storefront-page="Akun"]');
      await customer.waitForSelector("#home-account-panel .home-account-shortcuts", { visible: true });
      check(await customer.$eval("#home-account-panel", (panel) =>
        panel.textContent.includes("Profil Saya") && !panel.querySelector(".home-account-auth-actions")),
      `The ${label} account panel follows the active server session`);
      await customer.keyboard.press("Escape");
      await customer.waitForSelector("#home-account-panel", { hidden: true });
    };
    await customer.goto(origin + detailPath);
    await customer.waitForSelector("#product-variant");
    await checkAccountPanel("product detail");
    await customer.select("#product-variant", large.id);
    await customer.waitForSelector("#product-buy:not(:disabled)");
    await Promise.all([customer.waitForNavigation({ waitUntil: "domcontentloaded" }), customer.click("#product-buy")]);
    await customer.waitForSelector(".checkout-product");
    check(await customer.$eval(".checkout-product", (item) => item.textContent.includes("CART-1L")),
      "Buy now sends the selected SKU directly to live checkout");
    await customer.goto(origin + detailPath);
    await customer.waitForSelector("[data-product-save]:not(:disabled)");
    await customer.click("[data-product-save]");
    await customer.waitForFunction(() => document.querySelector("[data-product-save]")?.getAttribute("aria-pressed") === "true");
    await customer.goto(origin + "/pages/customer/wishlist.html");
    await customer.waitForFunction(() => document.querySelector("#wishlist-products")?.textContent.includes("Produk Uji Keranjang"));
    check(await customer.$eval("#wishlist-mode", (mode) => mode.textContent.includes("Pilihan tersimpan di akun")
      && document.getElementById("wishlist-login").hidden && document.getElementById("storefront-preview-note").hidden),
    "A signed-in wishlist uses saved account products without the guest or preview notice");
    await checkAccountPanel("wishlist");
    await customer.evaluate(() => sessionStorage.removeItem("rylva-account-preview-access-v1"));
    await customer.goto(origin + "/pages/public/home.html");
    await customer.waitForFunction(() => ["cart", "wishlist"].every((name) =>
      document.querySelector(".storefront-" + name + "-count:not([hidden])")?.textContent === "1"));
    await customer.click('[data-storefront-page="Keranjang"]');
    await customer.waitForFunction(() => document.getElementById("home-cart-panel-body")?.textContent.includes("Produk Uji Keranjang"));
    check(true, "Homepage renders both live badges and loads the same cart in the mini-cart");
    await customer.goto(origin + cartPath);
    await customer.waitForSelector(".cart-item:not(.cart-skeleton)");
    check(await lineSummary(customer) === "CART-1L:1", "The account cart is independent of other browser sessions");
    await customer.evaluate(() => localStorage.removeItem(window.RylvaCartLiveRepository.guestKey));
    await customer.reload({ waitUntil: "domcontentloaded" });
    await customer.waitForSelector(".cart-item:not(.cart-skeleton)");
    check(await lineSummary(customer) === "CART-1L:1", "An account cart reloads from the database without guest storage");
    await customer.click(".cart-item [data-cart-action='increase']");
    await customer.waitForFunction(() => document.querySelector("[data-cart-quantity]")?.value === "2"
      && document.getElementById("cart-root").getAttribute("aria-busy") === "false");
    await customer.click(".cart-item [data-cart-action='delete']");
    await customer.click('[data-cart-action="confirm-delete"]');
    await customer.waitForSelector(".cart-empty");
    await customer.reload({ waitUntil: "domcontentloaded" });
    await customer.waitForSelector(".cart-empty");
    const afterCart = await fetch(origin + "/api/catalog/product?slug=produk-uji-keranjang").then((response) => response.json());
    check(afterCart.product.variants.map((variant) => variant.stock).join(",") === "3,4",
      "Cart additions, changes and removals do not reserve or deduct inventory");
    const storedGuest = await shopper.evaluate(() => JSON.parse(localStorage.getItem(window.RylvaCartLiveRepository.guestKey)));
    await customer.goto(origin + detailPath);
    await addFromDetail(customer, small.id, 1);
    await addFromDetail(customer, small.id, 2);
    const signedInGuest = await shopper.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    check(signedInGuest.outcome === "authenticated", "A shopper with a guest cart can sign in through the normal auth route");
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector(".cart-item:not(.cart-skeleton)");
    check(await lineSummary(shopper) === "CART-100ML:3|CART-1L:1"
      && await shopper.$eval("#cart-notice", (element) => element.textContent.includes("disesuaikan"))
      && await shopper.evaluate(() => !localStorage.getItem(window.RylvaCartLiveRepository.guestKey)),
    "Guest merge preserves variants, caps the shared SKU at available stock and clears guest storage");
    const mergedAgain = await shopper.evaluate(({ key, items }) => window.RylvaBackend.channel("/api/cart")
      .request("/api/cart/merge", { key, items }), storedGuest);
    check(mergedAgain.items.map(({ quantity }) => quantity).join(",") === "3,1",
      "Replaying a guest merge cannot add any items again");
    await shopper.$eval("#cart-select-all", (input) =>
    {
      if (!input.checked)
      {
        input.click();
      }
    });
    await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }), shopper.click("#cart-checkout")]);
    await shopper.waitForSelector(".checkout-product");
    await shopper.locator('[data-checkout-action="address"]').click();
    await shopper.click('[data-address-action="new"]');
    const addressFields = {
      recipient: "Penerima Fixture", recipientPhone: "081234567890", street: "Jalan Taman Pengujian\nnomor 12",
      village: "Dago", district: "Coblong", city: "Bandung", province: "Jawa Barat", postcode: "40135", label: "Rumah Uji"
    };
    for (const [field, value] of Object.entries(addressFields))
    {
      await shopper.type("#address-" + field, value);
    }
    await shopper.click(".checkout-save-address");
    await shopper.locator("#use-address:not(:disabled)").click();
    check(await shopper.evaluate(async () =>
    {
      const { account } = await window.RylvaBackend.request("/me");
      const saved = account.addresses[0];
      return saved.point === null && saved.recipientPhone === "+6281234567890"
        && saved.street === "Jalan Taman Pengujian nomor 12";
    }), "Checkout saves a manual multiline address with a canonical phone and no coordinates");
    check(await shopper.$eval(".checkout-address", (element) => element.textContent.includes("Penerima Fixture")),
      "Checkout uses the customer's persisted address");
    const postalCheckout = JSON.parse(runPhp("tests/integration/shipping-feature.php", ["--checkout"], environment));
    check(postalCheckout.rate === 14000 && postalCheckout.stockLocation === Number(saved.metadata.locations[0].id),
      "Two variants at the configured warehouse share one RajaOngkir tariff and an invalid warehouse has its own error");
    await stopServer();
    await startServer(true,
    {
      SHIPPING_RATES_ENABLED: "true", SHIPPING_ORIGIN_POSTAL_CODE: "40526", SHIPPING_ORIGIN_DESTINATION_ID: "121",
      SHIPPING_ORIGIN_LOCATION_ID: String(postalCheckout.stockLocation), SHIPPING_DESTINATION_IDS_JSON: "{}",
      SHIPPING_CHECKOUT_COURIERS: "jne", RAJAONGKIR_API_KEY: "fixture-shared-checkout"
    });
    const areaApi = await fetch(origin + "/api_shipping.php?action=rates&postal_code=40135&weight_gram=100&courier=jne",
      { headers: { Accept: "application/json" } }).then((response) => response.json());
    check(areaApi.need_area_selection === true && areaApi.areas.length === 2,
      "The public shipping HTTP endpoint offers area choices for an ambiguous postal code");
    const areaGuestContext = await browser.createBrowserContext();
    const areaGuest = await areaGuestContext.newPage();
    areaGuest.on("pageerror", (error) => errors.push(error.message));
    await areaGuest.setViewport({ width: 390, height: 844 });
    await areaGuest.goto(origin + detailPath, { waitUntil: "domcontentloaded" });
    await areaGuest.waitForSelector("#product-postcode:not(:disabled)");
    await areaGuest.type("#product-postcode", "40135");
    await areaGuest.click('#product-shipping button[type="submit"]');
    await areaGuest.waitForSelector("#product-shipping-area", { visible: true });
    check(await areaGuest.$eval("#product-shipping-area", (select) => select.options.length === 3
      && document.documentElement.scrollWidth <= innerWidth), "Product postcode offers both areas at mobile width");
    await areaGuest.select("#product-shipping-area", "143");
    await areaGuest.waitForFunction(() => document.getElementById("product-shipping-result")?.textContent.includes("14.000"));
    check((await areaGuest.$$("#product-shipping-result .product-shipping-services li")).length === 3,
      "The product estimate initially displays three shipping services");
    await areaGuest.click("[data-product-shipping-all]");
    check(await areaGuest.$eval("#home-dialog", (dialog) => dialog.open
      && dialog.querySelectorAll(".product-shipping-services li").length === 5
      && document.documentElement.scrollWidth <= innerWidth), "The mobile product dialog displays all five cached services");
    await areaGuest.keyboard.press("Escape");
    await areaGuest.select("#product-shipping-area", "144");
    await areaGuest.waitForFunction(() => document.getElementById("product-shipping-result")?.textContent.includes("18.000"));
    check(await areaGuest.$eval("#product-shipping-area", (select) => select.value === "144"),
      "The product dropdown automatically refreshes tariffs when the buyer changes area");
    check(!(await areaGuest.$("[data-product-shipping-all]")), "A product estimate with one service omits the all-couriers button");
    await areaGuestContext.close();
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector("#checkout-destination-area", { visible: true });
    check((await shopper.$("#checkout-submit:not(:disabled)")) === null,
      "Checkout requires an area before approving an ambiguous destination");
    await shopper.select("#checkout-destination-area", "144");
    await shopper.waitForFunction(() => document.querySelector(".checkout-courier-options")?.textContent.includes("18.000"));
    await shopper.select("#checkout-destination-area", "143");
    await shopper.waitForFunction(() => document.querySelector(".checkout-courier-options")?.textContent.includes("14.000"));
    check(await shopper.$eval("#checkout-destination-area", (select) => select.value === "143"),
      "Checkout changes the actual route and offers its cached courier without leaving the page");
    const inlineCouriers = '.checkout-courier-options input[name="shippingService"]';
    check((await shopper.$$(inlineCouriers)).length === 3, "Checkout initially displays three shipping services");
    await shopper.click('[data-checkout-action="couriers"]');
    const dialogCouriers = '#checkout-dialog[open] input[name="checkoutChoice"]';
    check((await shopper.$$(dialogCouriers)).length === 5, "The checkout courier dialog displays all five services");
    const selectedCourier = await shopper.$$eval(dialogCouriers, (choices) =>
    {
      choices[4].click();
      return choices[4].value;
    });
    await shopper.click('[data-checkout-action="use-choice"]');
    await shopper.waitForFunction((id) => document.querySelector('.checkout-courier-options input:checked')?.value === id,
      {}, selectedCourier);
    check((await shopper.$$(inlineCouriers)).length === 3,
      "A service chosen from the full list remains visible among the three checkout rows");
    await stopServer();
    await startServer(true, { SHIPPING_RATES_ENABLED: "false" });
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForFunction(() => document.querySelector(".checkout-quote-status")?.textContent.includes("simulasi"));
    const courierChoice = 'input[name="shippingService"][value="REGULER-UJI"]';
    const selectCheckoutOption = (selector) => shopper.waitForFunction((selector) =>
    {
      const option = document.querySelector(selector);
      if (!option || option.disabled || option.getClientRects().length === 0)
      {
        return false;
      }
      if (!option.checked)
      {
        option.click();
      }
      return document.querySelector(selector)?.checked === true;
    }, {}, selector);
    await shopper.waitForSelector(courierChoice, { visible: true });
    check(await shopper.$eval(".checkout-courier-options", (panel) => panel.textContent.includes("Rp")
      && panel.querySelector('input[type="radio"]') && !document.getElementById("checkout-dialog").open),
      "Available courier quotes are visible in the shipping panel before opening any dialog");
    check(await shopper.$eval(".checkout-shipping", (panel) => panel.textContent.includes("Satu paket")
      && panel.textContent.includes("Tarif simulasi per paket")), "A checkout with multiple SKUs displays a single, weight-based shipment");
    await shopper.click(".checkout-note summary");
    check(await shopper.$eval(".checkout-note[open] > summary .icon", (icon) => getComputedStyle(icon).transform === "none"),
      "The checkout document icon stays upright when the note is expanded");
    check(await shopper.$eval(".checkout-courier-options .checkout-primary-tag", (tag) =>
      getComputedStyle(tag).backgroundColor === "rgb(55, 85, 52)" && getComputedStyle(tag).color === "rgb(255, 255, 255)"),
    "The COD tag uses readable white text on the storefront green");
    await selectCheckoutOption(courierChoice);
    await selectCheckoutOption("#payment-cod");
    await selectCheckoutOption("#checkout-consent");
    const placementRequest = shopper.waitForRequest((request) => request.method() === "POST" && request.url().endsWith("/api/checkout/place"));
    await shopper.locator("#checkout-submit:not(:disabled)").click();
    const placement = await placementRequest;
    await shopper.waitForSelector("#checkout-result-title");
    const orderNumber = await shopper.$eval(".checkout-result-details dd", (element) => element.textContent);
    const orderAmount = await shopper.$eval(".checkout-result-details > div:last-child dd", (element) => element.textContent);
    check(/^RV-\d{6}-[A-Z0-9]{6}$/.test(orderNumber) && orderAmount.includes("194.000"),
      "Checkout saves a COD order using the selected SKUs, current prices and simulated shipping");
    const replayedOrder = await shopper.evaluate(({ payload, key }) => window.RylvaBackend.channel("/api/checkout")
      .request("/api/checkout/place", payload, { idempotencyKey: key }),
    { payload: JSON.parse(placement.postData()), key: placement.headers()["idempotency-key"] });
    check(replayedOrder.orderNo === orderNumber && replayedOrder.totalAmount === 194000,
      "Replaying the checkout request returns the same committed order");
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector("#checkout-result-title");
    check(await shopper.$eval(".checkout-result-details dd", (element) => element.textContent) === orderNumber,
      "A reload inspects the existing order without creating another");
    const myOrdersPath = "/pages/customer/my-orders.html";
    const orderDetailPath = "/pages/customer/order-detail.html?orderId=" + encodeURIComponent(replayedOrder.orderId);
    const orderQueuePath = "/pages/staff/orders-queue.html?role=superadmin";
    const orderApi = "/api/orders/detail?orderId=" + encodeURIComponent(replayedOrder.orderId);
    const listResponse = await shopper.evaluate(async () => (await fetch("/api/orders")).json());
    check(listResponse.records.length === 1 && listResponse.records[0].orderNo === orderNumber
      && !("recipient" in listResponse.records[0]), "The customer's history lists the order without returning addresses");
    check(await shopper.$eval('.checkout-result a[href*="order-detail.html"]', (link) => Boolean(link.href)),
      "Checkout links directly to its saved order");
    await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }),
      shopper.click('.checkout-result a[href*="my-orders.html"]')]);
    await shopper.waitForSelector(".order-card-product");
    check(await shopper.$eval(".order-card-product img", async (image) =>
    {
      image.loading = "eager";
      await image.decode();
      return image.naturalWidth > 0;
    }), "The order list loads the photographed SKU from the catalog media route");
    check(await shopper.$eval(".order-card", (card) => card.textContent.includes("Siap Diproses")
      && card.textContent.includes("194.000") && card.textContent.includes("Produk Uji Keranjang")),
    "Pesanan Saya renders the saved order with its product, total and status");
    await shopper.goto(origin + myOrdersPath + "?q=CART-1L&status=processing");
    await shopper.waitForSelector(".order-card-product");
    check(await shopper.$eval(".order-card h2", (heading) => heading.textContent) === orderNumber,
      "Account history filters by saved SKU and order status");
    await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }),
      shopper.click('.order-card a[data-orders-link="detail"]')]);
    await shopper.waitForSelector("#items-heading");
    check(await shopper.$eval("#order-root", (detail) => detail.textContent.includes("CART-100ML")
      && detail.textContent.includes("CART-1L")
      && detail.textContent.includes("Penerima Fixture")
      && detail.textContent.includes("Kurir simulasi")
      && detail.textContent.includes("Belum Diserahkan")
      && detail.textContent.includes("Dana terverifikasi: Belum tercatat")),
    "Customer detail renders order, payment and shipping snapshots");
    const invoiceLink = '#order-root a[href*="order-invoice.html"]';
    await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }), shopper.click(invoiceLink)]);
    await shopper.waitForSelector("#invoice-print:not([hidden])");
    check(await shopper.$eval("#invoice-content", (invoice) => invoice.textContent.includes("BELUM LUNAS")
      && invoice.textContent.includes("194.000") && invoice.textContent.includes("Penerima Fixture")),
    "The verified COD order shows a printable unpaid invoice using order snapshots");
    await shopper.setViewport({ width: 390, height: 844 });
    check(await shopper.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "The unpaid invoice fits a phone viewport");
    await shopper.screenshot({ path: path.join(output, "order-invoice-cod-390.png"), fullPage: true });
    await shopper.setViewport({ width: 1440, height: 1000 });
    const invoicePath = new URL(shopper.url()).pathname + new URL(shopper.url()).search;
    await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }), shopper.click("#invoice-back")]);
    const snapshotPreserved = await shopper.evaluate(async (orderApi) =>
    {
      const { account } = await window.RylvaBackend.request("/me");
      const saved = account.addresses[0];
      await window.RylvaBackend.request("/me/addresses/save",
      {
        id: saved.id, expectedVersion: account.version, label: saved.label,
        recipient: "Penerima Baru Uji", recipientPhone: saved.recipientPhone,
        street: saved.street, village: saved.village, district: saved.district, city: saved.city,
        province: saved.province, postcode: saved.postcode, note: saved.note, point: saved.point
      });
      const [updated, order] = await Promise.all([window.RylvaBackend.request("/me"), window.RylvaBackend.request(orderApi)]);
      return updated.account.addresses[0].recipient === "Penerima Baru Uji" && order.recipient.name === "Penerima Fixture";
    }, orderApi);
    check(snapshotPreserved, "Editing the actual address book leaves the order's saved address unchanged");
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector("#order-number");
    check(await shopper.$eval("#order-number", (heading) => heading.textContent.trim()) === orderNumber,
      "A direct order detail reload reads the same persisted order");
    check((await fetch(origin + orderApi)).status === 401
      && (await fetch(origin + "/api/staff/orders")).status === 401,
    "Both order channels require a valid session");

    const otherContext = await browser.createBrowserContext();
    const otherCustomer = await otherContext.newPage();
    await otherCustomer.goto(origin + myOrdersPath);
    const otherLogin = await otherCustomer.evaluate((password) => window.RylvaBackend.request("/auth/login",
      { email: "customer-other@auth.example.test", password, captchaToken: "local-fixture-login" }), fixture.password);
    check(otherLogin.outcome === "authenticated", "A second active customer signs in with a separate account");
    await otherCustomer.reload({ waitUntil: "domcontentloaded" });
    await otherCustomer.waitForFunction(() => document.querySelector("#orders-root")?.textContent.includes("Belum ada pesanan"));
    const denied = await otherCustomer.evaluate(async (orderApi) =>
    {
      const foreign = await fetch(orderApi);
      const missing = await fetch("/api/orders/detail?orderId=999999");
      const staff = await fetch("/api/staff/orders");
      return [foreign.status, missing.status, staff.status, (await foreign.json()).error.code, (await missing.json()).error.code];
    }, orderApi);
    check(denied.join(",") === "404,404,401,ORDER_NOT_FOUND,ORDER_NOT_FOUND",
      "Another customer cannot distinguish a foreign order from a missing one or use the staff endpoint");
    await otherCustomer.goto(origin + orderDetailPath);
    await otherCustomer.waitForFunction(() => document.querySelector("#order-root")?.textContent.includes("tidak dapat diakses"));
    check(!await otherCustomer.$("#items-heading"), "An unauthorized detail never displays the owner's item or recipient");
    await otherCustomer.goto(origin + invoicePath);
    await otherCustomer.waitForFunction(() => document.getElementById("invoice-feedback")?.textContent.includes("tidak ditemukan"));
    check(await otherCustomer.$eval("#invoice-content", (invoice) => invoice.hidden && !invoice.textContent.includes("Penerima Fixture")),
      "An invoice does not disclose another customer's order");
    await page.goto(origin + orderQueuePath);
    await page.waitForFunction((orderNumber) => document.querySelector("#order-rows")?.textContent.includes(orderNumber), {}, orderNumber);
    check(await page.$eval("#order-rows", (rows) => rows.textContent.includes("COD") && rows.textContent.includes("194.000")),
      "The MFA staff queue shows the same saved COD order");
    await page.click("[data-open-order]");
    await page.waitForFunction((orderNumber) => !document.getElementById("detail-view").hidden
      && document.getElementById("detail-order-id").textContent === orderNumber, {}, orderNumber);
    check(await page.$eval("#detail-view", (detail) => detail.textContent.includes("CART-100ML")
      && detail.textContent.includes("CART-1L") && detail.textContent.includes("Penerima Fixture")
      && detail.textContent.includes("Pesanan dibuat") && !detail.querySelector("#prepare-button").hidden),
    "Staff detail uses the same saved items and offers the real preparation action");
    check(await page.$eval('#detail-items img:not([hidden])', async (image) =>
    {
      image.loading = "eager";
      await image.decode();
      return image.naturalWidth > 0;
    }), "Staff order detail loads the attached catalog photograph through the media route");
    check(await page.$eval("#detail-history", (history) =>
    {
      const active = history.querySelectorAll('li[aria-current="step"]');
      const previous = history.querySelector("li:not([aria-current]) .detail-history-point");
      return active.length === 1 && active[0].textContent.includes("Siap Diproses")
        && getComputedStyle(active[0].querySelector(".detail-history-point")).backgroundColor === "rgb(55, 85, 52)"
        && getComputedStyle(previous).backgroundColor === "rgb(113, 128, 150)";
    }), "Staff history distinguishes the current status from older events with semantics and color");
    check(!await page.$(".work-preview-controls"), "Live staff pages do not offer demo workflow controls");
    const fulfillmentDialog = "#order-fulfillment-dialog";
    await page.click("#prepare-button");
    await page.waitForSelector(fulfillmentDialog + "[open]");
    await page.click(fulfillmentDialog + ' [type="submit"]');
    await page.waitForSelector("#handoff-order:not([hidden])");
    check(await page.$eval("#detail-payment-status", (node) => node.textContent.includes("Menunggu")),
      "Starting preparation leaves COD unpaid");
    const sendStaffAction = (action, version, extra = {}) => page.evaluate(async (body) =>
    {
      try
      {
        const order = await window.RylvaBackend.channel("/staff/auth/config").request("/api/staff/orders/action", body);
        return { status: 200, order };
      }
      catch (error)
      {
        return { status: error.status, code: error.code };
      }
    }, { order: orderNumber, action, version, ...extra });
    check((await sendStaffAction("prepare", 1)).status === 409,
      "A stale preparation version cannot replay the transition");
    const earlyCod = await sendStaffAction("cod-paid", 2, { amount: 194000 });
    check(earlyCod.status === 409, "COD cannot be marked paid before delivery");
    await page.click("#handoff-order");
    await page.waitForSelector(fulfillmentDialog + "[open] [name=tracking]");
    check(await page.$eval(fulfillmentDialog + " [name=tracking]", (input) =>
      input.getBoundingClientRect().height >= 44 && getComputedStyle(input.parentElement).display === "grid"),
      "Handoff fields are stacked and use the same staff control height");
    await page.screenshot({ path: path.join(output, "order-handoff-390.png") });
    await page.type(fulfillmentDialog + " [name=tracking]", "RESI-COD-UJI");
    const evidencePath = path.join(root, "public/assets/images/products/plant.jpg");
    await (await page.$(fulfillmentDialog + " [name=evidence]")).uploadFile(evidencePath);
    await page.click(fulfillmentDialog + ' [type="submit"]');
    await page.waitForSelector("#deliver-order:not([hidden])");
    await shopper.reload({ waitUntil: "domcontentloaded" });
    await shopper.waitForSelector("#order-number");
    check(await shopper.$eval("#order-root", (node) => node.textContent.includes("Dalam Pengiriman")
      && node.textContent.includes("RESI-COD-UJI") && node.textContent.includes("COD belum lunas")),
    "Handoff records the tracking reference and leaves COD unpaid in the customer's view");
    await shopper.click('[data-order-action="track"]');
    await shopper.waitForSelector(".tracking-information .tracking-proof img");
    check(await shopper.$eval(".tracking-information .tracking-proof img", async (image) =>
    {
      image.loading = "eager";
      await image.decode();
      return image.naturalWidth > 0 && image.parentElement.target === "_blank"
        && image.closest(".tracking-info-block").textContent.includes("Foto diunggah oleh toko saat paket diserahkan ke kurir");
    }), "The handoff upload appears in the customer tracking panel with a full-size photo link");
    const evidenceUrl = "/api/orders/handoff-photo?orderId=" + encodeURIComponent(replayedOrder.orderId);
    check((await fetch(origin + evidenceUrl)).status === 401
      && await otherCustomer.evaluate(async (url) => (await fetch(url)).status === 404, evidenceUrl),
    "The private handoff image is unavailable to guests and other customers even when they know the order ID");
    await otherContext.close();
    await shopper.keyboard.press("Escape");
    const photo = fs.readFileSync(evidencePath).toString("base64");
    check((await sendStaffAction("delivered", 3, { recipient: "Penerima Fixture" })).status === 422,
      "Manual delivery requires photo evidence");
    const delivered = await sendStaffAction("delivered", 3, { recipient: "Penerima Fixture", evidence: photo });
    check(delivered.status === 200 && delivered.order.shipping === "delivered" && delivered.order.payment === "unpaid",
      "Delivery with evidence sets the delivery dimension without settling COD");
    const { order: completed } = await shopper.evaluate(async (orderId) =>
    {
      const detail = await window.RylvaBackend.request("/api/orders/detail?orderId=" + encodeURIComponent(orderId));
      return { order: await window.RylvaBackend.request("/api/orders/complete", { orderId, version: detail.version }) };
    }, replayedOrder.orderId);
    check(completed.orderStatus === "Selesai" && completed.paymentStatus === "Menunggu", "Customer receipt independently completes the order");
    const report = () => page.evaluate(() => window.RylvaBackend.request("/api/superadmin/financial-report"));
    const unsettled = await report();
    check(unsettled.codPending === 194000 && unsettled.weeks.every((week) => week.codPaid === 0),
      "Financial reporting excludes unpaid COD from receipts and shows the outstanding amount");
    check((await sendStaffAction("cod-paid", 5, { amount: 193999, evidence: photo })).status === 422,
      "COD settlement rejects a mismatched amount");
    const settled = await sendStaffAction("cod-paid", 5, { amount: 194000, evidence: photo });
    check(settled.status === 200 && settled.order.payment === "paid" && settled.order.status === "complete",
      "Staff can confirm the exact COD amount after delivery even when the customer has confirmed receipt");
    check((await sendStaffAction("cod-paid", 5, { amount: 194000, evidence: photo })).status === 409,
      "COD settlement cannot be recorded twice");
    const funds = await report();
    check(funds.codPending === 0 && funds.weeks.reduce((total, week) => total + week.codPaid, 0) === 194000,
      "Financial reporting moves verified COD to received funds exactly once");
    check((await fetch(origin + "/api/superadmin/financial-report")).status === 401,
      "Financial data requires an authenticated staff session");
    const financePage = await page.browserContext().newPage();
    try
    {
      await financePage.goto(origin + "/pages/superadmin/financial-report.html", { waitUntil: "domcontentloaded" });
      await financePage.waitForSelector('#finance-report-content[data-ready="true"]', { visible: true });
      check(await financePage.$eval("#gross-total", (element) => element.textContent === "Rp 194.000"),
        "The financial report screen renders verified COD recorded in the database");
    }
    finally
    {
      await financePage.close();
    }
    if (!realSandbox)
    {
      const shipping = JSON.parse(runPhp("tests/integration/shipping-feature.php", [], environment));
      check(shipping.shippingChecks >= 10, `Shipping SQL, rate quota and tracking passed ${shipping.shippingChecks} checks`);
      await shopper.reload({ waitUntil: "domcontentloaded" });
      await shopper.waitForSelector('[data-order-action="track"]');
      await shopper.click('[data-order-action="track"]');
      await shopper.waitForSelector('#tracker-provider-status:not([hidden]) [data-tone="green"]');
      check(await shopper.$eval(".tracking-activity", (panel) =>
      {
        const carrier = panel.querySelector(".tracking-carrier");
        const shop = panel.querySelector("#tracking-order-panel");
        return !carrier.hidden && shop.hidden
          && !carrier.querySelector('[data-order-action="track-live"]')
          && carrier.querySelector("#tracker-provider-status").textContent.includes("Paket Telah Diterima")
          && carrier.querySelector("#tracker-provider-history").textContent.includes("Paket diantar")
          && !shop.textContent.includes("Paket diantar") && carrier.nextElementSibling === shop;
      }), "BinderByte delivery badge and history stay separate from the internal order timeline");
      await shopper.click("#tracking-order-tab");
      check(await shopper.$eval("#tracking-order-panel", (shop) =>
        !shop.hidden && document.getElementById("tracking-carrier-panel").hidden),
      "Order history opens directly from the tracking tabs");
      await shopper.click("#tracking-carrier-tab");
      await shopper.keyboard.press("Escape");
      await shopper.reload({ waitUntil: "domcontentloaded" });
      await shopper.waitForSelector('[data-order-action="track"]');
      holdCarrierRequest = true;
      const trackingRequest = shopper.waitForRequest(isTrack);
      await shopper.click('[data-order-action="track"]');
      const trackingRetry = await trackingRequest;
      check(new URL(trackingRetry.url()).searchParams.get("courier") === "jnt",
        "Opening the dialog sends the canonical J&T code to the tracking endpoint");
      check(await shopper.$eval("#tracker-provider-loading", (skeleton) =>
        !skeleton.hidden && document.getElementById("tracker-provider-history").getAttribute("aria-busy") === "true"),
      "An in-progress tracking check displays a loading state");
      await trackingRetry.respond({ status: 503, contentType: "application/json", body: JSON.stringify({
        status: false, error: { code: "TRACKING_NOT_READY", message: "Resi belum terbaca di sistem kurir." },
      }) });
      holdCarrierRequest = false;
      await shopper.waitForFunction(() => document.getElementById("tracker-provider-note").textContent.includes("Resi belum terbaca"));
      check(await shopper.$eval("#tracker-provider-loading", (skeleton) =>
        skeleton.hidden && document.getElementById("tracker-provider-history").hidden),
      "An automatic failed lookup explains the problem and hides the loading state");
      await shopper.keyboard.press("Escape");
    }
    const afterOrder = await fetch(origin + "/api/catalog/product?slug=produk-uji-keranjang").then((response) => response.json());
    check(afterOrder.product.variants.map((variant) => variant.stock).join(",") === "0,3",
      "COD commits each selected SKU exactly once");
    await shopper.goto(origin + cartPath);
    await shopper.waitForSelector(".cart-empty");
    const openCheckout = async (method = "qris", direct = false) =>
    {
      await shopper.goto(origin + detailPath);
      if (direct)
      {
        await shopper.waitForSelector("#product-variant");
        await shopper.select("#product-variant", large.id);
        await shopper.waitForSelector("#product-buy:not(:disabled)");
        await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }), shopper.click("#product-buy")]);
      }
      else
      {
        await addFromDetail(shopper, large.id, 1);
        await shopper.goto(origin + cartPath);
        await shopper.waitForSelector(".cart-item:not(.cart-skeleton)");
        await shopper.$eval("#cart-select-all", (input) =>
        {
          if (!input.checked)
          {
            input.click();
          }
        });
        await shopper.waitForSelector("#cart-checkout:not(:disabled)");
        await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }),
          shopper.$eval("#cart-checkout", (control) => control.click())]);
      }
      await shopper.waitForSelector(".checkout-product");
      if (direct)
      {
        check(await shopper.$("#checkout-result-title") === null
          && await shopper.evaluate(() => !sessionStorage.getItem("rylva-checkout-order-intent-v1")),
        "Signing in again and buying the same SKU opens a new checkout instead of its completed result");
      }
      await shopper.waitForFunction(() => document.querySelector(".checkout-quote-status")?.textContent.includes("simulasi"));
      await selectCheckoutOption(courierChoice);
      if (direct)
      {
        const methods = await shopper.$$eval('input[name="paymentMethod"]', (controls) =>
          controls.map((control) => control.value));
        check(["qris", "wallet", "va", "transfer", "card"].every((methodId) => methods.includes(methodId)),
          "The sandbox checkout shows all five online payment groups in the live interface");
      }
      await selectCheckoutOption("#payment-" + method);
      await selectCheckoutOption("#checkout-consent");
      const [response] = await Promise.all([
        shopper.waitForResponse((result) => result.url().endsWith("/api/checkout/place")),
        shopper.locator("#checkout-submit:not(:disabled)").click()
      ]);
      if (!response.ok())
      {
        throw new Error("Checkout could not create a fixture order (HTTP " + response.status() + ").");
      }
      await shopper.waitForSelector("#checkout-result-title");
      return response.json();
    };
    const returnedCustomer = await shopper.evaluate(async (password) =>
    {
      const oldIntent = JSON.parse(sessionStorage.getItem("rylva-checkout-order-intent-v1"));
      await window.RylvaBackend.request("/auth/logout", {});
      window.RylvaBackend.recover();
      const account = await window.RylvaBackend.request("/auth/login",
        { email: "customer@auth.example.test", password, captchaToken: "local-fixture-login" });
      return oldIntent?.completed === true && account.outcome === "authenticated";
    }, fixture.password);
    check(returnedCustomer, "The same tab signs in again with a finished checkout still in its session storage");
    const online = await openCheckout("qris", true);
    const availableLarge = async () =>
    {
      const catalog = await fetch(origin + "/api/catalog/product?slug=produk-uji-keranjang").then((response) => response.json());
      return catalog.product.variants.find((variant) => variant.sku === "CART-1L").stock;
    };
    check(!online.isCod && online.orderStatus === "Menunggu Pembayaran"
      && new URL(online.paymentUrl).hostname === "app.sandbox.midtrans.com" && await availableLarge() === 2,
    "QRIS checkout persists a waiting order, returns a Snap Sandbox session, and holds one item");
    if (realSandbox)
    {
      const embedded = await shopper.waitForSelector("#checkout-snap iframe", { visible: true, timeout: 20000 });
      const frame = await embedded.contentFrame();
      const qr = await frame.waitForFunction(() => Array.from(document.images).some((image) => image.complete && image.naturalWidth > 0
        && /qr(?:is|.?code)/i.test([image.alt, image.id, image.getAttribute("src")].join(" "))), { timeout: 60000 });
      check(await qr.jsonValue(), "The official Midtrans Sandbox frame displays a QR image on the result page without opening another tab");
    }
    else
    {
      const pollFixturePayments = () => JSON.parse(runPhp("tests/fixtures/auth-control.php", ["poll-fixture-payments"], environment));
      const providerPath = (order) =>
      {
        const reference = order.orderNo + "-" + createHash("sha256").update("checkout-snap:" + order.orderNo).digest("hex").slice(0, 16);
        return { reference, file: path.join(fixture.directory, "provider-" + reference + ".json") };
      };
      const notify = async (order, status, valid = true) =>
      {
        const { reference, file } = providerPath(order);
        const data = JSON.parse(fs.readFileSync(file, "utf8"));
        const event = { ...data, status_code: "200", transaction_status: status };
        if (valid)
        {
          fs.writeFileSync(file, JSON.stringify(event));
        }
        const signature = createHash("sha512").update(reference + event.status_code + event.gross_amount + "fixture-checkout-signature").digest("hex");
        return fetch(origin + "/webhooks/midtrans",
        {
          method: "POST", headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ ...event, signature_key: valid ? signature : "invalid-test-signature" })
        });
      };
      const getPaymentOrder = (id) => shopper.evaluate((id) =>
        window.RylvaBackend.request("/api/orders/detail?orderId=" + encodeURIComponent(id)), id);
      await shopper.waitForSelector('#checkout-snap[data-fixture-snap="qr"]:not([hidden])');
      check(await shopper.$eval("#checkout-snap", (element) => element.dataset.fixtureClient === "fixture-checkout-client"),
        "A new QRIS order mounts the Sandbox SDK in the results without requiring another click");
      check(await shopper.evaluate(() => document.activeElement?.id === "checkout-payment-title"),
        "Checkout brings focus directly to the inline QRIS payment section");
      await shopper.setViewport({ width: 390, height: 844 });
      check(await shopper.$eval(".checkout-result-actions", (actions) => Array.from(actions.querySelectorAll(".button")).every((button) =>
        button.getBoundingClientRect().width <= actions.clientWidth) && document.documentElement.scrollWidth <= innerWidth),
      "QRIS result actions fit the mobile viewport without horizontal overflow");
      await shopper.screenshot({ path: path.join(output, "checkout-qris-390.png"), fullPage: true });
      await shopper.evaluate(() => window.reportFixturePayment());
      check((await getPaymentOrder(online.orderId)).paymentStatus === "Menunggu"
        && await shopper.$("#checkout-result-title"), "The browser callback leaves payment pending until provider verification succeeds");
      check((await notify(online, "settlement", false)).status === 400
        && (await getPaymentOrder(online.orderId)).paymentStatus === "Menunggu", "Invalid webhooks cannot settle the order");
      await shopper.bringToFront();
      const checkoutDocument = await shopper.evaluate(() => performance.timeOrigin);
      check((await notify(online, "settlement")).ok && (await notify(online, "settlement")).ok
        && await availableLarge() === 2, "Duplicate settlement does not deduct stock twice");
      const paid = await getPaymentOrder(online.orderId);
      check(paid.orderStatus === "Siap Diproses" && paid.paymentStatus === "Berhasil" && paid.verifiedPaidAmount === online.totalAmount,
        "Verified settlement makes the order ready and exposes the paid amount");
      await shopper.waitForFunction(() => document.getElementById("checkout-result-title")?.textContent === "Pembayaran berhasil");
      check(await shopper.evaluate((origin) =>
      {
        return performance.timeOrigin === origin && !document.getElementById("checkout-snap");
      }, checkoutDocument), "Verified payment updates the open checkout without another Snap callback or reload");
      await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }),
        shopper.click('.checkout-result a[href*="order-detail.html"]')]);
      await shopper.waitForSelector(".detail-product .detail-photo img");
      check(await shopper.$eval(".detail-product .detail-photo img", async (image) =>
      {
        image.loading = "eager";
        await image.decode();
        return image.naturalWidth > 0;
      }), "A paid order shows its catalog photograph after navigating to the stored detail");
      check(await shopper.$eval(".detail-timeline", (timeline) =>
      {
        const active = timeline.querySelectorAll('li[aria-current="step"]');
        const previous = timeline.querySelector("li:not([aria-current])");
        return active.length === 1 && active[0].textContent.includes("Siap Diproses")
          && getComputedStyle(active[0], "::before").backgroundColor === "rgb(55, 85, 52)"
          && getComputedStyle(previous, "::before").backgroundColor === "rgb(113, 128, 150)"
          && document.documentElement.scrollWidth <= window.innerWidth;
      }), "Customer history has one green current state and grey previous states without mobile overflow");
      await shopper.screenshot({ path: path.join(output, "order-progress-390.png"), fullPage: true });
      await Promise.all([shopper.waitForNavigation({ waitUntil: "domcontentloaded" }), shopper.click(invoiceLink)]);
      await shopper.waitForSelector("#invoice-print:not([hidden])");
      check(await shopper.$eval("#invoice-status", (status) => status.textContent === "Lunas"),
        "A verified QRIS payment produces a paid invoice");
      await shopper.emulateMediaType("print");
      check(await shopper.$eval(".invoice-toolbar", (toolbar) => getComputedStyle(toolbar).display === "none"),
        "Printable invoice omits navigation and actions");
      await shopper.emulateMediaType("screen");
      await shopper.setViewport({ width: 1440, height: 1000 });
      failSnap = true;
      const expiring = await openCheckout();
      await shopper.waitForSelector(".checkout-payment-fallback.button-primary", { visible: true });
      check(await shopper.$eval(".checkout-payment-fallback", (link) => link.host === "app.sandbox.midtrans.com"
        && document.getElementById("checkout-snap").hidden), "A blocked Snap SDK keeps a usable link to the same QRIS session");
      failSnap = false;
      const { file: expiredFile } = providerPath(expiring);
      const expiredProvider = JSON.parse(fs.readFileSync(expiredFile, "utf8"));
      check(await availableLarge() === 1, "The pending QRIS order keeps the last unit reserved until expiry is confirmed");
      fs.writeFileSync(expiredFile, JSON.stringify({ ...expiredProvider, transaction_status: "expire", status_code: "407" }));
      const expireJob = pollFixturePayments();
      check(expireJob.checked === 1 && expireJob.errors === 0 && await availableLarge() === 2,
        "The scheduled payment check releases exactly one reservation after reading provider-confirmed expiry");
      const expired = await getPaymentOrder(expiring.orderId);
      check(expired.orderStatus === "Dibatalkan" && expired.paymentStatus === "Kedaluwarsa", "The customer sees the provider-confirmed expiry");
      check((await notify(expiring, "settlement")).ok && await availableLarge() === 2
        && (await getPaymentOrder(expiring.orderId)).orderStatus === "Perlu Penanganan",
      "Late settlement goes to review without selling stock");
      const customerAftercare = (order, action, version, reason = "Pengujian keputusan purnajual lokal.") =>
        shopper.evaluate(async (payload) =>
        {
          try
          {
            const detail = await window.RylvaBackend.request("/api/orders/aftercare", payload);
            return { status: 200, detail };
          }
          catch (error)
          {
            return { status: error.status, code: error.code };
          }
        }, { order: order.orderId, version, action, reason });
      const staffAftercare = (order, action, version, extra = {}, staffPage = page) => staffPage.evaluate(async (payload) =>
      {
        try
        {
          const detail = await window.RylvaBackend.channel("/staff/auth/config").request("/api/staff/orders/aftercare", payload);
          return { status: 200, detail };
        }
        catch (error)
        {
          return { status: error.status, code: error.code };
        }
      }, { order: order.orderNo, version, action, reason: "Pengujian keputusan staf lokal.", ...extra });
      const moveOrder = (order, action, version, extra = {}) => page.evaluate(async (payload) =>
      {
        const detail = await window.RylvaBackend.channel("/staff/auth/config").request("/api/staff/orders/action", payload);
        return detail.version;
      }, { order: order.orderNo, version, action, ...extra });
      const ship = async (order) =>
      {
        const initial = await getPaymentOrder(order.orderId);
        const prepared = await moveOrder(order, "prepare", initial.version);
        return moveOrder(order, "handoff", prepared, { tracking: "RESI-RETUR-FIXTURE" });
      };
      const unpaid = await openCheckout();
      const { file: unpaidFile } = providerPath(unpaid);
      const unpaidState = JSON.parse(fs.readFileSync(unpaidFile, "utf8"));
      fs.writeFileSync(unpaidFile, JSON.stringify({ ...unpaidState, fixture_cancel_unavailable: true }));
      check((await customerAftercare(unpaid, "cancel", 1)).status === 503 && await availableLarge() === 1
        && (await getPaymentOrder(unpaid.orderId)).paymentStatus === "Menunggu",
      "A gateway cancellation failure leaves the order unpaid and its reservation intact");
      fs.writeFileSync(unpaidFile, JSON.stringify(unpaidState));
      await shopper.goto(origin + "/pages/customer/order-detail.html?orderId=" + unpaid.orderId);
      await shopper.waitForSelector('[data-order-action="cancel"]', { visible: true });
      await shopper.click('[data-order-action="cancel"]');
      await shopper.waitForSelector("#order-reason", { visible: true });
      await shopper.type("#order-reason", "Batal setelah gateway menutup pembayaran uji.");
      await shopper.click("#order-submit");
      await shopper.waitForFunction(() => document.querySelector("#order-root")?.textContent.includes("Pesanan dibatalkan"));
      check((await getPaymentOrder(unpaid.orderId)).paymentStatus === "Dibatalkan" && await availableLarge() === 2,
        "The customer can cancel QRIS and release one reservation only after the gateway closes it");
      await shopper.goBack({ waitUntil: "domcontentloaded" });
      await shopper.waitForFunction(() => document.getElementById("checkout-result-title")?.textContent === "Pesanan dibatalkan");
      check(await shopper.$eval(".checkout-result", (result) =>
        result.querySelectorAll('[data-status="Dibatalkan"]').length === 2
        && !result.querySelector(".checkout-payment-panel, .checkout-payment-fallback")),
      "Back navigation shows cancellation and removes the old QRIS payment instructions");

      const codToCancel = await openCheckout("cod");
      const codCancelled = await customerAftercare(codToCancel, "cancel", 1);
      check(codCancelled.status === 200 && codCancelled.detail.orderStatus === "Dibatalkan" && await availableLarge() === 2
        && codCancelled.detail.refunds.length === 0 && (await customerAftercare(codToCancel, "cancel", 1)).status === 409,
      "Cancelling an unprepared COD order reverses the original stock entry once without creating a refund");

      const cancellation = await customerAftercare(online, "cancel", paid.version);
      check(cancellation.status === 200 && cancellation.detail.paymentStatus === "Refund Diproses" && await availableLarge() === 3
        && cancellation.detail.refunds[0]?.amount === online.totalAmount,
      "Cancelling a paid unprepared order restores stock and queues a full refund including shipping");
      const refundCheck = await staffAftercare(online, "check-refund", cancellation.detail.version);
      const { file: refundFile } = providerPath(online);
      const refundProvider = JSON.parse(fs.readFileSync(refundFile, "utf8"));
      check(refundCheck.status === 200 && refundCheck.detail.refunds[0]?.status === "Diproses"
        && refundProvider.fixture_refund_posts === 1, "A provider acknowledgement is processed without claiming the funds were returned");
      await staffAftercare(online, "check-refund", refundCheck.detail.version);
      check(JSON.parse(fs.readFileSync(refundFile, "utf8")).fixture_refund_posts === 1,
        "Repeating the refund operation does not submit a second refund");
      const [providerRefund] = refundProvider.refunds;
      const confirmedAt = "2026-12-03 15:30:00";
      fs.writeFileSync(refundFile, JSON.stringify({ ...refundProvider, refunds: [
        { ...providerRefund, refund_key: "unassociated-key", bank_confirmed_at: confirmedAt }
      ] }));
      check((await notify(online, "refund")).ok && (await getPaymentOrder(online.orderId)).refunds[0]?.status === "Diproses",
        "A confirmed provider refund with an unrelated key cannot settle the application's refund record");
      fs.writeFileSync(refundFile, JSON.stringify({ ...refundProvider, refunds: [{ ...providerRefund, bank_confirmed_at: confirmedAt }] }));
      check((await notify(online, "refund")).ok && (await notify(online, "refund")).ok
        && (await getPaymentOrder(online.orderId)).paymentStatus === "Dikembalikan Penuh" && await availableLarge() === 3,
      "Matched confirmation and replay settle the exact refund without changing stock again");

      const codReturn = await openCheckout("cod");
      const shipped = await ship(codReturn);
      const holding = await customerAftercare(codReturn, "requestCancel", shipped);
      check(holding.status === 200 && holding.detail.cancellationRequest?.status === "Diajukan"
        && (await staffAftercare(codReturn, "return-saleable", holding.detail.version)).status === 409 && await availableLarge() === 2,
      "A shipped cancellation becomes a request and cannot restore stock before the package returns");
      const received = await staffAftercare(codReturn, "return-received", holding.detail.version, { evidence: photo });
      check(received.status === 200 && received.detail.shipping === "returned" && await availableLarge() === 2,
        "Receiving the return with evidence records it while stock remains unchanged until inspection");
      const inspected = await staffAftercare(codReturn, "return-saleable", received.detail.version);
      check(inspected.status === 200 && inspected.detail.status === "cancelled" && await availableLarge() === 3
        && (await staffAftercare(codReturn, "return-saleable", received.detail.version)).status === 409,
      "A saleable inspection adds stock exactly once and closes the cancelled order");
      const damaged = await openCheckout("cod");
      const damagedShipped = await ship(damaged);
      const damagedReceived = await staffAftercare(damaged, "return-received", damagedShipped, { evidence: photo });
      const damagedResult = await staffAftercare(damaged, "return-damaged", damagedReceived.detail.version);
      check(damagedResult.status === 200 && damagedResult.detail.shipping === "returned" && await availableLarge() === 2,
        "A damaged returned item produces no stock credit");

      const onlineReturn = await openCheckout("wallet");
      await shopper.waitForSelector('#checkout-snap[data-fixture-snap="auto"]:not([hidden])');
      check(onlineReturn.paymentMethod === "E_WALLET" && await shopper.$eval("#checkout-result-title", (title) =>
        title.textContent === "Selesaikan pembayaran") && await shopper.$eval("#checkout-payment-title", (title) =>
        title.textContent === "E-Wallet") && await shopper.$eval(".checkout-result", (result) =>
        !/sandbox|midtrans|simulasi/i.test(result.textContent)),
      "A wallet order embeds payment instructions in the checkout with customer-facing labels");
      const { file: walletFile } = providerPath(onlineReturn);
      const walletProvider = JSON.parse(fs.readFileSync(walletFile, "utf8"));
      check(walletProvider.payment_type === "qris", "The provider reports a wallet paid by scanning as QRIS");
      fs.writeFileSync(walletFile, JSON.stringify({ ...walletProvider, transaction_status: "settlement", status_code: "200" }));
      await shopper.bringToFront();
      const walletPage = await shopper.evaluate(() => performance.timeOrigin);
      await shopper.evaluate(() => window.reportFixturePayment());
      await shopper.waitForFunction(() => document.getElementById("checkout-result-title")?.textContent === "Pembayaran berhasil");
      check((await getPaymentOrder(onlineReturn.orderId)).paymentStatus === "Berhasil" && await shopper.evaluate((origin) =>
        performance.timeOrigin === origin && !document.getElementById("checkout-snap"), walletPage),
      "A wallet success callback verifies the QRIS settlement on the server and updates the same page without a webhook");
      check((await notify(onlineReturn, "settlement")).ok && await availableLarge() === 1,
        "Replaying the wallet settlement preserves the single stock deduction before shipment");
      const onlineShipped = await ship(onlineReturn);
      const onlineReceived = await staffAftercare(onlineReturn, "return-received", onlineShipped, { evidence: photo });
      const onlineInspected = await staffAftercare(onlineReturn, "return-saleable", onlineReceived.detail.version);
      const onlineStatus = await getPaymentOrder(onlineReturn.orderId);
      const refundAmount = onlineStatus.subtotalAmount;
      check(onlineInspected.status === 200 && onlineStatus.refunds[0]?.status === "Diajukan"
        && onlineStatus.refunds[0]?.amount === refundAmount && refundAmount < onlineReturn.totalAmount
        && await availableLarge() === 2, "A saleable wallet return restores stock and proposes only the product subtotal for refund");
      check((await staffAftercare(onlineReturn, "approve-refund", onlineInspected.detail.version)).status === 403,
        "The staff member who inspected the return cannot approve their refund request");

      const reviewerContext = await browser.createBrowserContext();
      const reviewer = await reviewerContext.newPage();
      try
      {
        await reviewer.goto(origin + "/pages/auth/staff-login.html");
        await reviewer.waitForFunction(() => Boolean(window.RylvaBackend));
        const code = runPhp("tests/fixtures/auth-control.php", ["totp"], environment).trim();
        const authenticated = await reviewer.evaluate(async ({ password, code }) =>
        {
          const client = window.RylvaBackend.channel("/staff/auth/config");
          const result = await client.request("/staff/auth/login", { email: "admin@auth.example.test", password });
          if (result.outcome !== "mfaRequired")
          {
            return false;
          }
          return (await client.request("/staff/auth/mfa", { code })).outcome === "authenticated";
        }, { password: fixture.password, code });
        check(authenticated, "The independent refund reviewer signs in through the staff MFA flow");
        const approved = await staffAftercare(onlineReturn, "approve-refund", onlineInspected.detail.version, {}, reviewer);
        check(approved.status === 200 && approved.detail.refunds[0]?.status === "Disetujui",
          "A different MFA-verified staff account can approve the partial refund");
      }
      finally
      {
        await reviewerContext.close();
      }

      const refundJob = pollFixturePayments();
      const { file: partialFile } = providerPath(onlineReturn);
      const partialProvider = JSON.parse(fs.readFileSync(partialFile, "utf8"));
      check(refundJob.refundsChecked === 1 && partialProvider.refunds?.length === 1,
        "The scheduled refund worker sends the approved partial refund once to the fixture gateway");
      fs.writeFileSync(partialFile, JSON.stringify({ ...partialProvider, refunds: [
        { ...partialProvider.refunds[0], bank_confirmed_at: confirmedAt }
      ] }));
      check((await notify(onlineReturn, "partial_refund")).ok
        && (await getPaymentOrder(onlineReturn.orderId)).paymentStatus === "Dikembalikan Sebagian" && await availableLarge() === 2,
      "Provider confirmation settles the partial refund without refunding shipping or changing stock twice");
      const reviewOrder = await openCheckout();
      const { file: reviewFile, reference } = providerPath(reviewOrder);
      const providerRecord = JSON.parse(fs.readFileSync(reviewFile, "utf8"));
      fs.writeFileSync(reviewFile, JSON.stringify({ ...providerRecord, gross_amount: (reviewOrder.totalAmount - 100) + ".00" }));
      check((await notify(reviewOrder, "settlement")).ok, "A valid provider event with a mismatched amount enters reconciliation");
      const getQueue = () => page.evaluate((q) =>
        window.RylvaBackend.request("/api/superadmin/payment-reconciliation?q=" + encodeURIComponent(q)), reviewOrder.orderNo);
      const { items } = await getQueue();
      check(items.length === 1 && items[0].case === "PH_03" && items[0].verified === reviewOrder.totalAmount - 100,
        "Reconciliation shows the actual discrepancy from the transaction attempt");
      const reviewPage = await page.browserContext().newPage();
      const reviewErrors = [];
      reviewPage.on("pageerror", (error) => reviewErrors.push(error.message));
      try
      {
        await reviewPage.goto(origin + "/pages/superadmin/payment-reconciliation.html", { waitUntil: "domcontentloaded" });
        await reviewPage.waitForSelector(".review-table tbody tr", { timeout: 10000 });
        const canOpen = await reviewPage.evaluate((number) =>
        {
          const row = [...document.querySelectorAll(".review-table tbody tr")].find((item) => item.textContent.includes(number));
          row?.querySelector("button").click();
          return Boolean(row);
        }, reviewOrder.orderNo);
        await reviewPage.waitForFunction(() => document.body.textContent.includes("Rincian pemeriksaan"), { timeout: 10000 });
        check(canOpen, "SuperAdmin can open the reconciliation detail for an actual payment discrepancy");
      }
      catch (error)
      {
        const status = await reviewPage.evaluate(() => ({ session: document.documentElement.dataset.staffSession,
          note: document.querySelector("#support-root [role=status]")?.textContent }));
        throw new Error(error.message + ": " + JSON.stringify({ status, reviewErrors }));
      }
      finally
      {
        await reviewPage.close();
      }
      const recheck = () => page.evaluate(({ id, reference }) =>
        window.RylvaBackend.channel("/staff/auth/config").request("/api/superadmin/payment-reconciliation/verify",
          { id, reference, reason: "Pemeriksaan pembayaran uji dari dasbor gateway." }), { id: items[0].id, reference });
      check((await recheck()).paymentStatus === "PERLU_DITINJAU", "Rechecking a mismatch does not release the order");
      const mismatch = JSON.parse(fs.readFileSync(reviewFile, "utf8"));
      fs.writeFileSync(reviewFile, JSON.stringify({ ...mismatch, gross_amount: reviewOrder.totalAmount + ".00" }));
      check((await recheck()).orderStatus === "SIAP_DIPROSES" && (await getQueue()).items.length === 0,
        "A matching gateway recheck restores an active reservation once and closes the case");
      runPhp("tests/fixtures/auth-control.php", ["reset-checkout-test-limit"], environment);
      const manualOrder = await openCheckout();
      const { file: manualFile } = providerPath(manualOrder);
      const manualRecord = JSON.parse(fs.readFileSync(manualFile, "utf8"));
      fs.writeFileSync(manualFile, JSON.stringify({ ...manualRecord, gross_amount: (manualOrder.totalAmount - 100) + ".00" }));
      check((await notify(manualOrder, "settlement")).ok, "The second payment discrepancy enters the manual review flow");
      runPhp("tests/fixtures/auth-control.php", ["recovery-owner"], environment);
      const manual = JSON.parse(runPhp("tests/integration/manual-payment-evidence.php", [manualOrder.orderNo], environment));
      check(manual.passed && (await getPaymentOrder(manualOrder.orderId)).paymentStatus === "Berhasil",
        "A fresh second SuperAdmin confirmation applies manual evidence and the maker cannot self-approve");
      const production = JSON.parse(runPhp("tests/integration/checkout-production.php", [], environment));
      check(production.passed && production.count >= 12 && production.networkRequestsMade === 0,
        `Production-mode Checkout, QRIS, stock, invoice, cancellation and refund passed ${production.count} fixture checks`);
    }
    check(errors.length === 0, "No JavaScript exceptions occur during catalog, checkout and order flows");
    const screenshots = realSandbox ? 9 : 11;
    fs.writeFileSync(path.join(output, "summary.json"), JSON.stringify({ passed: true, engine,
      count: checks.length, checks, errors, screenshots, realProvidersUsed: realSandbox, hostingOperations: 0 }, null, 2));
    console.log(JSON.stringify({ passed: true, engine, count: checks.length, screenshots }));
  }
  catch (error)
  {
    const selection = await checkoutPage?.evaluate(() =>
    {
      const content = (selector) => document.querySelector(selector)?.textContent.trim();
      return { path: location.pathname, notice: content("#checkout-notice") || content("#cart-notice"),
        help: content("#checkout-submit-help") || content("#cart-checkout-help"),
        status: content(".checkout-quote-status"), state: content("#checkout-state-title"),
        stateMessage: content("#checkout-state-title + p") };
    }).catch(() => undefined);
    fs.writeFileSync(path.join(output, "failure.json"), JSON.stringify({ checks, checkoutErrors, selection }, null, 2));
    console.error(JSON.stringify({ completed: checks.slice(-4), checkoutErrors, selection }));
    throw error;
  }
  finally
  {
    await browser?.close();
    if (server)
    {
      await stopServer();
    }
  }
}

verify().catch((error) =>
{
  console.error(error.stack);
  process.exitCode = 1;
});
