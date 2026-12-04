"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const puppeteer = require("./browser-runtime.cjs");
const BASE_URL = process.env.RYLVA_HOME_URL || "http://127.0.0.1:4185";
const OUTPUT = path.resolve("storage/reports/cart-stock-ui");

async function verify()
{
  fs.mkdirSync(OUTPUT, { recursive: true });
  const checks = [];
  const errors = [];
  const browser = await puppeteer.launch({ headless: true, pipe: true });
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  page.on("pageerror", (error) => errors.push(error.message));
  const check = (condition, message) =>
  {
    assert.ok(condition, message);
    checks.push(message);
  };
  async function open(route = "/pages/public/home.html")
  {
    await page.goto(BASE_URL + route, { waitUntil: "networkidle0" });
    await page.evaluate(() => document.fonts.ready);
  }
  async function count()
  {
    return page.$eval(".storefront-cart-count", (badge) =>
    ({ text: badge.textContent, hidden: badge.hidden, display: getComputedStyle(badge).display }));
  }
  try
  {
    await open();
    check((await count()).hidden && (await count()).text === "0", "A fresh homepage has no cart badge");
    check((await page.evaluate(() => window.RylvaCartPreviewRepository.load())).items.length === 0,
      "An ordinary first visit never creates the two fixture items");
    check(await page.evaluate(() => localStorage.getItem("rylva-cart-preview-guest-v1")) === null,
      "Visiting the homepage does not persist a synthetic cart");
    await page.click('.home-product [data-purchase-action="add"]:not([disabled])');
    await page.waitForFunction(() => document.querySelector(".storefront-cart-count").textContent === "1");
    check(!(await count()).hidden, "Adding a product shows a badge with one unit");
    await page.reload({ waitUntil: "networkidle0" });
    check((await count()).text === "1" && !(await count()).hidden, "The chosen product survives a reload without fixture items");
    await open("/pages/public/about.html");
    check((await count()).text === "1" && !(await count()).hidden, "An information page uses the same saved cart count");
    await open("/pages/customer/cart.html");
    check((await count()).text === "1" && !(await count()).hidden, "The cart page shows the selected item without adding defaults");
    await page.evaluate(() => window.RylvaStorefrontCartBadge.update(0));
    check((await count()).hidden && (await count()).display === "none", "A zero count is actually hidden by the rendered stylesheet");
    await page.evaluate(() =>
    {
      localStorage.setItem("rylva-cart-preview-guest-v1", JSON.stringify(
      {
        version: 1,
        expiresAt: Date.now() + 86400000,
        items: [{ productId: "example-monstera", variantId: "example-large", quantity: 3 }]
      }));
    });
    await open();
    check((await count()).text === "3" && !(await count()).hidden, "An existing version-one cart is preserved");
    await open("/pages/customer/cart.html");
    check((await count()).text === "3", "Cart and header consistently count units rather than product types");
    for (const route of ["account", "checkout", "my-orders", "order-detail", "payment"])
    {
      await open("/pages/customer/" + route + ".html");
      check((await count()).text === "3" && !(await count()).hidden,
        "The shared cart reader preserves the saved count on " + route);
    }
    await page.evaluate(() => localStorage.removeItem("rylva-cart-preview-guest-v1"));
    await open("/pages/customer/cart.html");
    check(Boolean(await page.$("#cart-empty-title")) && (await count()).hidden, "An empty ordinary cart renders its empty state");
    await open("/pages/customer/cart.html?preview=cart&state=normal");
    check((await page.evaluate(() => window.RylvaCartPreviewRepository.load())).items.length === 2,
      "The explicit local workbench still exposes its fixture scenarios");

    for (const width of [320, 360, 390, 430, 600, 768, 1440])
    {
      await page.setViewport({ width, height: 900, isMobile: width <= 600, hasTouch: width <= 600 });
      await open();
      await page.evaluate(async () =>
      {
        document.querySelectorAll("img").forEach((image) => image.loading = "eager");
        await Promise.all([...document.images].map((image) => image.decode().catch(() => {})));
      });
      const geometry = await page.$$eval(".home-main .home-product", (cards) => cards.map((card) =>
      {
        const stock = card.querySelector(".home-stock").getBoundingClientRect();
        const photo = card.querySelector(".home-product-picture").getBoundingClientRect();
        const sale = card.querySelector(".home-product-discount")?.getBoundingClientRect();
        return {
          insetTop: stock.top - photo.top,
          insetRight: photo.right - stock.right,
          inside: stock.left >= photo.left && stock.right <= photo.right && stock.bottom <= photo.bottom,
          overlapsSale: Boolean(sale && stock.left < sale.right && stock.right > sale.left
            && stock.top < sale.bottom && stock.bottom > sale.top),
          position: getComputedStyle(card.querySelector(".home-stock")).position
        };
      }));
      check(geometry.length === 8, "Eight product cards render at " + width);
      if (width <= 600)
      {
        check(geometry.every((item) => item.inside && item.insetTop >= 0 && item.insetTop <= 8
          && item.insetRight >= 0 && item.insetRight <= 8 && !item.overlapsSale),
        "Stock labels stay in the photo's upper-right corner without covering discounts at " + width);
      }
      else
      {
        check(geometry.every((item) => item.position === "static"), "Desktop stock labels remain beside the heading at " + width);
      }
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "No horizontal overflow at " + width);
      if ([390, 1440].includes(width))
      {
        await (await page.$("header")).screenshot({ path: path.join(OUTPUT, "header-" + width + ".png") });
        await (await page.$("#home-recommendations")).screenshot({ path: path.join(OUTPUT, "products-" + width + ".png") });
      }
    }
    assert.deepEqual(errors, []);
    checks.push("No uncaught browser errors");
    const report = { passed: true, checks, count: checks.length, browser: "Chromium headless",
      deviceEvidence: "Emulated mobile viewports; no physical-device verification", remoteOperations: 0 };
    fs.writeFileSync(path.join(OUTPUT, "tests.json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, output: OUTPUT }));
  }
  finally
  {
    await browser.close();
  }
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
