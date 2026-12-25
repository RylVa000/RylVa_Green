"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp, php, environment } = require("./catalog-test-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const runtime = require("./browser-runtime.cjs");
const { adaptHtml, adaptJavaScript } = require("../maintenance/prepare-query-routing.cjs");

function totpCode(env)
{
  return runPhp("tests/fixtures/auth-control.php", ["totp"], env).trim();
}

async function runBrowserMode(mode, fixture, env, seeded, staffEmail)
{
  const origin = "http://127.0.0.1:" + await freePort();
  const isDirectory = mode === "directory";
  const pageUrl = (clean) => (clean === "/" ? "/" : (isDirectory ? clean + "/" : clean));

  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"], {
    env: {
      ...process.env,
      ...env,
      APP_ENV: "staging",
      APP_BASE_URL: origin,
      BACKEND_ENABLED: "true",
      URL_REWRITE_MODE: mode,
      DB_HOST: fixture.connection.host,
      DB_PORT: String(fixture.connection.port),
      DB_NAME: fixture.database,
      DB_USER: fixture.connection.user,
      DB_PASSWORD: fixture.connection.password,
      RYLVA_AUTH_FIXTURE_ORIGIN: origin,
      RYLVA_SEO_MODE: mode,
      RYLVA_CHECKOUT_PAYMENT_FIXTURE: "true"
    },
    windowsHide: true,
    stdio: "ignore"
  });

  let browser;
  const errors = [];
  const checks = [];

  try
  {
    for (let attempt = 0; attempt < 40; attempt++)
    {
      try
      {
        const probe = await fetch(origin + "/robots.txt");
        if (probe.status === 200)
        {
          break;
        }
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 150));
      }
    }

    const robotsRes = await fetch(origin + "/robots.txt");
    assert.equal(robotsRes.status, 200);
    assert.match(await robotsRes.text(), /User-agent:\s*\*/);
    checks.push(`[${mode}] GET /robots.txt valid`);

    const sitemapRes = await fetch(origin + "/sitemap.xml");
    assert.equal(sitemapRes.status, 200);
    const sitemapXml = await sitemapRes.text();
    const expectedCatalogLoc = isDirectory ? "https://rylvagreen.biz.id/katalog/" : "https://rylvagreen.biz.id/katalog";
    const expectedProdLoc = isDirectory
      ? "https://rylvagreen.biz.id/produk/?product=" + seeded.productSlug
      : "https://rylvagreen.biz.id/produk/" + seeded.productSlug;
    assert.ok(sitemapXml.includes("<loc>" + expectedCatalogLoc + "</loc>"), `sitemap missing ${expectedCatalogLoc}`);
    assert.ok(sitemapXml.includes("<loc>" + expectedProdLoc + "</loc>"), `sitemap missing ${expectedProdLoc}`);
    checks.push(`[${mode}] GET /sitemap.xml memuat URL bersih produk & halaman publik`);

    const legacyRes = await fetch(origin + "/index.php?route=%2Fpages%2Fcustomer%2Faccount.html", { redirect: "manual" });
    assert.equal(legacyRes.status, 301);
    assert.equal(legacyRes.headers.get("location"), pageUrl("/akun"));
    checks.push(`[${mode}] URL lama ?route=%2Fpages%2Fcustomer%2Faccount.html dialihkan 301 ke ${pageUrl("/akun")}`);

    const legacyProdRes = await fetch(
      origin + "/index.php?route=%2Fpages%2Fpublic%2Fproduct-detail.html&product=" + seeded.productSlug,
      { redirect: "manual" }
    );
    assert.equal(legacyProdRes.status, 301);
    assert.equal(
      legacyProdRes.headers.get("location"),
      isDirectory ? "/produk/?product=" + seeded.productSlug : "/produk/" + seeded.productSlug
    );
    checks.push(`[${mode}] URL lama detail produk dialihkan 301 ke alamat bersih`);

    browser = await runtime.launch({ headless: true, pipe: true });
    const page = await browser.newPage();
    await page.setViewport({ width: 1440, height: 900 });
    page.on("pageerror", (error) => errors.push(error.message));

    await page.goto(origin + "/", { waitUntil: "networkidle0" });
    assert.equal(new URL(page.url()).pathname, "/");
    const homeInfo = await page.evaluate(() =>
    {
      const note = document.getElementById("storefront-preview-note");
      const canonical = document.querySelector('link[rel="canonical"]')?.getAttribute("href");
      const ldCount = document.querySelectorAll('script[type="application/ld+json"]').length;
      const overflow = document.documentElement.scrollWidth > window.innerWidth + 1;
      return {
        mode: window.RylvaQueryRouting?.mode,
        noteVisible: note ? !note.hidden && getComputedStyle(note).display !== "none" : false,
        canonical,
        ldCount,
        overflow
      };
    });
    assert.equal(homeInfo.mode, mode);
    assert.equal(homeInfo.noteVisible, false);
    assert.equal(homeInfo.canonical, "https://rylvagreen.biz.id/");
    assert.ok(homeInfo.ldCount >= 3, `Beranda harus memiliki Organization, WebSite, dan Florist JSON-LD (dapat ${homeInfo.ldCount})`);
    assert.equal(homeInfo.overflow, false);
    checks.push(`[${mode}] Beranda memakai URL bersih /, canonical SEO, JSON-LD Organization+WebSite+Florist, tanpa banner pratinjau`);

    // Uji HTML mentah (tanpa eksekusi JS) agar Googlebot langsung menemukan tautan <a href>, hreflang, ikon, dan Florist schema
    const rawHomeHtml = await (await fetch(origin + "/")).text();
    const expectedCatalogHref = isDirectory ? "/katalog/" : "/katalog";
    const expectedPlantsHref = isDirectory ? "/kategori/?domain=TANAMAN_HIAS" : "/kategori?domain=TANAMAN_HIAS";
    const expectedBouquetHref = isDirectory ? "/kategori/?domain=FLORIST_DAN_BUKET" : "/kategori?domain=FLORIST_DAN_BUKET";
    const expectedFaqHref = isDirectory ? "/faq/" : "/faq";
    assert.ok(rawHomeHtml.includes(`href="${expectedCatalogHref}"`), `[${mode}] HTML mentah beranda harus memiliki <a href="${expectedCatalogHref}">`);
    assert.ok(rawHomeHtml.includes(`href="${expectedPlantsHref}"`), `[${mode}] HTML mentah beranda harus memiliki <a href="${expectedPlantsHref}">`);
    assert.ok(rawHomeHtml.includes(`href="${expectedBouquetHref}"`), `[${mode}] HTML mentah beranda harus memiliki <a href="${expectedBouquetHref}">`);
    assert.ok(rawHomeHtml.includes(`href="${expectedFaqHref}"`), `[${mode}] HTML mentah beranda harus memiliki <a href="${expectedFaqHref}">`);
    assert.ok(rawHomeHtml.includes('hreflang="id-ID"'), `[${mode}] HTML mentah beranda harus memiliki hreflang="id-ID"`);
    assert.ok(rawHomeHtml.includes("/assets/images/storefront/icon-48.png"), `[${mode}] HTML mentah harus mencantumkan ikon 48px Google Search`);
    assert.ok(rawHomeHtml.includes("/assets/images/storefront/apple-touch-icon.png"), `[${mode}] HTML mentah harus mencantumkan apple-touch-icon`);
    checks.push(`[${mode}] HTML mentah beranda (tanpa JS) memuat tautan internal <a href>, hreflang, dan ikon GSC`);

    // Verifikasi tampilan visual kartu kategori <a class="home-category"> tidak bergaris bawah & klik menavigasi dengan benar
    const categoryAnchorStyle = await page.evaluate(() =>
    {
      const card = document.querySelector('a.home-category[data-home-collection="bouquet"]');
      if (!card) return null;
      const cs = getComputedStyle(card);
      const resolved = new URL(card.href, location.origin);
      return {
        tag: card.tagName,
        hrefPath: resolved.pathname + resolved.search,
        textDecoration: cs.textDecorationLine
      };
    });
    assert.ok(categoryAnchorStyle && categoryAnchorStyle.tag === "A", `[${mode}] Kartu kategori beranda harus berupa <a href>`);
    assert.equal(categoryAnchorStyle.hrefPath, expectedBouquetHref);
    assert.equal(categoryAnchorStyle.textDecoration, "none", `[${mode}] Tautan kartu kategori tidak boleh bergaris bawah`);

    // Verifikasi semua aset ikon GSC dapat diakses dengan HTTP 200
    for (const iconUrl of [
      "/favicon.ico",
      "/assets/images/storefront/icon-48.png",
      "/assets/images/storefront/icon-192.png",
      "/assets/images/storefront/icon-512.png",
      "/assets/images/storefront/apple-touch-icon.png"
    ])
    {
      const iconRes = await fetch(origin + iconUrl);
      assert.equal(iconRes.status, 200, `[${mode}] Ikon ${iconUrl} harus mengembalikan HTTP 200`);
    }
    checks.push(`[${mode}] Seluruh berkas ikon (favicon.ico, 48/192/512 PNG, apple-touch-icon) tersedia HTTP 200`);

    // Verifikasi halaman kategori berbasis ?domain=TANAMAN_HIAS memiliki judul & canonical khusus
    const domainUrl = origin + pageUrl("/kategori") + "?domain=TANAMAN_HIAS";
    await page.goto(domainUrl, { waitUntil: "networkidle0" });
    const domainPageInfo = await page.evaluate(() => ({
      title: document.title,
      canonical: document.querySelector('link[rel="canonical"]')?.getAttribute("href"),
      robots: document.querySelector('meta[name="robots"]')?.getAttribute("content")
    }));
    assert.equal(domainPageInfo.title, "Tanaman Hias | RylVa Green");
    assert.equal(domainPageInfo.canonical, "https://rylvagreen.biz.id" + expectedPlantsHref);
    assert.ok(domainPageInfo.robots.includes("index, follow"));
    checks.push(`[${mode}] Halaman kategori ?domain=TANAMAN_HIAS memiliki title & canonical khusus`);

    // Verifikasi halaman FAQ memuat JSON-LD FAQPage
    await page.goto(origin + pageUrl("/faq"), { waitUntil: "networkidle0" });
    const faqSchemas = await page.evaluate(() =>
      [...document.querySelectorAll('script[type="application/ld+json"]')].map((s) => JSON.parse(s.textContent)));
    const faqPageSchema = faqSchemas.find((s) => s["@type"] === "FAQPage");
    assert.ok(faqPageSchema && Array.isArray(faqPageSchema.mainEntity) && faqPageSchema.mainEntity.length >= 8,
      `[${mode}] Halaman FAQ harus memuat JSON-LD FAQPage dengan >= 8 pertanyaan`);
    checks.push(`[${mode}] Halaman ${pageUrl("/faq")} memuat JSON-LD FAQPage (${faqPageSchema.mainEntity.length} pertanyaan)`);

    // Verifikasi slug produk tidak ditemukan mengembalikan HTTP 404 asli (bukan Soft 404 HTTP 200)
    const missingProdRes = await fetch(
      origin + (isDirectory ? "/produk/?product=slug-tidak-ada-gsc-404" : "/produk/slug-tidak-ada-gsc-404")
    );
    assert.equal(missingProdRes.status, 404, `[${mode}] Slug produk tidak ditemukan harus mengembalikan HTTP 404`);
    const missingProdHtml = await missingProdRes.text();
    assert.ok(missingProdHtml.includes("noindex, nofollow, noarchive"), `[${mode}] Halaman produk 404 harus noindex`);
    checks.push(`[${mode}] Slug produk tidak ditemukan mengembalikan HTTP 404 asli + noindex`);

    await page.goto(origin + pageUrl("/tentang-kami"), { waitUntil: "networkidle0" });
    const aboutBannerVisible = await page.evaluate(() =>
    {
      const note = document.getElementById("storefront-preview-note");
      return note ? !note.hidden && getComputedStyle(note).display !== "none" : false;
    });
    assert.equal(aboutBannerVisible, false);
    checks.push(`[${mode}] Halaman publik ${pageUrl("/tentang-kami")} bebas banner pratinjau`);

    await page.goto(origin + pageUrl("/syarat-ketentuan"), { waitUntil: "networkidle0" });
    await page.click('a[href="#pemesanan"]');
    assert.equal(new URL(page.url()).pathname, pageUrl("/syarat-ketentuan"));
    assert.equal(new URL(page.url()).hash, "#pemesanan");
    checks.push(`[${mode}] Anchor #pemesanan pada ${pageUrl("/syarat-ketentuan")} tetap di URL bersih`);

    const productPath = isDirectory ? "/produk/?product=" + seeded.productSlug : "/produk/" + seeded.productSlug;
    await page.goto(origin + productPath, { waitUntil: "networkidle0" });
    const productMeta = await page.evaluate(() => ({
      title: document.title,
      logicalPath: window.RylvaQueryRouting?.location?.pathname,
      logicalProduct: new URLSearchParams(window.RylvaQueryRouting?.location?.search || "").get("product"),
      canonical: document.querySelector('link[rel="canonical"]')?.getAttribute("href"),
      ogImage: document.querySelector('meta[property="og:image"]')?.getAttribute("content"),
      productPriceOg: document.querySelector('meta[property="product:price:amount"]')?.getAttribute("content"),
      schemas: [...document.querySelectorAll('script[type="application/ld+json"]')].map((s) => JSON.parse(s.textContent))
    }));
    assert.equal(productMeta.logicalPath, "/pages/public/product-detail.html");
    assert.equal(productMeta.logicalProduct, seeded.productSlug);
    assert.equal(productMeta.canonical, expectedProdLoc);
    assert.ok(productMeta.title.includes("Monstera Deliciosa SEO"));
    assert.ok(productMeta.ogImage && productMeta.ogImage.includes("monstera-seo-cover.webp"),
      `[${mode}] og:image produk harus memakai foto asli (dapat: ${productMeta.ogImage})`);
    assert.equal(productMeta.productPriceOg, "185000");
    assert.ok(productMeta.schemas.some((s) => s["@type"] === "Product"
      && s.name === "Monstera Deliciosa SEO"
      && Array.isArray(s.image) && s.image.some((img) => img.includes("monstera-seo-cover.webp"))));
    checks.push(`[${mode}] Halaman produk ${productPath} memetakan parameter logis, canonical, title DB, foto og:image asli, dan JSON-LD Product`);

    // Uji klik produk dari /kategori/?domain=TANAMAN_HIAS -> bilah alamat bebas returnTo & returnKey, tombol Kembali tetap bekerja!
    const longMessyUrl = origin + productPath
      + (productPath.includes("?") ? "&" : "?")
      + "variant=5&returnTo=" + encodeURIComponent("/pages/public/category.html?domain=TANAMAN_HIAS")
      + "&returnKey=rylva-product-return-7b5899f4-51c8-4cb6-888f-b8d0d6eca1a9";
    await page.goto(longMessyUrl, { waitUntil: "networkidle0" });
    const cleanedBar = new URL(page.url());
    assert.equal(cleanedBar.searchParams.has("returnTo"), false, `[${mode}] Bilah alamat tidak boleh memuat returnTo`);
    assert.equal(cleanedBar.searchParams.has("returnKey"), false, `[${mode}] Bilah alamat tidak boleh memuat returnKey UUID`);
    assert.equal(cleanedBar.searchParams.get("variant"), "5", `[${mode}] Parameter variant tetap terjaga`);
    const hydratedReturn = await page.evaluate(() => ({
      returnTo: new URLSearchParams(window.RylvaQueryRouting.location.search).get("returnTo"),
      returnKey: new URLSearchParams(window.RylvaQueryRouting.location.search).get("returnKey")
    }));
    assert.equal(hydratedReturn.returnTo, "/pages/public/category.html?domain=TANAMAN_HIAS");
    assert.equal(hydratedReturn.returnKey, "rylva-product-return-7b5899f4-51c8-4cb6-888f-b8d0d6eca1a9");
    checks.push(`[${mode}] URL panjang returnTo/returnKey dibersihkan otomatis di address bar sementara navigasi Kembali tetap utuh`);

    // Uji /masuk dengan returnTo bersarang -> address bar jadi super bersih /masuk/ (tanpa ?returnTo=...), sementara returnTo logis tetap terhidrasi tanpa nesting!
    const nestedAuthUrl = origin + pageUrl("/masuk") + "?returnTo="
      + encodeURIComponent("/akun/?section=addresses&returnTo=%2Fpesanan%2F%3Forder%3DRV-1");
    await page.goto(nestedAuthUrl, { waitUntil: "networkidle0" });
    const loginCleanUrl = new URL(page.url());
    assert.equal(loginCleanUrl.pathname, pageUrl("/masuk"));
    assert.equal(loginCleanUrl.searchParams.has("returnTo"), false, `[${mode}] Bilah alamat ${pageUrl("/masuk")} harus bersih tanpa ?returnTo=`);
    const loginLogicalReturn = await page.evaluate(() => new URLSearchParams(window.RylvaQueryRouting.location.search).get("returnTo"));
    assert.equal(loginLogicalReturn, "/pages/customer/account.html?section=addresses");
    checks.push(`[${mode}] Halaman ${pageUrl("/masuk")} bebas query returnTo bersarang sementara tujuan kembali tetap tersimpan`);

    await page.goto(origin + pageUrl("/masuk"), { waitUntil: "networkidle0" });
    assert.equal(new URL(page.url()).pathname, pageUrl("/masuk"));
    await page.waitForFunction(() => Boolean(window.RylvaBackend));
    const custLogin = await page.evaluate(async ({ email, password }) =>
      window.RylvaBackend.channel("/auth/config").request("/auth/login", {
        email,
        password,
        captchaToken: "local-fixture-login"
      }), { email: seeded.customerEmail, password: seeded.password });
    assert.equal(custLogin.outcome, "authenticated");
    await page.goto(origin + pageUrl("/akun"), { waitUntil: "networkidle0" });
    assert.equal(new URL(page.url()).pathname, pageUrl("/akun"));
    assert.equal(new URL(page.url()).search, "");
    await page.waitForFunction(() => document.body.innerText.includes("Local Test customer") || document.body.innerText.includes("customer@auth.example.test"));
    checks.push(`[${mode}] Login pelanggan & halaman ${pageUrl("/akun")} berjalan penuh tanpa ?route=`);

    // Uji halaman detail pesanan: link lama orderId=<angka>&returnKey=<uuid>&from=orders otomatis jadi ?order=RV-... tanpa returnKey/from/angka!
    const messyOrderUrl = origin + pageUrl("/pesanan")
      + "?orderId=" + encodeURIComponent(seeded.orderId)
      + "&returnKey=caeb3b3e-12dd-4e6e-911c-11389bab51ff&from=orders";
    await page.goto(messyOrderUrl, { waitUntil: "networkidle0" });
    await page.waitForFunction((no) => document.body.innerText.includes(no), {}, seeded.orderNo);
    const cleanOrderBar = new URL(page.url());
    assert.equal(cleanOrderBar.pathname, pageUrl("/pesanan"));
    assert.equal(cleanOrderBar.searchParams.get("order"), seeded.orderNo, `[${mode}] URL pesanan harus memakai ?order=${seeded.orderNo} (bukan angka)`);
    assert.equal(cleanOrderBar.searchParams.has("orderId"), false, `[${mode}] Parameter orderId numerik tidak boleh tampil di address bar`);
    assert.equal(cleanOrderBar.searchParams.has("returnKey"), false, `[${mode}] Parameter returnKey UUID tidak boleh tampil di address bar`);
    assert.equal(cleanOrderBar.searchParams.has("from"), false, `[${mode}] Parameter from tidak boleh tampil di address bar`);
    checks.push(`[${mode}] Detail pesanan otomatis memendekkan URL menjadi ${pageUrl("/pesanan")}?order=${seeded.orderNo} tanpa ID angka, returnKey, maupun from`);

    const staffPage = await browser.newPage();
    await staffPage.setViewport({ width: 1440, height: 900 });
    staffPage.on("pageerror", (error) => errors.push(error.message));
    await staffPage.goto(origin + pageUrl("/staf/masuk"), { waitUntil: "networkidle0" });
    assert.equal(new URL(staffPage.url()).pathname, pageUrl("/staf/masuk"));
    await staffPage.waitForFunction(() => Boolean(window.RylvaBackend));
    const staffApi = (endpoint, body = null) => staffPage.evaluate(({ endpoint, body }) =>
      window.RylvaBackend.channel("/staff/auth/config").request(endpoint, body), { endpoint, body });
    await staffApi("/staff/auth/login", {
      email: staffEmail,
      password: seeded.password,
      captchaToken: "local-fixture-staff-login"
    });
    const mfaRes = await staffApi("/staff/auth/mfa", {
      method: "totp",
      code: totpCode(env),
      captchaToken: "local-fixture-staff-mfa"
    });
    assert.equal(mfaRes.outcome, "authenticated");

    await staffPage.goto(origin + pageUrl("/staf"), { waitUntil: "networkidle0" });
    assert.equal(new URL(staffPage.url()).pathname, pageUrl("/staf"));
    await staffPage.waitForFunction(() => document.body.innerText.includes("Operasional") || document.body.innerText.includes("Dashboard"));
    checks.push(`[${mode}] Login staf + MFA dan dashboard ${pageUrl("/staf")} berjalan di URL bersih`);

    await staffPage.goto(origin + pageUrl("/staf/status"), { waitUntil: "networkidle0" });
    await staffPage.waitForFunction(() => document.body.innerText.includes("Basis data"));
    assert.equal(new URL(staffPage.url()).pathname, pageUrl("/staf/status"));
    const statusLinks = await staffPage.$$eval("a[href]", (links) => links
      .filter((a) => a.origin === location.origin && !a.getAttribute("href").startsWith("#") && !a.pathname.startsWith("/assets/"))
      .map((a) => a.pathname));
    assert.ok(statusLinks.length > 0);
    assert.ok(statusLinks.every((p) => !p.includes("/index.php")), `Tautan halaman di ${mode} tidak boleh memakai /index.php`);
    checks.push(`[${mode}] Halaman ${pageUrl("/staf/status")} & tautan sidebar memakai URL bersih /staf/*`);
    await staffPage.close();

    await page.setViewport({ width: 390, height: 844 });
    await page.goto(origin + pageUrl("/katalog"), { waitUntil: "networkidle0" });
    const mobileOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    assert.equal(mobileOverflow, false);
    checks.push(`[${mode}] Tampilan mobile 390x844 pada ${pageUrl("/katalog")} bebas horizontal overflow`);

    assert.deepEqual(errors, []);
    return { mode, checks, errors };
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

async function verify()
{
  const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const env = { ...environment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const seeded = JSON.parse(runPhp("tests/integration/seo-routing-and-p5-ops.php", ["--seed"], env));

  const dummyOrigin = "http://127.0.0.1:4186";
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
  const htmlPages = [
    "/pages/public/home.html",
    "/pages/public/catalog.html",
    "/pages/public/product-detail.html",
    "/pages/public/category.html",
    "/pages/public/about.html",
    "/pages/public/faq.html",
    "/pages/public/contact.html",
    "/pages/public/terms-conditions.html",
    "/pages/auth/customer-login.html",
    "/pages/auth/staff-login.html",
    "/pages/customer/account.html",
    "/pages/customer/my-orders.html",
    "/pages/customer/order-detail.html",
    "/pages/customer/order-invoice.html",
    "/pages/staff/admin-dashboard.html",
    "/pages/staff/orders-queue.html",
    "/pages/staff/staff-help.html",
    "/pages/staff/staff-status.html"
  ];
  for (const logical of htmlPages)
  {
    const target = path.join(fixture.directory, "query", logical);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync("public" + logical, "utf8"), logical, dummyOrigin));
  }

  const prettyResult = await runBrowserMode("pretty", fixture, env, seeded, seeded.staffEmail);
  const directoryResult = await runBrowserMode("directory", fixture, env, seeded, "sa2-p5@auth.example.test");
  console.log(JSON.stringify({
    passed: true,
    modes: [prettyResult.mode, directoryResult.mode],
    checksTotal: prettyResult.checks.length + directoryResult.checks.length,
    errors: [...prettyResult.errors, ...directoryResult.errors]
  }, null, 2));
}

verify().catch((error) =>
{
  console.error(error.stack || error);
  process.exitCode = 1;
});
