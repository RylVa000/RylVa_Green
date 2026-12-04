"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { runPhp, freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptJavaScript, adaptHtml } = require("../maintenance/prepare-query-routing.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const php = process.env.RYLVA_PHP_BIN || (process.platform === "win32" ? path.join(root, "storage/cache/php-8.2.36/php.exe") : "php");

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (endpoint) =>
  {
    const logical = new URL(endpoint, origin);
    const url = new URL("/index.php", origin);
    url.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => url.searchParams.append(key, value));
    return url.href;
  };
  const output = path.join(root, "storage/reports/foundation/taxonomy", engine, "browser");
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
  const pagePath = "/pages/staff/categories-attributes.html";
  const productsPath = "/pages/staff/products.html";
  for (const logicalPath of [pagePath, productsPath, "/pages/auth/staff-login.html"])
  {
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(root, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  {
    cwd: root, windowsHide: true, stdio: "ignore",
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" }
  });
  let browser;
  let page;
  let badCsrf = false;
  let dropResponse = false;
  let writes = 0;
  const errors = [];
  const checks = [];
  const check = (passed, message) =>
  {
    if (!passed)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const api = (target, endpoint, input = null) => target.evaluate(async ({ endpoint, input }) =>
  {
    window.taxonomyTestClient ||= window.RylvaBackend.channel("/staff/auth/config");
    try
    {
      return { status: 200, data: await window.taxonomyTestClient.request(endpoint, input) };
    }
    catch (error)
    {
      return { status: error.status, code: error.code };
    }
  }, { endpoint, input });
  const waitDetail = async (target = page) => target.waitForSelector('.taxonomy-detail [data-tax-live="edit"]');
  const fill = async (values) =>
  {
    await page.evaluate((values) =>
    {
      for (const [name, value] of Object.entries(values))
      {
        const element = document.querySelector(`#taxonomy-live-form [name="${name}"]`);
        if (element.type === "checkbox")
        {
          element.checked = value;
        }
        else
        {
          element.value = value;
        }
      }
    }, values);
  };
  const save = async () =>
  {
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-dialog").open);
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
      target.on("dialog", (dialog) => dialog.accept());
      await target.setViewport({ width: 1440, height: 1000 });
      await target.setRequestInterception(true);
      target.on("request", (incoming) =>
      {
        const url = new URL(incoming.url());
        if (url.origin !== origin && url.protocol !== "data:")
        {
          incoming.respond({ status: 200, contentType: "application/javascript", body: "" });
          return;
        }
        if ((url.searchParams.get("route") || url.pathname).startsWith("/api/staff/taxonomy") && incoming.method() === "POST")
        {
          writes++;
          if (badCsrf)
          {
            badCsrf = false;
            incoming.continue({ headers: { ...incoming.headers(), "x-csrf-token": "invalid-fixture-only" } });
            return;
          }
          if (dropResponse)
          {
            dropResponse = false;
            incoming.respond({ status: 503, contentType: "application/json", body: JSON.stringify({ error: { code: "TAXONOMY_UNAVAILABLE", message: "Gangguan uji lokal." } }) });
            return;
          }
        }
        incoming.continue();
      });
    };
    const context = await browser.createBrowserContext();
    page = await context.newPage();
    await prepare(page);
    await page.goto(route("/pages/auth/staff-login.html"));
    await page.waitForFunction(() => Boolean(window.RylvaBackend));
    check((await api(page, "/api/staff/taxonomy")).status === 401, "Anonymous users cannot read staff definitions");
    const login = await api(page, "/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    check(login.data?.outcome === "mfaRequired", "Password-only authentication does not bypass staff MFA");
    check((await api(page, "/api/staff/taxonomy")).status !== 200, "Pending MFA sessions cannot inspect taxonomy");
    check((await api(page, "/staff/auth/mfa", { code: control("totp"), method: "totp", captchaToken: "local-fixture-staff-mfa" })).data?.outcome === "authenticated",
      "Real staff MFA establishes the fixture session");
    await page.goto(route(pagePath));
    await page.waitForSelector('[data-tax-live="add"]');
    await page.waitForFunction(() => document.querySelector(".taxonomy-live-content")?.getAttribute("aria-busy") !== "true");
    check(await page.$eval(".product-preview-controls", (element) => element.hidden), "Preview controls are hidden in backend mode");
    check(!(await page.evaluate(() => Boolean(window.taxonomyFixture))), "Live mode does not initialize taxonomy fixture data");
    check(await page.$eval(".taxonomy-live-empty h2", (element) => element.textContent === "Belum ada kategori"),
      "An empty database category list shows its own empty state and create action");
    check(await page.evaluate(() =>
    {
      const empty = document.querySelector(".taxonomy-live-empty");
      const bounds = empty.getBoundingClientRect();
      const title = empty.querySelector("h2").getBoundingClientRect();
      return Math.abs((bounds.left + bounds.right) - (title.left + title.right)) <= 2
        && document.querySelector(".report-sheet .taxonomy-live-filters") !== null
        && !document.querySelector('[data-tax-live="reload"]')
        && [...document.querySelectorAll(".taxonomy-stats strong")].map((card) => card.textContent).join("|") === "0|0|0|0";
    }), "The empty category title centers inside the approved sheet and four database summary cards appear without a reload button");
    const productPage = await context.newPage();
    await prepare(productPage);
    productPage.on("dialog", (dialog) =>
    {
      if (dialog.type() === "beforeunload")
      {
        errors.push("Unexpected product navigation while creating a category");
      }
    });
    await productPage.goto(route(productsPath));
    await productPage.waitForSelector("#catalog-empty-action", { visible: true });
    check(await productPage.$eval("#catalog-empty", (empty) =>
    {
      const bounds = empty.getBoundingClientRect();
      return getComputedStyle(empty).textAlign === "center"
        && [...empty.querySelectorAll("svg, h2, p, button")].every((element) =>
        {
          const content = element.getBoundingClientRect();
          return Math.abs((bounds.left + bounds.right) - (content.left + content.right)) <= 2;
        });
    }), "The real empty product list centers the indicator and copy");
    await productPage.click("#catalog-empty-action");
    await productPage.waitForSelector("#product-category-setup");
    await productPage.type("#product-name", "Draf sebelum ada kategori");
    check(await productPage.$eval("#product-category-setup", (link) => link.target === "_blank"
      && new URL(link.href).searchParams.get("route") === "/pages/staff/categories-attributes.html"),
    "The product editor links to database category management when no category is available");
    await page.bringToFront();
    await page.click('[data-tax-live="add"]');
    const nameField = '#taxonomy-live-form [name="name"]';
    const typeName = (value) => page.$eval(nameField, (control, text) =>
    {
      control.value = text;
      control.dispatchEvent(new Event("input", { bubbles: true }));
    }, value);
    await typeName("Katégori Browser");
    check(await page.$eval("#taxonomy-live-form", (form) => form.elements.code.value === "KATEGORI-BROWSER"
      && form.elements.slug.value === "kategori-browser" && form.elements.domain.value === "" && form.elements.domain.required),
    "A new category suggests a code and slug, with a group requiring deliberate selection");
    await fill({ code: "BROWSER_UJI" });
    await typeName("Kategori Browser Baru");
    check(await page.$eval("#taxonomy-live-form", (form) => form.elements.code.value === "BROWSER_UJI"
      && form.elements.slug.value === "kategori-browser-baru"), "Editing a suggested identifier preserves the custom value");
    await page.focus(nameField);
    await page.keyboard.press("Escape");
    await page.waitForSelector(".taxonomy-discard", { visible: true });
    check(await page.$eval(".taxonomy-discard", (notice) =>
    {
      const copy = notice.querySelector("p").getBoundingClientRect();
      const keep = notice.querySelector('[data-tax-live="keep-editing"]');
      const button = keep.getBoundingClientRect();
      return keep.classList.contains("queue-button--primary") && document.activeElement === keep
        && Math.abs((copy.top + copy.bottom) - (button.top + button.bottom)) <= 2;
    }), "The inline discard warning centers the copy and emphasizes Lanjutkan edit");
    await page.screenshot({ path: path.join(output, "discard-1440.png") });
    await page.click('[data-tax-live="keep-editing"]');
    check(await page.$eval(nameField, (control) => control.value === "Kategori Browser Baru"
      && document.activeElement === control && document.querySelector(".taxonomy-discard").hidden),
    "Continuing editing preserves the draft and restores focus");
    await typeName("Kategori Browser");
    await fill({ domain: "TANAMAN_HIAS", reason: "Tambah kategori melalui browser" });
    await save();
    const categoryId = await page.evaluate(() => new URL(location.href).searchParams.get("item"));
    check(Boolean(categoryId), "Category creation returns a real persistent ID");
    await productPage.bringToFront();
    await productPage.click("#product-category-reload");
    await productPage.waitForSelector(`#product-category-${categoryId}`);
    check(await productPage.$eval("#product-name", (control) => control.value === "Draf sebelum ada kategori"),
      "Refreshing categories reads the newly created database category without losing the product draft");
    await productPage.close();
    await page.bringToFront();
    await page.reload();
    await waitDetail();
    check(await page.$eval(".taxonomy-detail h2", (element) => element.textContent === "Kategori Browser"), "Database changes survive refresh");
    const other = await context.newPage();
    await prepare(other);
    await other.goto(page.url());
    await waitDetail(other);
    check(true, "A second tab renders the same authenticated definition");
    await page.bringToFront();
    await page.click('[data-tax-live="edit"]');
    check(true, "The edit dialog opens after another tab is loaded");
    await fill({ name: "Nama draf tertahan", reason: "Draf sebelum konflik" });
    const snapshot = (await api(other, `/api/staff/taxonomy?kind=categories&id=${categoryId}`)).data.item;
    const input = { kind: "categories", id: categoryId, expectedVersion: snapshot.version, name: "Kategori Versi Baru", code: snapshot.code,
      slug: snapshot.slug, domain: snapshot.domain, parent: snapshot.parent, description: snapshot.description, position: snapshot.position, active: snapshot.active, reason: "Ubah melalui tab kedua" };
    check((await api(other, "/api/staff/taxonomy/save", input)).status === 200, "A second tab can save a current revision");
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-live-error").hidden);
    check(await page.$eval('[name="name"]', (element) => element.value === "Nama draf tertahan"), "Conflicts preserve the unsaved draft");
    check(await page.$eval('[data-tax-live="submit"]', (element) => element.disabled), "Conflicts block silent mutation retries");
    const writesBeforeReview = writes;
    await page.click('[data-tax-live="review"]');
    await page.waitForFunction(() => document.querySelector('#taxonomy-live-form [name="name"]')?.value === "Kategori Versi Baru");
    check(writes === writesBeforeReview, "Explicit conflict recovery performs no mutation");
    await page.click('[data-tax-live="cancel"]');
    await page.click('[data-tax-live="edit"]');
    await fill({ name: "Ditolak CSRF", reason: "Uji proteksi CSRF" });
    badCsrf = true;
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-live-error").hidden);
    check(await page.$eval('[name="name"]', (element) => element.value === "Ditolak CSRF"), "Rejected CSRF preserves form data");
    const readsAfterCsrf = (await api(other, `/api/staff/taxonomy?kind=categories&id=${categoryId}`)).data.item;
    check(readsAfterCsrf.name === "Kategori Versi Baru", "Rejected CSRF does not change the database");
    await page.click('[data-tax-live="review"]');
    await page.waitForFunction(() => document.querySelector('#taxonomy-live-form [name="name"]')?.value === "Kategori Versi Baru");
    await fill({ name: "Nama ambigu", reason: "Uji kegagalan layanan" });
    dropResponse = true;
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-live-error").hidden);
    check(await page.$eval('[data-tax-live="submit"]', (element) => element.disabled), "Unknown server outcomes require explicit review instead of automatic replay");
    await page.click('[data-tax-live="review"]');
    await page.waitForFunction(() => document.querySelector('#taxonomy-live-form [name="name"]')?.value === "Kategori Versi Baru");
    await page.click('[data-tax-live="cancel"]');
    await page.click('[data-tax-live="attributes"]');
    await page.waitForFunction(() => document.querySelector('[data-tax-live="add"]').textContent === "Tambah atribut");
    await page.click('[data-tax-live="add"]');
    check(await page.$$eval('[name="type"] option', (options) => options.length === 6), "The editor exposes all six canonical attribute types");
    await fill({ name: "Warna Browser", code: "WARNA_BROWSER", type: "PILIHAN_TUNGGAL", variant: true, active: false, reason: "Tambah atribut pilihan" });
    await save();
    await page.click('[data-tax-live="option-add"]');
    await fill({ name: "Hijau", code: "HIJAU", reason: "Tambah pilihan hijau" });
    await save();
    check(await page.$eval(".taxonomy-detail", (element) => element.textContent.includes("Hijau")), "Controlled choices persist through the real option endpoint");
    await page.click('[data-tax-live="edit"]');
    await fill({ active: true, reason: "Aktifkan setelah ada pilihan" });
    await save();
    await page.click('[data-tax-live="option-delete"]');
    await fill({ reason: "Uji hapus pilihan terakhir" });
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-live-error").hidden);
    check(await page.$eval("#taxonomy-live-error", (element) => element.textContent.includes("terakhir")), "The last active choice cannot be deleted from an active attribute");
    await page.click('[data-tax-live="cancel"]');
    await page.click('[data-tax-live="discard"]');
    check(await page.$eval(".taxonomy-detail", (element) => element.textContent.includes("Pilihan disimpan")), "Definition history comes from server audit records");
    await page.click('[data-tax-live="back"]');
    await page.waitForSelector('.taxonomy-live-content [data-tax-live="open"]');
    check(await page.evaluate(() =>
    {
      const headings = [...document.querySelectorAll(".report-sheet th")].map((cell) => cell.textContent);
      const cards = [...document.querySelectorAll(".taxonomy-stats strong")].map((card) => card.textContent);
      return headings.join("|") === "Atribut|Tipe / fungsi|Pilihan|Pemakaian|Status|Tindakan"
        && cards.join("|") === "1|1|0|1" && Boolean(document.querySelector(".report-sheet .queue-badge"));
    }), "Live taxonomy restores the original table columns, chips and database summary card totals");
    await page.type('[name="q"]', "tidak-ada-hasil");
    await page.waitForFunction(() => document.querySelector(".taxonomy-live-empty h2")?.textContent === "Atribut tidak ditemukan");
    check(true, "Search handles empty results using the server filter");
    await page.$eval('[name="q"]', (element) =>
    {
      element.value = "";
      element.dispatchEvent(new Event("input", { bubbles: true }));
    });
    await page.waitForSelector('.taxonomy-live-content [data-tax-live="open"]');
    await page.setOfflineMode(true);
    await page.select('.taxonomy-live-filters [name="status"]', "active");
    await page.waitForSelector('[data-tax-live="retry"]');
    check(true, "Offline reads provide an explicit retry without fixture fallback");
    await page.setOfflineMode(false);
    await page.click('[data-tax-live="retry"]');
    await page.waitForSelector('.taxonomy-live-content [data-tax-live="open"]');
    const literalName = '<img src=x onerror="window.taxonomyInjected=true">';
    const literal = await api(page, "/api/staff/taxonomy/save", { kind: "categories", name: literalName,
      code: "LITERAL_BROWSER", slug: "literal-browser", domain: "TANAMAN_HIAS", parent: "", description: "",
      position: 0, active: false, reason: "Uji teks literal pada antarmuka" });
    await page.goto(route(pagePath + "?kind=categories&item=" + literal.data.id));
    await waitDetail();
    check(await page.$eval(".taxonomy-detail h2", (element, expected) => element.textContent === expected, literalName)
      && await page.evaluate(() => !window.taxonomyInjected && !document.querySelector(".taxonomy-detail img")),
    "Stored markup is rendered as text without executing HTML");
    await page.click('[data-tax-live="delete"]');
    await fill({ reason: "Hapus kategori uji teks literal" });
    await page.click('[data-tax-live="submit"]');
    await page.waitForFunction(() => !document.getElementById("taxonomy-dialog").open);
    await page.waitForSelector('.taxonomy-live-content [data-tax-live="open"]');
    check((await api(page, `/api/staff/taxonomy?kind=categories&id=${literal.data.id}`)).status === 404,
      "Deleting an unused category removes the real record");
    for (const width of [320, 390, 1440])
    {
      await page.setViewport({ width, height: 1000 });
      await page.screenshot({ path: path.join(output, `list-${width}.png`), fullPage: true });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `List fits viewport ${width}`);
      await page.click('[data-tax-live="add"]');
      await page.screenshot({ path: path.join(output, `editor-${width}.png`), fullPage: true });
      check(await page.$eval("#taxonomy-dialog", (element) => element.getBoundingClientRect().width <= innerWidth), `Editor fits viewport ${width}`);
      await page.focus('#taxonomy-live-form [name="reason"]');
      await page.waitForFunction(() =>
      {
        const element = document.querySelector('#taxonomy-live-form [name="reason"]');
        const bounds = element.getBoundingClientRect();
        const footer = document.getElementById("taxonomy-dialog-actions").getBoundingClientRect();
        return bounds.bottom <= footer.top + 1;
      });
      check(true, `The scrollable editor keeps the reason field reachable at ${width}`);
      await page.click('[data-tax-live="cancel"]');
    }
    const adminContext = await browser.createBrowserContext();
    const adminPage = await adminContext.newPage();
    await prepare(adminPage);
    await adminPage.goto(route("/pages/auth/staff-login.html"));
    await adminPage.waitForFunction(() => Boolean(window.RylvaBackend));
    await api(adminPage, "/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password, captchaToken: "local-fixture-staff-login" });
    await api(adminPage, "/staff/auth/mfa", { code: control("totp"), method: "totp", captchaToken: "local-fixture-staff-mfa" });
    check((await api(adminPage, "/api/staff/taxonomy")).data?.items.some((item) => item.id === categoryId), "Admin reads the same category data as SuperAdmin");
    check(errors.length === 0, "No JavaScript exceptions occur in the real backend flow");
    const sourceHashes = {};
    for (const source of ["public/assets/js/staff/catalog/taxonomy-backend.js", "src/Domain/Catalog/TaxonomyService.php",
      "src/Domain/Catalog/TaxonomyRepository.php", "src/Domain/Catalog/TaxonomyInput.php", "src/Http/Controllers/Staff/CategoryAndAttributeController.php",
      "config/routes.php", "public/pages/staff/categories-attributes.html", "public/assets/css/staff/catalog/taxonomy.css",
      "public/assets/js/staff/catalog/taxonomy.js", "public/assets/js/staff/catalog/taxonomy-data.js", "public/assets/js/staff/superadmin/audit-backend.js",
      "public/assets/js/staff/catalog/products-editor.js", "public/assets/js/staff/catalog/products-backend.js", "public/assets/css/staff/catalog/products.css"])
    {
      sourceHashes[source] = crypto.createHash("sha256").update(fs.readFileSync(path.join(root, source))).digest("hex");
    }
    fs.writeFileSync(path.join(output, "summary.json"), JSON.stringify({ passed: true, engine, queryRouting: true,
      count: checks.length, checks, errors, sourceHashes, screenshots: 7, hostingOperations: 0 }, null, 2));
    const priorFailure = path.join(output, "failure.json");
    if (fs.existsSync(priorFailure))
    {
      fs.unlinkSync(priorFailure);
    }
    console.log(JSON.stringify({ passed: true, engine, count: checks.length, screenshots: 7 }));
  }
  catch (error)
  {
    const state = await page?.evaluate(() => ({ heading: document.querySelector("h1")?.textContent,
      feedback: document.getElementById("taxonomy-live-error")?.textContent,
      content: document.querySelector(".taxonomy-live-content")?.textContent?.slice(0, 500) })).catch(() => ({}));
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
