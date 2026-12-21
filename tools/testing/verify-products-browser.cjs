"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { pathToFileURL } = require("node:url");
const { spawn } = require("node:child_process");
const { runPhp, php, environment: phpEnvironment } = require("./catalog-test-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptHtml, adaptJavaScript } = require("../maintenance/prepare-query-routing.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const cliImages = process.argv.includes("--cli-images");

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { ...phpEnvironment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const seedResult = JSON.parse(runPhp("tests/integration/products.php", ["--seed"], environment));
  const seed = JSON.parse(fs.readFileSync(seedResult.catalogFile, "utf8"));
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logicalPath) =>
  {
    const logical = new URL(logicalPath, origin);
    const result = new URL("/index.php", origin);
    result.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => result.searchParams.append(key, value));
    return result.href;
  };
  const output = path.join(root, "storage/reports/foundation/products", engine, cliImages ? "browser-cli-images" : "browser");
  fs.mkdirSync(output, { recursive: true });
  for (const file of fs.readdirSync(path.join(root, "public/assets/js"), { recursive: true, withFileTypes: true }))
  {
    if (file.isFile() && file.name.endsWith(".js") && file.name !== "query-routing.js")
    {
      const source = path.join(file.parentPath || file.path, file.name);
      const target = path.join(fixture.directory, "query", path.relative(path.join(root, "public"), source));
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(source, "utf8")));
    }
  }
  for (const logicalPath of ["/pages/staff/products.html", "/pages/staff/categories-attributes.html", "/pages/auth/staff-login.html"])
  {
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(root, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const serverOptions = cliImages ? ["-d", "disable_functions=imagewebp"] : [];
  const server = spawn(php, [...serverOptions, "-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  {
    cwd: root, windowsHide: true, stdio: "ignore",
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }
  });
  let browser;
  let page;
  let badCsrf = false;
  let failSave = false;
  let failReadAfterSave = false;
  let failNextRead = false;
  let writes = 0;
  let dialogs = 0;
  const checks = [];
  const errors = [];
  const check = (passed, label) =>
  {
    if (!passed)
    {
      throw new Error(label);
    }
    checks.push(label);
  };
  const api = (target, endpoint, input = null) => target.evaluate(async ({ endpoint, input }) =>
  {
    window.catalogTestClient ||= window.RylvaBackend.channel("/staff/auth/config");
    try
    {
      return { status: 200, data: await window.catalogTestClient.request(endpoint, input) };
    }
    catch (error)
    {
      return { status: error.status, code: error.code };
    }
  }, { endpoint, input });
  const fill = (values, variant = null) => page.evaluate(({ values, variant }) =>
  {
    const variantFields = ["sku", "price", "weight", "length", "width", "height"];
    for (const [key, value] of Object.entries(values))
    {
      const field = variantFields.includes(key) ? (variant || productDraft.variants[0].id) + "-" + key : key;
      const control = document.getElementById("product-" + field);
      if (!control)
      {
        throw new Error("Missing editor field: " + field);
      }
      control.value = String(value);
      control.dispatchEvent(new Event("input", { bubbles: true }));
    }
  }, { values, variant });
  const searchCombo = async (field, query) =>
  {
    const input = "#product-option-" + field + "-combobox";
    await page.waitForSelector(input + ":not(:disabled)", { visible: true });
    await page.click(input);
    await page.$eval(input, (element) => element.select());
    await page.type(input, query);
    await page.waitForSelector("#product-option-" + field + "-options", { visible: true });
  };
  const waitDetail = async (target = page) => target.waitForFunction(() =>
    document.getElementById("catalog-live-content")?.getAttribute("aria-busy") !== "true"
      && Boolean(document.querySelector('[data-product-live="edit"]')));
  const waitList = async () => page.waitForFunction(() =>
    document.getElementById("catalog-live-content")?.getAttribute("aria-busy") !== "true"
      && Boolean(document.querySelector("#product-search")));
  const save = async () =>
  {
    await page.click("#save-product");
    await waitDetail();
  };
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        if ((await fetch(route("/staff/auth/config"), { signal: AbortSignal.timeout(2000) })).ok)
        {
          break;
        }
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    browser = await runtime.launch({ headless: true, pipe: true, protocolTimeout: 20000 });
    const prepare = async (target) =>
    {
      target.setDefaultTimeout(20000);
      target.on("pageerror", (error) => errors.push(error.message));
      target.on("dialog", async (dialog) =>
      {
        dialogs++;
        await dialog.accept(dialog.type() === "prompt" ? "Penghapusan data uji browser" : undefined);
      });
      await target.setViewport({ width: 1440, height: 1000 });
      await target.setRequestInterception(true);
      target.on("request", (incoming) =>
      {
        const url = new URL(incoming.url());
        if (url.origin !== origin && !["file:", "data:", "blob:"].includes(url.protocol))
        {
          incoming.respond({ status: 200, body: "", contentType: "application/javascript" });
          return;
        }
        const endpoint = url.searchParams.get("route") || url.pathname;
        if (endpoint === "/api/staff/products/save" && incoming.method() === "POST")
        {
          writes++;
          if (badCsrf)
          {
            badCsrf = false;
            incoming.continue({ headers: { ...incoming.headers(), "x-csrf-token": "invalid-fixture-only" } });
            return;
          }
          if (failSave)
          {
            failSave = false;
            incoming.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "CATALOG_UNAVAILABLE", message: "Gangguan fixture lokal." } }) });
            return;
          }
          if (failReadAfterSave)
          {
            failReadAfterSave = false;
            failNextRead = true;
          }
        }
        if (endpoint === "/api/staff/products" && incoming.method() === "GET" && failNextRead)
        {
          failNextRead = false;
          incoming.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "CATALOG_UNAVAILABLE", message: "Gangguan baca fixture lokal." } }) });
          return;
        }
        incoming.continue();
      });
    };
    const context = await browser.createBrowserContext();
    page = await context.newPage();
    await prepare(page);
    await page.goto(route("/pages/auth/staff-login.html"));
    await page.waitForFunction(() => Boolean(window.RylvaBackend));
    check((await api(page, "/api/staff/products")).status === 401, "Anonymous requests cannot read the staff catalog");
    await api(page, "/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    check((await api(page, "/api/staff/products")).status !== 200, "Staff MFA remains mandatory");
    check((await api(page, "/staff/auth/mfa", { code: control("totp"), method: "totp", captchaToken: "local-fixture-staff-mfa" })).data?.outcome === "authenticated", "The fixture establishes a real staff MFA session");
    await page.goto(route("/pages/staff/products.html"));
    await page.waitForSelector('#product-search');
    check((await api(page, "/api/staff/products")).data?.metadata.imageUploadAvailable === true,
      "The staff catalog reports that the configured image processor is available");
    check(await page.$eval("#catalog-live-content", (element) => element.textContent.includes("Belum ada produk")), "Live products start with the database empty state instead of demo products");
    check(await page.$eval(".staff-brand-full", (image) => image.complete && image.naturalWidth > 0 && image.src.endsWith("logo-staff.svg")), "The staff shell uses the official RylVa Green logo with a readable dark wordmark");
    const icons = await page.$$eval("#sidebar-nav a[data-staff-icon]", (links) => links.filter((link) => !link.hidden && getComputedStyle(link).display !== "none")
      .map((link) => link.querySelector("svg path")?.getAttribute("d")));
    check(icons.length >= 12 && new Set(icons).size === icons.length, "Visible navigation items have distinct icons");
    const bottomAligned = await page.evaluate(() =>
    {
      const input = document.querySelector('#product-search').getBoundingClientRect();
      const reset = document.querySelector('#product-filter-toggle').getBoundingClientRect();
      return Math.abs(input.bottom - reset.bottom) <= 1;
    });
    check(bottomAligned, "The approved search and Filter button share the same baseline");
    check(await page.$$eval(".catalog-summary .catalog-stat", (items) => items.length === 4)
      && await page.$$eval(".product-workspaces button", (items) => items.map((item) => item.textContent.trim().replace(/\s+\d+$/, "")).join("|")
        === "Daftar produk|Mutasi stok|Persetujuan stok"),
      "The live page retains the approved four summaries and three workspace tabs");
    check(await page.$$eval("#products-table th", (items) => items.map((item) => item.textContent).join("|")
      === "Produk|Kategori|Harga|Ketersediaan|Penanganan|Katalog|Aksi"),
      "The live table retains the approved seven-column design");
    check(await page.$eval(".catalog-summary", (element) => [...element.querySelectorAll("strong")].every((count) => count.textContent === "0")),
      "Approved summaries use real empty database counts instead of prototype values");
    await page.click('[data-product-live="add"]');
    await page.waitForSelector("#product-editor-form");
    check(await page.$$eval(".product-editor-nav a", (links) => links.map((link) => link.textContent).join("|"))
      === "Informasi|Kategori & atribut|Varian & harga|Foto|Penanganan", "The live editor follows the approved product editor tab order");
    await page.select("#product-type", "fertilizer");
    check(await page.$eval('#edit-variants select[id$="-unit"]', (unit) =>
      unit.value === "pcs" && [...unit.options].some((option) => option.value === "liter")),
    "A fertilizer variant defaults to PCS while keeping its other applicable units");
    await page.select("#product-type", "plant");
    await fill({ name: "Produk Browser", skuName: "Browser", skuSuffix: "RG", description: "Produk yang disimpan melalui PHP.",
      status: "active", price: 10000, weight: 100, length: 10, width: 10, height: 10 });
    await page.$eval("#product-category-" + seed.input.primaryCategory, (control) => control.click());
    const photoInput = await page.$("#product-photo-files");
    await photoInput.uploadFile(seed.photoFile);
    await page.waitForSelector(".product-photo-grid img");
    await page.waitForSelector("#save-product:not(:disabled)");
    const care = [
      ["Penyiraman", "PENYIRAMAN", "Periksa media sebelum menyiram.\nSiram secukupnya."],
      ["Cahaya", "CAHAYA_MATAHARI", "Jaga pencahayaan sesuai kebutuhan produk."],
      ["Panduan hewan peliharaan", "PERINGATAN_TOKSIK", "Jauhkan dari jangkauan hewan."],
      ["Perawatan umum", "INFO_UMUM", "Periksa kondisi tanaman secara berkala."]
    ];
    for (const [index, [title, , text]] of care.entries())
    {
      const add = await page.$('[data-action="add-care"]');
      await add.evaluate((node) => node.scrollIntoView({ block: "center" }));
      await add.click();
      await fill({ ["care-" + index + "-title"]: title, ["care-" + index + "-icon"]: ["water", "sun", "pets", "beginner"][index],
        ["care-" + index + "-text"]: text });
    }
    await save();
    const id = await page.evaluate(() => new URL(location.href).searchParams.get("product"));
    check(Boolean(id), "Product creation returns a persistent database ID");
    const persisted = (await api(page, "/api/staff/products?id=" + id)).data.item;
    check(persisted.sku === "P" + id.padStart(3, "0") + "-PRODUKTEST-BROWSER-RG",
      "Leaving SKU blank in the editor saves the category code, short product name and optional brand code");
    check(persisted.name === "Produk Browser" && persisted.images.length === 1 && persisted.stock.balance === 0, "Photos and product fields persist with zero initial stock");
    const activityTime = new Intl.DateTimeFormat("id-ID",
    {
      dateStyle: "medium",
      timeStyle: "medium",
      timeZone: "Asia/Jakarta"
    });
    const expectedActivity = persisted.history.map(({ waktu_kejadian: utcDateTime }) =>
      activityTime.format(new Date(utcDateTime.replace(" ", "T") + "Z")) + " WIB");
    await page.click('[data-detail-tab="activity"]');
    const displayedActivity = await page.$$eval(".product-panel:not([hidden]) .product-movement-meta",
      (rows) => rows.map((row) => row.textContent));
    check(expectedActivity.length > 0 && JSON.stringify(displayedActivity) === JSON.stringify(expectedActivity),
      "The active product history tab displays UTC audit dates in Jakarta time");
    check(JSON.stringify(persisted.careSections.map((entry) => [entry.title, entry.icon, entry.text])) === JSON.stringify(care)
      && persisted.careSections[0].open && persisted.careSections.slice(1).every((entry) => !entry.open),
      "Four independently editable care sections persist through the authenticated product API");
    const imageResponse = await fetch(route("/catalog/image?key=" + persisted.images[0].key));
    check(imageResponse.ok && imageResponse.headers.get("content-type") === "image/webp", "Only a database-linked re-encoded photo is served publicly");
    await page.reload();
    await waitDetail();
    check(await page.$eval("#catalog-live-content", (element) => element.textContent.includes("Produk yang disimpan melalui PHP.")), "Product changes survive refresh");
    await page.click('[data-product-live="edit"]');
    await fill({ name: "Draf tetap ada", editReason: "Draf sebelum konflik" });
    const other = await context.newPage();
    await prepare(other);
    await other.goto(route("/pages/staff/products.html?product=" + id));
    await waitDetail(other);
    const replacement = { ...seed.input, id, expectedVersion: persisted.version, sku: persisted.sku, slug: persisted.slug,
      name: "Versi tab kedua", images: persisted.images, reason: "Perubahan dari tab kedua" };
    check((await api(other, "/api/staff/products/save", replacement)).status === 200, "A second tab can save a current revision");
    await page.bringToFront();
    await page.click("#save-product");
    await page.waitForFunction(() => !document.getElementById("product-editor-errors").hidden);
    check(await page.$eval('[name="name"]', (input) => input.value === "Draf tetap ada"), "A stale product draft is preserved after a conflict");
    check(await page.$eval("#save-product", (button) => button.disabled), "Conflicts prevent silent write replay");
    const beforeReview = writes;
    await page.click('[data-product-live="review"]');
    await page.waitForFunction(() => document.querySelector('#product-editor-form [name="name"]')?.value === "Versi tab kedua");
    check(writes === beforeReview, "Explicit review reloads the current version without mutating it");
    await fill({ price: 30000, editReason: "Uji perubahan harga besar" });
    await page.click("#save-product");
    await page.waitForSelector("#product-confirm[open]");
    check(await page.$eval("#product-confirm-copy", (element) => element.textContent.includes("P-24")), "Large price changes use the approved confirmation dialog");
    await page.click("#product-confirm-submit");
    await waitDetail();
    check((await api(page, "/api/staff/products?id=" + id)).data.alerts.length > 0, "Confirmed price changes create persisted internal warnings");
    await page.click('[data-product-live="edit"]');
    await fill({ brand: "CSRF tidak disimpan", editReason: "Uji CSRF pada produk" });
    badCsrf = true;
    await page.click("#save-product");
    await page.waitForFunction(() => !document.getElementById("product-editor-errors").hidden);
    check(await page.$eval('[name="brand"]', (input) => input.value === "CSRF tidak disimpan"), "CSRF rejection preserves the product form");
    await page.click('[data-product-live="review"]');
    await page.waitForFunction(() => document.querySelector('#product-editor-form [name="brand"]')?.value === "");
    await fill({ brand: "Draf layanan gagal", editReason: "Uji gagal menyimpan" });
    failSave = true;
    await page.click("#save-product");
    await page.waitForFunction(() => !document.getElementById("product-editor-errors").hidden);
    check(await page.$eval("#save-product", (button) => button.disabled), "Ambiguous save outcomes require review instead of automatic replay");
    await page.click('[data-product-live="review"]');
    await page.waitForFunction(() => document.querySelector('#product-editor-form [name="brand"]')?.value === "");
    await fill({ brand: "Tersimpan walau baca gagal", editReason: "Uji baca setelah commit" });
    const beforeSavedRead = writes;
    failReadAfterSave = true;
    await page.click("#save-product");
    await page.waitForSelector('[data-product-live="retry"]');
    check(await page.$eval("#catalog-live-feedback", (element) => element.textContent.includes("sudah tersimpan")), "A failed read after a confirmed save reports the committed outcome");
    await page.click('[data-product-live="retry"]');
    await waitDetail();
    check(writes === beforeSavedRead + 1, "Retrying a failed post-save read does not replay the mutation");
    const beforeConversion = (await api(page, "/api/staff/products?id=" + id)).data.item;
    await page.click('[data-product-live="edit"]');
    await page.waitForSelector("#product-option-0-name-combobox");
    await page.click('[data-action="add-variant"]');
    check(await page.evaluate(() => document.getElementById("variant-editor-generator").open
      && document.activeElement.id === "product-option-0-name-combobox" && productDraft.variants.length === 1),
    "Adding a variant opens the controlled combination editor without appending an invalid row");
    check(await page.$eval("#product-option-0-values", (field) => field.disabled), "Values require a chosen attribute");
    await searchCombo("0-name", "ukuran");
    await page.keyboard.press("Enter");
    await searchCombo("0-values", "hijau");
    check(await page.$$eval("#product-option-0-values-options [role='option']", (items) => items.length === 0),
      "A color cannot be selected for the Size attribute");
    await page.keyboard.press("Enter");
    check(await page.$$eval(".product-combination-values li", (items) => items.length === 0),
      "Searching for an invalid value cannot add a selection");
    await page.keyboard.press("Escape");
    for (const option of seed.options)
    {
      await searchCombo("0-values", option.name.toLowerCase());
      await page.keyboard.press("Enter");
    }
    check(await page.$$eval(".product-combination-values li", (items) => items.map((item) => item.textContent.trim()).join("|"))
      === seed.options.map(({ name }) => name).join("|"), "Selected values retain their click order");
    await page.click('.product-combination-values li:last-child button');
    await searchCombo("0-values", seed.options[1].name.toLowerCase());
    await page.screenshot({ path: path.join(output, "variant-search-1440.png") });
    await page.keyboard.press("Enter");
    await page.evaluate(() => catalogEditorContext.base.variants[0].liveStock.reserved = 1);
    await page.$eval('[data-action="generate-variants"]', (button) => button.scrollIntoView({ block: "center" }));
    await page.click('[data-action="generate-variants"]');
    check(await page.evaluate(() =>
    {
      const feedback = document.getElementById("product-combination-feedback");
      const bounds = feedback.getBoundingClientRect();
      return !feedback.hidden && feedback.classList.contains("product-feedback--error")
        && feedback.textContent.includes("reservasi aktif") && bounds.top >= 0 && bounds.bottom <= innerHeight
        && productDraft.variants.length === 1;
    }), "An active reservation explains the blocker below the combination button");
    await page.evaluate(() =>
    {
      window.unstockedVariantDraft = structuredClone(productDraft);
      catalogEditorContext.base.variants[0].liveStock.reserved = 0;
      catalogEditorContext.base.variants[0].liveStock.balance = 4;
    });
    await page.$eval('[data-action="generate-variants"]', (button) => button.click());
    await page.waitForSelector("#product-confirm-primary-sku", { visible: true });
    check(await page.evaluate(() =>
    {
      const size = productDraft.variants[0];
      return productDraft.variants.length === 2 && size.sku === catalogEditorContext.current.sku
        && document.getElementById("product-" + size.id + "-sku").disabled
        && !document.getElementById("product-confirm-primary-sku").checked;
    }), "A stocked SKU opens its matching size with the existing code locked and an explicit confirmation");
    await page.$eval("#product-confirm-primary-sku", (checkbox) => checkbox.scrollIntoView({ block: "center", behavior: "instant" }));
    await page.click("#product-confirm-primary-sku");
    check(await page.evaluate(() => productDraft.primarySkuConfirmed), "The selected old inventory size can be confirmed");
    await page.evaluate(({ balance, reserved }) =>
    {
      Object.assign(catalogEditorContext.base.variants[0].liveStock, { balance, reserved });
      productDraft = window.unstockedVariantDraft;
      delete window.unstockedVariantDraft;
      productVariantEditorId = "generator";
      refreshProductEditor();
    }, beforeConversion.stock);
    await page.$eval('[data-action="generate-variants"]', (button) => button.click());
    await page.waitForFunction(() => productDraft.variants.length === 2);
    const newVariants = await page.evaluate(() => productDraft.variants.map(({ id, sku, price, weight, liveAttributes }) =>
      ({ id, sku, price, weight, liveAttributes })));
    check(newVariants[0].price === beforeConversion.price && newVariants[0].weight === beforeConversion.weight
      && newVariants.every((item) => item.liveAttributes.length === 1 && !item.sku),
    "Converting a single-SKU product carries its price and packaging to the first defined variant");
    await page.waitForSelector("#product-" + newVariants[0].id + "-price", { visible: true });
    await page.click("#variant-editor-" + newVariants[1].id + " > summary");
    await page.waitForSelector("#product-" + newVariants[1].id + "-price", { visible: true });
    await fill({ sku: "BROWSER-SKU-K" }, newVariants[0].id);
    await fill({ price: 12000, weight: 100, length: 10, width: 10, height: 10 }, newVariants[1].id);
    await fill({ editReason: "Tambahkan SKU varian", skuName: "Browser", skuSuffix: "RG" });
    await save();
    const converted = (await api(page, "/api/staff/products?id=" + id)).data.item;
    check(converted.sku === persisted.sku && converted.variants.length === 2
      && converted.variants[0].sku === "BROWSER-SKU-K"
      && converted.variants[1].sku === "P" + id.padStart(3, "0") + "-PRODUKTEST-BROWSER-" + seed.options[1].name + "-RG"
      && converted.variants.every((item) => item.attributes.length === 1),
    "The existing product SKU and both new controlled variants persist together");
    for (const tab of ["variants", "stock"])
    {
      await page.click('[data-detail-tab="' + tab + '"]');
      check(await page.$$eval(".product-panel:not([hidden]) .variant-table :is(th, td):nth-child(n+3):nth-child(-n+5)",
        (cells) => cells.length > 0 && cells.every((cell) => getComputedStyle(cell).textAlign === "left")),
      `Stock figures and their headings align left on the ${tab} tab`);
    }
    await page.screenshot({ path: path.join(output, "variant-stock-alignment-1440.png") });
    await page.click('[data-product-live="edit"]');
    await page.waitForSelector("#product-option-0-values-combobox");
    await page.click('[data-action="add-variant"]');
    check(await page.$eval("#product-option-0-name", (field) => field.disabled && field.selectedOptions[0]?.textContent === "Ukuran SKU Uji"),
      "The saved variant dimension is preselected when adding values");
    await page.setViewport({ width: 390, height: 900 });
    await searchCombo("0-values", seed.options[0].name.toLowerCase());
    check(await page.$eval("#product-option-0-values-options", (list) =>
    {
      const bounds = list.parentElement.getBoundingClientRect();
      return bounds.left >= 0 && bounds.right <= innerWidth && bounds.top >= 0 && bounds.bottom <= innerHeight;
    }), "The value search popup fits the mobile viewport");
    await page.screenshot({ path: path.join(output, "variant-search-390.png") });
    await page.keyboard.press("Enter");
    await page.click('[data-action="generate-variants"]');
    check(await page.evaluate(() =>
    {
      const feedback = document.getElementById("product-combination-feedback");
      return productDraft.variants.length === 2 && !feedback.hidden
        && feedback.textContent.includes("sudah ada di daftar varian");
    }), "Generating an existing combination shows feedback without adding a duplicate");
    await page.click('[data-action="cancel-editor"]');
    await waitDetail();
    await page.setViewport({ width: 1440, height: 1000 });
    await page.click('[data-product-live="back"]');
    await waitList();
    await page.type('#product-search', "BROWSER-SKU-K");
    await page.waitForFunction(() => document.querySelector("#catalog-live-content").textContent.includes("Versi tab kedua"));
    check((await api(page, "/api/staff/products?q=BROWSER-SKU-K")).data.total === 1, "Server search includes variant SKU identity");
    await page.waitForSelector('[data-product-live="reset"]', { visible: true });
    await page.click('[data-product-live="reset"]');
    await waitList();
    check(await page.$eval('[data-product-live="previous"]', (button) => button.disabled), "Busy-state cleanup preserves disabled pagination boundaries");
    for (const width of [320, 390, 1440])
    {
      await page.setViewport({ width, height: 1000 });
      if (width < 1024)
      {
        check(await page.$eval("#sidebar", (sidebar) => getComputedStyle(sidebar).visibility === "hidden" && getComputedStyle(sidebar).position === "fixed"),
          `The mobile sidebar starts closed at ${width}`);
        check(await page.evaluate(() => document.querySelector(".topbar-leading").getBoundingClientRect().right
          <= document.querySelector(".topbar-account").getBoundingClientRect().left), `Breadcrumb and account controls do not overlap at ${width}`);
      }
      await page.screenshot({ path: path.join(output, `list-${width}.png`), fullPage: true });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Product list fits viewport ${width}`);
      await page.click('[data-product-live="open"]');
      await waitDetail();
      check(await page.$eval(".product-detail-photo", (image) => image.className === "product-detail-photo" && image.width > 100),
        `The detail uses the approved large photo layout at ${width}`);
      await page.screenshot({ path: path.join(output, `detail-${width}.png`), fullPage: true });
      await page.click('[data-product-live="edit"]');
      await page.waitForSelector("#product-editor-form");
      await page.evaluate(async () =>
      {
        document.activeElement?.blur();
        for (let top = 0; top < document.documentElement.scrollHeight; top += 800)
        {
          window.scrollTo(0, top);
          await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        }
        window.scrollTo(0, 0);
        await document.fonts.ready;
      });
      await new Promise((resolve) => setTimeout(resolve, 400));
      await page.screenshot({ path: path.join(output, `editor-${width}.png`), fullPage: true });
      check(Boolean(await page.$("#product-editor-form")), `Delayed list searches cannot replace the editor at ${width}`);
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Product editor fits viewport ${width}`);
      await page.click('[data-action="cancel-editor"]');
      await waitDetail();
      await page.click('[data-product-live="back"]');
      await waitList();
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await page.click('[data-product-live="open"]');
    await waitDetail();
    await page.$$eval(".product-detail-tabs button", (items) => items.find((item) => item.textContent === "Varian & harga").click());
    await page.click('[data-product-live="variant-delete"][data-id="' + converted.variants[1].id + '"]');
    await page.waitForFunction((deletedId) => !document.querySelector('[data-product-live="variant-delete"][data-id="' + deletedId + '"]'),
      {}, converted.variants[1].id);
    await waitDetail();
    await page.click('[data-detail-tab="variants"]');
    await page.click('[data-product-live="variant-delete"]');
    await page.waitForFunction(() => !document.querySelector('[data-product-live="variant-delete"]'));
    check((await api(page, "/api/staff/products?id=" + id)).data.item.variants.length === 0,
      "An unused saved variant can be deleted through the guarded UI");
    await page.click('[data-product-live="delete"]');
    await waitList();
    check((await api(page, "/api/staff/products?id=" + id)).status === 404,
      "SuperAdmin deletion removes an unused product through the real endpoint");
    const stockCreated = await api(page, "/api/staff/products/save", { ...seed.input, name: "Produk Mutasi Browser", sku: "STOCK-BROWSER",
      slug: "produk-mutasi-browser", reason: "Pengujian mutasi melalui antarmuka" });
    check(stockCreated.status === 200, "A separate fixture product is available for the live stock workflow");
    const stockId = stockCreated.data.id;
    await page.goto(route("/pages/staff/products.html?workspace=movements"));
    await page.waitForSelector('#movement-list .product-note', { visible: true });
    await page.click('[data-product-live="new-movement"]');
    await page.waitForSelector('[data-product-live="select-stock-product"]', { visible: true });
    await page.click('[data-product-live="select-stock-product"]');
    await page.waitForSelector('#product-stock-form', { visible: true });
    async function fillStock(target, values)
    {
      await target.evaluate((values) =>
      {
        for (const [key, value] of Object.entries(values))
        {
          const field = document.getElementById("product-task-" + key);
          field.value = String(value);
          field.dispatchEvent(new Event("input", { bubbles: true }));
          if (field.tagName === "SELECT")
          {
            field.dispatchEvent(new Event("change", { bubbles: true }));
          }
        }
      }, values);
      await target.click('#save-movement:not(:disabled)');
      await target.waitForSelector('#product-confirm[open]');
      await target.click('#product-confirm-submit');
      await waitDetail(target);
    }
    await fillStock(page, { quantity: 5, reference: "BROWSER-01", reason: "Penerimaan stok browser" });
    check((await api(page, "/api/staff/products?id=" + stockId)).data.item.stock.balance === 5, "Global stock picker and actual receipt preserve the approved form and write stock");
    await page.goto(route("/pages/staff/products.html?workspace=movements"));
    await page.waitForSelector('#movement-list .product-movement');
    check(await page.$eval('#movement-list', (element) => element.textContent.includes("STOCK-BROWSER") && element.textContent.includes("Barang masuk")),
      "The movement workspace renders real receipt history");
    const adminContext = await browser.createBrowserContext();
    const adminPage = await adminContext.newPage();
    await prepare(adminPage);
    await adminPage.goto(route("/pages/auth/staff-login.html"));
    await adminPage.waitForFunction(() => Boolean(window.RylvaBackend));
    await api(adminPage, "/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    check((await api(adminPage, "/staff/auth/mfa", { code: control("totp"), method: "totp", captchaToken: "local-fixture-staff-mfa" })).data?.outcome === "authenticated", "Admin signs in separately to propose a stock adjustment");
    await adminPage.goto(route("/pages/staff/products.html?product=" + stockId));
    await waitDetail(adminPage);
    await adminPage.click('[data-detail-tab="stock"]');
    await adminPage.click('.product-panel:not([hidden]) [data-product-live="stock-receipt"]');
    await adminPage.waitForSelector('#product-task-type', { visible: true });
    await fillStock(adminPage, { type: "adjustment", quantity: 25, reference: "OPNAME-BROWSER", reason: "Penyesuaian fisik uji browser" });
    check((await api(page, "/api/staff/products?id=" + stockId)).data.item.stock.balance === 5, "Admin adjustment above P-23 is pending and does not change inventory");
    await page.goto(route("/pages/staff/products.html?workspace=approvals"));
    await page.waitForSelector('[data-product-live="review-stock"]', { visible: true });
    await page.click('[data-product-live="review-stock"]');
    await page.waitForSelector('#product-confirm[open] #stock-review-password');
    await page.type('#stock-review-reason', "Sudah diperiksa oleh SuperAdmin fixture");
    await page.type('#stock-review-password', fixture.password);
    await page.click('#product-confirm-submit');
    await page.waitForFunction(() => !document.getElementById("product-confirm").open && document.querySelector('#approval-list .product-request')?.textContent.includes("Disetujui"));
    check((await api(page, "/api/staff/products?id=" + stockId)).data.item.stock.balance === 30,
      "SuperAdmin approves through the live dialog and the ledger applies the adjustment exactly once");
    await adminContext.close();
    await page.goto(route("/pages/staff/categories-attributes.html"));
    await page.waitForSelector('[data-tax-live="reset"]');
    await page.waitForFunction(() => document.querySelector(".taxonomy-live-content")?.getAttribute("aria-busy") !== "true");
    check(await page.evaluate(() => Math.abs(document.querySelector('.taxonomy-live-filters [name="q"]').getBoundingClientRect().bottom
      - document.querySelector('[data-tax-live="reset"]').getBoundingClientRect().bottom) <= 1), "Live taxonomy reset aligns with its filter controls");
    await page.screenshot({ path: path.join(output, "taxonomy-live-1440.png"), fullPage: true });
    const preview = await browser.newPage();
    await prepare(preview);
    await preview.goto(pathToFileURL(path.join(root, "public/pages/staff/categories-attributes.html")).href);
    await preview.waitForSelector('[data-tax-action="reset"], [data-tax-action="reset"]');
    check(await preview.evaluate(() =>
    {
      const reset = document.querySelector('[data-tax-action="reset"]');
      const search = document.querySelector('.report-tools input[type="search"]');
      return Math.abs(reset.getBoundingClientRect().bottom - search.getBoundingClientRect().bottom) <= 1;
    }), "Preview taxonomy reset aligns with its filter controls");
    await preview.screenshot({ path: path.join(output, "taxonomy-preview-1440.png"), fullPage: true });
    check(dialogs > 0, "Discard and delete decisions use explicit user confirmation");
    check(errors.length === 0, "No JavaScript exceptions occur in product or taxonomy flows");
    const sources = ["src/Domain/Catalog/ProductInput.php", "src/Domain/Catalog/ProductRepository.php", "src/Domain/Catalog/ProductRelations.php",
      "src/Domain/Catalog/ProductService.php", "src/Domain/Catalog/CatalogMediaStorage.php", "src/Domain/Catalog/CatalogStaffAccess.php",
      "src/Http/Controllers/Staff/ProductAdminController.php", "src/Http/Request.php", "config/routes.php",
      "public/assets/js/staff/catalog/products-backend.js", "public/assets/js/staff/catalog/products-catalog-view.js",
      "public/assets/js/staff/catalog/products-editor.js", "public/assets/js/staff/catalog/products-live-editor.js",
      "src/Domain/Catalog/StaffCatalogProjection.php", "public/assets/js/staff/catalog/products-entry.js", "public/assets/js/staff/catalog/products.js",
      "public/assets/css/staff/catalog/products-backend.css", "public/assets/js/shared/admin-settings-nav.js", "public/assets/css/staff/orders/orders-queue.css",
      "public/assets/css/staff/catalog/taxonomy.css", "public/assets/js/staff/catalog/taxonomy-backend.js", "public/pages/staff/products.html",
      "public/assets/images/storefront/logo-staff.svg"];
    const sourceHashes = Object.fromEntries(sources.map((file) => [file, crypto.createHash("sha256").update(fs.readFileSync(path.join(root, file))).digest("hex")]));
    fs.writeFileSync(path.join(output, "summary.json"), JSON.stringify({ passed: true, engine, count: checks.length, checks,
      errors, sourceHashes, screenshots: 14, queryRouting: true, hostingOperations: 0, realProvidersUsed: false }, null, 2));
    const oldFailure = path.join(output, "failure.json");
    if (fs.existsSync(oldFailure))
    {
      fs.unlinkSync(oldFailure);
    }
    console.log(JSON.stringify({ passed: true, engine, count: checks.length, screenshots: 14 }));
  }
  catch (error)
  {
    const state = await page?.evaluate(() => ({ title: document.querySelector("#queue-main h1")?.textContent,
      formError: document.getElementById("product-editor-errors")?.textContent, feedback: document.getElementById("catalog-live-feedback")?.textContent,
      content: document.getElementById("catalog-live-content")?.textContent?.slice(0, 700) })).catch(() => ({}));
    fs.writeFileSync(path.join(output, "failure.json"), JSON.stringify({ error: error.message, checks, errors, state }, null, 2));
    throw error;
  }
  finally
  {
    await browser?.close();
    server.kill();
    if (server.exitCode === null)
    {
      await new Promise((resolve) => server.once("exit", resolve));
    }
  }
}
verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
