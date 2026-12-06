"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { pathToFileURL } = require("node:url");
const { runPhp, php, environment: phpEnvironment } = require("./catalog-test-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptHtml, adaptJavaScript } = require("../maintenance/prepare-query-routing.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const queryMode = !process.argv.includes("--direct");
const reviewAuth = process.argv.includes("--review-auth")
  ? { username: "local-reviewer", password: "fixture-catalog-access" }
  : null;
const reviewHeaders = reviewAuth
  ? { Authorization: "Basic " + Buffer.from(reviewAuth.username + ":" + reviewAuth.password).toString("base64") }
  : {};

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { ...phpEnvironment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile, BACKEND_ENABLED: "true",
    DB_HOST: "127.0.0.1", DB_PORT: String(fixture.connection.port), DB_NAME: fixture.database,
    DB_USER: fixture.connection.user, DB_PASSWORD: fixture.connection.password };
  runPhp("tests/integration/products.php", ["--seed"], environment);
  runPhp("tests/integration/public-catalog.php", ["--seed"], environment);
  const seed = JSON.parse(fs.readFileSync(path.join(fixture.directory, "public-catalog-fixture.json"), "utf8"));
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logicalPath) =>
  {
    const logical = new URL(logicalPath, origin);
    if (!queryMode)
    {
      return logical.href;
    }
    const target = new URL("/index.php", origin);
    target.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => target.searchParams.append(key, value));
    return target.href;
  };
  for (const file of fs.readdirSync(path.join(root, "public/assets/js"), { recursive: true, withFileTypes: true }))
  {
    if (!file.isFile() || !file.name.endsWith(".js") || file.name === "query-routing.js")
    {
      continue;
    }
    const source = path.join(file.parentPath || file.path, file.name);
    const target = path.join(fixture.directory, "query", path.relative(path.join(root, "public"), source));
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(source, "utf8")));
  }
  const pages = ["home", "catalog", "category", "new-collection", "special-offers", "product-detail"];
  for (const page of pages)
  {
    const logicalPath = "/pages/public/" + page + ".html";
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(root, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  {
    cwd: root, windowsHide: true, stdio: "ignore",
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: String(queryMode),
      ...(reviewAuth ? { RYLVA_CATALOG_FIXTURE_REVIEW_AUTHORIZATION: reviewHeaders.Authorization } : {}) }
  });
  const output = path.join(root, "storage/reports/foundation/public-catalog", engine,
    (queryMode ? "query" : "direct") + (reviewAuth ? "-review-auth" : ""));
  fs.mkdirSync(output, { recursive: true });
  const checks = [];
  const errors = [];
  let browser;
  let page;
  let failNext = null;
  let posts = 0;
  const check = (passed, label) =>
  {
    if (!passed)
    {
      throw new Error(label);
    }
    checks.push(label);
  };
  const readyList = async (expected = null) => page.waitForFunction((expected) =>
    document.getElementById("catalog-products")?.getAttribute("aria-busy") === "false"
      && (expected === null || document.getElementById("catalog-result-count")?.textContent.includes(expected)), {}, expected);
  const go = async (path) => page.goto(route(path), { waitUntil: "networkidle0" });
  const readApi = async (path) =>
  {
    const response = await fetch(route(path), { headers: reviewHeaders });
    return { status: response.status, headers: response.headers, data: await response.json() };
  };
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        if ((await fetch(route("/api/catalog"), { headers: reviewHeaders, signal: AbortSignal.timeout(1000) })).ok)
        {
          break;
        }
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    const response = await readApi("/api/catalog");
    check(response.status === 200 && response.data.total === 10, "Visitors without a customer session can read the database catalog");
    check(!response.headers.has("set-cookie") && response.headers.get("cache-control") === "no-store", "The public JSON route creates no session and avoids stale price caching");
    check((await readApi("/api/staff/products")).status === 401, "Public catalog access does not grant staff permissions");
    check((await readApi("/api/catalog?sort=DROP-TABLE")).status === 422, "Invalid server sort fields are rejected");
    check((await readApi("/catalog/image?key=" + seed.privatePhotoKey)).status === 401,
      "Photos linked only to inactive or scheduled products are not public");
    browser = await runtime.launch({ headless: true, pipe: true, protocolTimeout: 30000 });
    page = await browser.newPage();
    page.setDefaultTimeout(20000);
    await page.setRequestInterception(true);
    page.on("pageerror", (error) => errors.push(error.message));
    page.on("request", (incoming) =>
    {
      const url = new URL(incoming.url());
      if (incoming.method() === "POST") posts++;
      if (url.origin !== origin && !["file:", "data:", "blob:"].includes(url.protocol))
      {
        incoming.respond({ status: 200, contentType: "application/javascript", body: "" });
        return;
      }
      if (failNext && (url.searchParams.get("route") || url.pathname) === "/api/catalog")
      {
        const failure = failNext;
        failNext = null;
        incoming.respond(failure === "review"
          ? { status: 401, contentType: "text/plain", body: "Masuk dengan akun peninjau staging." }
          : { status: 503, contentType: "application/json",
            body: JSON.stringify({ error: { code: "CATALOG_UNAVAILABLE", message: "Gangguan fixture lokal." } }) });
        return;
      }
      incoming.continue();
    });
    if (reviewAuth)
    {
      await page.authenticate(reviewAuth);
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await go("/pages/public/catalog.html");
    await readyList("10 produk");
    if (reviewAuth)
    {
      const omitted = await page.evaluate(async (url) =>
      {
        const rejected = await fetch(url, { credentials: "omit", cache: "no-store" });
        return { status: rejected.status, text: await rejected.text() };
      }, route("/api/catalog"));
      check(omitted.status === 401 && omitted.text.includes("Masuk dengan akun peninjau"),
        "The review gate rejects a browser that omits its HTTP Basic credentials");
    }
    check(await page.$$eval(".home-product", (items) => items.length === 6), "Catalog renders the first real server page");
    check(await page.$$eval('.storefront-categories [data-storefront-category]', (links) => links.length >= 6
      && links.every((link) => !link.hidden && (link.href.includes("domain=") || link.href.includes("q=terrarium")))),
      "The complete approved category navigation remains visible and points to bounded catalog filters");
    check(await page.$eval(".storefront-category-links", (element) => element.scrollWidth <= element.clientWidth + 1),
      "All desktop navigation labels fit without clipping at 1440 pixels");
    check(await page.$eval('[data-storefront-category="nutrients"]', (link) => link.href.includes("domain=PUPUK_DAN_PERAWATAN")),
      "Fertilizer navigation uses its own category group rather than planting media");
    check(!await page.$eval("#catalog-products", (element) => /Monstera Deliciosa|RAHASIA/.test(element.textContent)), "No example or unpublished products leak into the live grid");
    await page.$eval(".home-product img", (image) => image.scrollIntoView({ block: "center" }));
    const photoStatus = await page.$eval(".home-product img", async (image) =>
    {
      const response = await fetch(image.src);
      return { status: response.status, type: response.headers.get("content-type"), path: new URL(image.src).pathname };
    });
    check(photoStatus.status === 200 && photoStatus.type === "image/webp", "Photo route status: " + JSON.stringify(photoStatus));
    await page.waitForFunction(() => document.querySelector(".home-product img")?.naturalWidth > 0);
    check(await page.$eval(".home-product img", (image) => image.complete && image.naturalWidth > 0), "Database photos load using the selected routing mode");
    check(await page.$eval("[data-home-add]", (button) => getComputedStyle(button).display !== "none"),
      "Product cart controls retain the approved design");
    check(await page.$$eval('header [data-storefront-page="Wishlist"], header [data-storefront-page="Keranjang"]',
      (buttons) => buttons.length === 2 && buttons.every((button) => button.getClientRects().length)),
      "Wishlist and cart remain visible in the public header");
    await page.click('[data-home-save="tanaman-katalog-13"]');
    await page.waitForFunction(() => document.querySelector('[data-home-save="tanaman-katalog-13"]').getAttribute("aria-pressed") === "true");
    check(await page.$eval("#catalog-feedback", (element) => element.textContent.includes("disimpan")),
      "Wishlist saves the actual database product with explicit guest feedback");
    check(await page.$eval('[data-home-add="tanaman-katalog-13"]', (element) => element.disabled),
      "The existing cart control stays visible and disabled in the read-only catalog");
    await go("/pages/public/catalog.html?saved=1");
    await readyList("1 dari 1");
    check(await page.$eval("h1", (element) => element.textContent === "Wishlist")
      && await page.$eval(".home-product", (element) => element.textContent.includes("Tanaman Dua Varian")),
      "Opening the saved list preserves actual database product identities");
    await page.click('[data-home-save="tanaman-katalog-13"]');
    await readyList("0 produk");
    check(await page.$eval("#catalog-products", (element) => element.textContent.includes("Wishlist masih kosong")),
      "Removing the last saved item produces an empty Wishlist rather than unrelated demo products");
    await go("/pages/public/catalog.html");
    await readyList("10 produk");
    await page.click('[data-catalog-action="load-more"]');
    await readyList("10 dari 10");
    check(await page.$$eval(".home-product", (items) => items.length === 10 && new Set(items.map((item) => item.dataset.productId)).size === 10), "Load more appends actual products without duplication");
    await go("/pages/public/catalog.html?loaded=10");
    await readyList("10 dari 10");
    check(await page.$$eval(".home-product", (items) => items.length === 10), "Saved list context restores additional server pages");
    await page.type("#storefront-search-input", "PUBLIC-V-1");
    await readyList("1 dari 1");
    check(await page.$eval("#catalog-products", (element) => element.textContent.includes("Tanaman Dua Varian")), "Search uses real variant SKUs");
    await page.click('[data-catalog-action="reset"]');
    await readyList("10 produk");
    await page.select(`[name="attributes[${seed.attributeId}]"]`, String(seed.options[1].id));
    await readyList("1 dari 1");
    check(await page.$eval("#catalog-products .home-price", (element) => /40.000/.test(element.textContent)), "Attribute results display the matching SKU price");
    await page.click('[data-home-detail="tanaman-katalog-13"]');
    await page.waitForSelector("#product-title");
    check(await page.$eval("#product-title", (element) => element.textContent === "Tanaman Dua Varian"), "Catalog opens the persisted product detail");
    await page.waitForSelector("#product-shipping", { visible: true });
    check(await page.$eval("#product-shipping button[type='submit']", (button) => button.disabled)
      && await page.$eval("#product-shipping-help", (hint) => hint.textContent.includes("belum tersedia")),
    "Live product detail displays the shipping form and reports a disabled provider honestly");
    check(await page.$eval('[data-storefront-category="plants"]', (link) => !link.hidden && link.href.includes("domain=TANAMAN_HIAS")),
      "Detail navigation preserves the same complete category groups");
    if (queryMode)
    {
      check(await page.$eval('meta[name="robots"]', (element) => !element.content.includes("noindex"))
        && await page.$eval('link[rel="canonical"]', (element) => element.href.includes("product=tanaman-katalog-13") && !element.href.includes("variant=")),
        "Server metadata indexes the real product identity without transient variant parameters");
    }
    check(await page.$$eval("#product-variant option", (items) => items.length === 2), "Only the actual active SKU choices are shown");
    const specifications = () => page.$$eval(".product-specifications > div", (rows) => rows.slice(0, 2)
      .map((row) => row.querySelector("dt").textContent + " " + row.querySelector("dd").textContent));
    await page.select("#product-variant", String(seed.variantIds[0]));
    check((await specifications()).join("|") === "SKU: PUBLIC-V-0|Satuan: Pot",
      "The detail clearly labels the selected SKU and unit");
    await page.select("#product-variant", String(seed.variantIds[1]));
    check((await specifications()).join("|") === "SKU: PUBLIC-V-1|Satuan: Pcs",
      "Changing the variant updates the SKU and capitalized unit label");
    check(await page.$eval(".product-price", (element) => /40.000/.test(element.textContent))
      && await page.$eval(".product-stock", (element) => /7/.test(element.textContent)), "Changing a variant updates its price and stock together");
    check(await page.$eval(".product-care", (element) => element.textContent.includes("kelembapan")), "Detail displays the saved care instructions");
    check(!await page.$eval(".product-photo-caption", (element) => element.textContent.includes("contoh")), "Real product photos are not described as sample images");
    for (const width of [320, 390, 1440])
    {
      await page.setViewport({ width, height: 1000 });
      await page.evaluate(() => document.activeElement?.blur());
      await page.screenshot({ path: path.join(output, "detail-" + width + ".png"), fullPage: true });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "Detail fits viewport " + width);
      check(await page.$eval(".product-discount", (badge) => badge.getBoundingClientRect().width > 0
        && parseFloat(getComputedStyle(badge).fontSize) === 14
        && badge.getAttribute("aria-label") === "Diskon 33 persen"), "Compact discount badge stays legible at " + width);
      await go("/pages/public/catalog.html");
      await readyList("10 produk");
      await page.screenshot({ path: path.join(output, "catalog-" + width + ".png"), fullPage: true });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "Catalog fits viewport " + width);
      check(await page.$$eval(".home-product", (items, mobile) => items.every((item) =>
      {
        const stock = item.querySelector(".home-stock").getBoundingClientRect();
        if (mobile)
        {
          const photo = item.querySelector(".home-product-picture").getBoundingClientRect();
          const discount = item.querySelector(".home-product-discount")?.getBoundingClientRect();
          return Math.abs(stock.top - photo.top - 8) <= 1 && Math.abs(photo.right - stock.right - 6) <= 1
            && (!discount || stock.left >= discount.right);
        }
        const title = item.querySelector("h3").getBoundingClientRect();
        return stock.left >= title.right && Math.abs(stock.top - title.top) <= 8;
      }), width <= 600), "Stock badges align with the card layout at " + width);
      check(await page.$eval(".home-product h3 a", (link) => link.getBoundingClientRect().height > 0 && getComputedStyle(link).visibility === "visible"),
        "A visible real detail link remains available at " + width);
      if (width === 320)
      {
        await page.click('[data-catalog-sheet="filter"]');
        await page.waitForSelector("#catalog-sheet[open]");
        await page.evaluate(async () =>
        {
          await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
          await Promise.all(document.getElementById("catalog-sheet").getAnimations({ subtree: true })
            .map((animation) => animation.finished.catch(() => undefined)));
        });
        check(await page.$eval(`[name="attributes[${seed.attributeId}]"]`, (element) => Boolean(element.closest("dialog[open]"))), "The real attribute filter moves into the mobile sheet");
        await page.click('[data-filter-section="attributes"]');
        await page.waitForFunction(() => document.querySelector('[data-filter-section="attributes"]').getAttribute("aria-current") === "true"
          && document.getElementById("catalog-live-attributes").getBoundingClientRect().bottom
            <= document.getElementById("catalog-sheet-scroll").getBoundingClientRect().bottom + 2);
        check(await page.$eval('[data-filter-section="attributes"]', (button) => button.getAttribute("aria-current") === "true"),
          "Mobile filter navigation includes the database specification section");
        await page.screenshot({ path: path.join(output, "filter-sheet-320.png"), fullPage: true });
        await page.keyboard.press("Escape");
        await page.waitForFunction(() => !document.getElementById("catalog-sheet").open);
      }
      await go("/pages/public/product-detail.html?product=tanaman-katalog-13&variant=" + seed.variantIds[1]);
      await page.waitForSelector("#product-title");
    }
    await go("/pages/public/special-offers.html");
    await readyList("1 dari 1");
    check(await page.$$eval(".home-product", (items) => items.length === 1), "Offers contain only currently discounted SKUs");
    check(!await page.$(".policy-banner") && await page.$eval("h1#catalog-title", (element) => element.textContent === "Promo Spesial"),
      "Offers use a compact catalog heading instead of an added hero banner");
    check(await page.$eval(".home-product-discount", (element) => element.textContent.includes("33%"))
      && await page.$eval(".home-original-price", (element) => element.textContent.includes("60.000")),
      "Promo cards show the real discount and struck original price");
    await page.screenshot({ path: path.join(output, "offers-1440.png"), fullPage: true });
    await go("/pages/public/new-collection.html");
    await readyList("10 produk");
    check(await page.$eval(".home-product h3", (element) => element.textContent === "Tanaman Dua Varian"), "New collection uses real creation order");
    check(!await page.$(".policy-banner"), "New collection also keeps the compact catalog heading");
    await go("/pages/public/category.html?domain=MEDIA_TANAM");
    await readyList("0 produk");
    check(await page.$eval("#catalog-title", (element) => element.textContent === "Media Tanam")
      && await page.$$eval(".home-product", (items) => items.length === 0),
      "An empty category group stays navigable and never falls back to unrelated products");
    await go("/pages/public/category.html?category=produk-test");
    await readyList("10 produk");
    check(await page.$eval("#catalog-title", (element) => element.textContent === "Kategori Produk Uji"), "Category landing reads its title from the database");
    await go("/pages/public/category.html");
    await page.waitForSelector("#category-directory a");
    check(await page.$$eval("#category-directory a", (items) => items.length === 1 && items[0].textContent === "Kategori Produk Uji"), "Category directory contains database definitions only");
    await page.screenshot({ path: path.join(output, "categories-1440.png"), fullPage: true });
    await go("/pages/public/home.html");
    await page.waitForSelector("#home-trending .home-product");
    check(await page.$eval("#home-trending", (element) => element.textContent.includes("Tanaman Dua Varian")), "Home collections use the same database products");
    check(await page.$eval("#home-trending-title", (element) => !element.textContent.includes("Minggu")), "Home does not claim an unmeasured weekly trend");
    check(await page.$$eval(".home-category", (items) => items.filter((item) => item.getClientRects().length).length === 8)
      && await page.$eval('.home-category[data-home-collection="indoor"] .home-category-title', (element) => element.textContent.includes("Indoor")),
      "All eight approved illustrated home categories remain intact");
    check(await page.$eval(".home-offers", (element) => getComputedStyle(element).display === "none"), "Static example price promotions are hidden in the live home page");
    await page.screenshot({ path: path.join(output, "home-1440.png"), fullPage: true });
    failNext = "service";
    await go("/pages/public/catalog.html?q=PUBLIC-V");
    await page.waitForSelector('[data-catalog-action="retry"]');
    check(await page.$eval("#storefront-search-input", (input) => input.value === "PUBLIC-V"), "A failed catalog read preserves the URL search");
    await page.click('[data-catalog-action="retry"]');
    await readyList("1 dari 1");
    check(await page.$$eval(".home-product", (items) => items.length === 1), "Retry reads the same filters without falling back to example data");
    failNext = "review";
    await go("/pages/public/catalog.html");
    await page.waitForSelector('[data-catalog-action="retry"]');
    check(await page.$eval("#catalog-feedback", (element) => element.textContent.includes("akun peninjau hosting")),
      "A plain-text review login response shows a recovery message instead of a JSON parser error");
    runPhp("tests/integration/public-catalog.php", ["--hide"], environment);
    await go("/pages/public/product-detail.html?product=tanaman-katalog-13");
    await page.waitForSelector(".product-state h1");
    check(await page.$eval(".product-state", (element) => element.textContent.includes("tidak ditemukan")), "An already-open product URL stops exposing a newly inactive product");
    check((await readApi("/api/catalog/product?slug=tanaman-katalog-13")).status === 404, "The product API enforces the same inactive visibility rule");
    check(posts === 0, "Browsing sends no commerce, account or stock mutation requests");
    check(errors.length === 0, "No JavaScript exceptions occur across all six public pages");
    const sources = ["src/Domain/Catalog/PublicCatalogQuery.php", "src/Domain/Catalog/PublicCatalogRepository.php", "src/Http/PageMetadata.php",
      "src/Http/Controllers/PublicStore/CatalogController.php", "src/Http/Controllers/PublicStore/ProductDetailController.php",
      "src/Http/Controllers/Staff/ProductAdminController.php", "config/routes.php",
      "public/assets/js/storefront/public-catalog-adapter.js", "public/assets/js/storefront/public-catalog.js",
      "public/assets/js/storefront/product-detail.js", "public/assets/js/storefront/homepage.js", "public/assets/css/storefront/public-catalog.css",
      "public/assets/css/storefront/homepage.css", "public/assets/css/storefront/storefront-shell.css",
      "public/assets/js/storefront/wishlist-preview-repository.js",
      "public/assets/js/storefront/catalog-controls.js",
      "public/assets/js/storefront/storefront-product-card.js", "public/assets/js/storefront/storefront-product-navigation.js",
      ...pages.map((page) => "public/pages/public/" + page + ".html")];
    const sourceHashes = Object.fromEntries(sources.map((file) => [file, crypto.createHash("sha256").update(fs.readFileSync(path.join(root, file))).digest("hex")]));
    fs.writeFileSync(path.join(output, "summary.json"), JSON.stringify({ passed: true, engine, queryMode, count: checks.length, checks,
      errors, posts, screenshots: 10, sourceHashes, hostingOperations: 0, realProvidersUsed: false }, null, 2));
    if (fs.existsSync(path.join(output, "failure.json"))) fs.unlinkSync(path.join(output, "failure.json"));
    console.log(JSON.stringify({ passed: true, engine, queryMode, count: checks.length, screenshots: 10 }));
  }
  catch (error)
  {
    const state = await page?.evaluate(() => ({ title: document.title, feedback: document.getElementById("catalog-feedback")?.textContent,
      count: document.getElementById("catalog-result-count")?.textContent,
      filter: { active: document.querySelector('[data-filter-section][aria-current="true"]')?.dataset.filterSection,
        scroll: document.getElementById("catalog-sheet-scroll")?.scrollTop,
        height: document.getElementById("catalog-sheet-scroll")?.scrollHeight },
      content: document.querySelector("main")?.textContent.slice(-400) })).catch(() => ({}));
    fs.writeFileSync(path.join(output, "failure.json"), JSON.stringify({ error: error.message, checks, errors, state }, null, 2));
    throw error;
  }
  finally
  {
    await browser?.close();
    server.kill();
    if (server.exitCode === null) await new Promise((resolve) => server.once("exit", resolve));
  }
}
verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
