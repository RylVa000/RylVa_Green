"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const runtime = require("./browser-runtime.cjs");
const { freePort } = require("./verify-auth-http.cjs");
const ROOT = path.resolve(__dirname, "../..");
const OUTPUT = path.join(ROOT, "storage/reports/access-catalog-flows");

async function verify()
{
  fs.mkdirSync(OUTPUT, { recursive: true });
  fs.writeFileSync(path.join(OUTPUT, "browser-errors.log"), "");
  const origin = "http://127.0.0.1:" + await freePort();
  const server = spawn(process.execPath, ["tools/preview/serve-dashboard.cjs"],
  {
    cwd: ROOT,
    env: { ...process.env, BACKEND_ENABLED: "false", RYLVA_PREVIEW_PORT: new URL(origin).port },
    stdio: "ignore",
    windowsHide: true
  });
  let browser;
  const checks = [];
  const screenshots = [];
  const errors = [];
  const check = (condition, message) =>
  {
    assert.ok(condition, message);
    checks.push(message);
  };
  try
  {
    let ready = false;
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        ready = (await fetch(origin + "/__preview/access-catalog")).status === 200;
        if (ready)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    check(ready, "The development-only flow workbench is available");
    browser = await runtime.launch({ headless: true, pipe: true });
    const page = await browser.newPage();
    page.setDefaultTimeout(12000);
    page.on("pageerror", (error) =>
    {
      errors.push(error.message);
      fs.appendFileSync(path.join(OUTPUT, "browser-errors.log"), page.url() + "\n" + error.stack + "\n");
    });
    const open = async (route, selector) =>
    {
      await page.goto(origin + route);
      await page.waitForSelector(selector);
      await page.evaluate(() => document.fonts.ready);
    };
    const capture = async (name, fullPage = true) =>
    {
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "No horizontal overflow: " + name);
      await page.screenshot({ path: path.join(OUTPUT, name + ".png"), fullPage });
      screenshots.push(name + ".png");
    };

    for (const width of (process.argv.includes("--quick") ? [] : [1440, 390, 320]))
    {
      await page.setViewport({ width, height: 1000 });
      for (const view of ["activation", "activation-mfa", "activation-backup", "backup-used", "mfa-reset-pending"])
      {
        await open("/pages/auth/staff-login.html?role=superadmin&view=" + view, "#auth-title");
        await capture("staff-" + view + "-" + width);
      }
      for (const scenario of ["new", "linked", "local", "pending", "cancelled", "unverified", "conflict", "expired", "providerError"])
      {
        await open("/pages/auth/customer-login.html?preview=auth&googleFlow=" + scenario, "#google-feedback");
        await capture("google-" + scenario + "-" + width);
      }
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await open("/pages/auth/staff-login.html?view=activation&role=superadmin", "#new-password");
    await page.type("#new-password", "ContohStafSandi2026");
    await page.type("#confirm-password", "ContohStafSandi2026");
    await page.click('[data-form="activation"] [type="submit"]');
    await page.waitForSelector("#auth-enrollment-key");
    await page.type("#code", "000000");
    await page.click('[data-form="activation-mfa"] [type="submit"]');
    check(await page.$eval("#code", (input) => input.getAttribute("aria-invalid") === "true" && !input.disabled),
      "A wrong MFA fixture code stays editable without advancing activation");
    await page.type("#code", "123456");
    await page.click('[data-form="activation-mfa"] [type="submit"]');
    await page.waitForSelector("#backup-saved");
    check(await page.$eval('[data-form="activation-backup"] [type="submit"]', (button) => button.disabled),
      "SuperAdmin activation asks the reviewer to save backup codes before finishing");
    const downloads = fs.mkdtempSync(path.join(OUTPUT, "downloads-"));
    const session = await page.createCDPSession();
    await session.send("Page.setDownloadBehavior", { behavior: "allow", downloadPath: downloads });
    await page.click('[data-auth-command="download-codes"]');
    const codesFile = path.join(downloads, "rylva-kode-cadangan-contoh.txt");
    for (let attempt = 0; attempt < 30 && !fs.existsSync(codesFile); attempt++)
    {
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    check(fs.existsSync(codesFile) && fs.readFileSync(codesFile, "utf8").includes("BUKAN KODE AKUN NYATA"),
      "The backup-code download creates a clearly marked example file inside the test workspace");
    await page.click("#backup-saved");
    await page.click('[data-form="activation-backup"] [type="submit"]');
    await page.waitForFunction(() => document.getElementById("auth-title").textContent.includes("Akhir pratinjau"));
    check(!page.url().includes("ContohStaf") && !page.url().includes("123456"), "Staff secrets remain outside navigation URLs");
    await open("/pages/auth/staff-login.html?view=backup-code&role=superadmin", "#backup-code");
    await page.type("#backup-code", "DEMO-0001");
    await page.click('[data-form="backup-code"] [type="submit"]');
    await page.waitForFunction(() => document.getElementById("auth-title").textContent.includes("Akhir pratinjau"));
    await page.goBack();
    await page.waitForSelector("#backup-code");
    await page.type("#backup-code", "DEMO-0001");
    await page.click('[data-form="backup-code"] [type="submit"]');
    await page.waitForFunction(() => document.getElementById("auth-title").textContent.includes("tidak dapat digunakan"));
    check(await page.$("#backup-code") === null, "A consumed example backup code cannot finish the recovery flow twice");

    await open("/pages/auth/customer-login.html?preview=auth&googleFlow=new", "#google-feedback");
    await page.click('[data-google-action="create"]');
    check(await page.$eval("#google-feedback", (element) => element.textContent.includes("Setujui")),
      "New Google account review requires policy consent");
    await page.click("#google-consent");
    await page.click('[data-google-action="create"]');
    await page.waitForSelector('[data-google-action="account"]');
    check(await page.$eval("#auth-title", (element) => element.textContent.includes("Pratinjau")),
      "Google preview completion does not claim a real server session");
    await page.click('[data-google-action="account"]');
    await page.waitForSelector("#account-panel-title");
    check(await page.$eval("#account-panel-title", (element) => element.textContent === "Keamanan Akun")
      && new URL(page.url()).searchParams.get("state") === "googleOnly", "A new Google account review continues to the correct account method");

    await open("/pages/auth/customer-login.html?preview=auth&googleFlow=local", "#google-password");
    await page.type("#google-password", "incorrect");
    await page.click("#google-proof [type=submit]");
    check(await page.$eval("#google-feedback", (element) => element.textContent.includes("belum sesuai")),
      "An existing local account is not automatically linked without ownership proof");
    await page.click('[data-google-action="request-code"]');
    await page.waitForSelector("#google-code");
    check(await page.$eval('[data-google-action="resend"]', (button) => button.disabled), "The Google proof code respects its resend cooldown");
    await page.type("#google-code", "000000");
    await page.click("#google-code");
    await page.type("#google-code", "123456");
    await page.waitForSelector('[data-google-action="account"]');
    check(await page.$("#google-password") === null, "The six-digit Google email proof advances automatically and discards credential fields");
    await capture("google-proof-complete");
    await open("/pages/auth/customer-login.html?preview=auth&googleFlow=local", "#google-password");
    await page.click('[data-google-action="request-code"]');
    await page.waitForSelector("#google-code");
    await page.setOfflineMode(true);
    await page.type("#google-code", "123456");
    check(await page.$eval("#google-code", (input) => input.value === "123456" && !input.disabled),
      "An offline Google proof retains the entered code without completing linking");
    await page.setOfflineMode(false);
    await page.click('[data-google-action="retry-code"]');
    await page.waitForSelector('[data-google-action="account"]');
    check(Boolean(await page.$('[data-google-action="account"]')), "Google proof resumes through an explicit retry after reconnection");
    await open("/pages/auth/customer-login.html?preview=auth&googleFlow=local", "#google-password");
    await page.click('[data-google-action="request-code"]');
    await page.waitForSelector("#google-code");
    for (let attempt = 0; attempt < 5; attempt++)
    {
      await page.type("#google-code", "000000");
    }
    check(await page.$eval("#google-code", (input) => input.readOnly), "Five incorrect Google email proofs lock the current code");
    await page.evaluate(() =>
    {
      const originalNow = Date.now.bind(Date);
      Date.now = () => originalNow() + 61000;
    });
    await page.waitForFunction(() => !document.querySelector('[data-google-action="resend"]').disabled);
    await page.click('[data-google-action="resend"]');
    check(await page.$eval("#google-code", (input) => !input.readOnly && input.value === ""),
      "Requesting a new code restores editing after the resend cooldown");
    await page.evaluate(() =>
    {
      const originalNow = Date.now.bind(Date);
      Date.now = () => originalNow() + 600001;
    });
    await page.type("#google-code", "123456");
    check(await page.$eval("#google-code", (input) => input.readOnly), "Expired Google proof codes cannot complete linking");

    await open("/pages/auth/customer-login.html?preview=auth&googleFlow=providerError", "#google-feedback");
    await page.click('[data-google-action="retry"]');
    check(Boolean(await page.$("#google-consent")), "A provider error can restart Google review");
    await page.click('[data-google-action="cancel"]');
    await page.waitForSelector("#auth-form");
    check(new URL(page.url()).pathname.endsWith("customer-login.html") && !page.url().includes("googleFlow"),
      "Cancelling Google returns to the original login form without linking an account");
    await page.click('[data-auth-action="google"]');
    await page.waitForSelector("#google-consent");
    check(Boolean(await page.$("#google-consent")), "The existing login Google button opens the interactive review flow locally");

    await open("/pages/customer/account.html?state=emailPending&section=profile", '[data-account-action="verifyEmail"]');
    await page.click('[data-account-action="verifyEmail"]');
    await page.waitForSelector(".account-change-summary");
    check(await page.$$eval(".account-change-summary dd", (items) => items.length === 2 && items[0].textContent !== items[1].textContent),
      "Email verification shows current and pending addresses as separate values");
    await capture("account-email-review");
    for (const width of [390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      await page.focus("#account-submit");
      check(await page.$eval("#account-submit", (button) =>
      {
        const bounds = button.getBoundingClientRect();
        return bounds.top >= 0 && bounds.bottom <= innerHeight;
      }), "Email verification actions remain reachable with keyboard focus at " + width + "px");
      await capture("account-email-review-" + width);
    }
    await page.setViewport({ width: 1440, height: 1000 });
    await open("/pages/customer/account.html?state=deletionPending&section=privacy", ".account-process");
    check(await page.$$eval('.account-process [aria-current="step"]', (items) => items.length === 1),
      "Account deletion distinguishes a request from completed anonymisation");
    await capture("account-deletion-pending");
    for (const width of [390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      await capture("account-deletion-pending-" + width);
    }
    await page.setViewport({ width: 1440, height: 1000 });

    await open("/pages/staff/products.html?product=ficus&tab=stock", "#product-detail-view a[target=_blank]");
    const sourceName = await page.$eval("#product-detail-view h2", (element) => element.textContent);
    const expectedStock = await page.evaluate(() => catalogStock(findCatalogProduct("ficus").variants[0]).available);
    const targetPromise = browser.waitForTarget((target) => target.url().includes("preview=staff-catalog"));
    await page.click("#product-detail-view a[target=_blank]");
    const target = await targetPromise;
    const preview = await target.page();
    preview.on("pageerror", (error) => errors.push(error.message));
    await preview.waitForSelector("#product-add");
    check(await preview.$eval("#product-content h1", (element) => element.textContent) === sourceName,
      "The storefront preview uses the product selected in the Admin panel");
    check(await preview.$eval(".product-stock", (element, stock) => element.textContent.includes(String(stock)), expectedStock),
      "Storefront availability comes from the selected location ledger minus reservations");
    check(await preview.$eval("#product-add", (button) => button.disabled)
      && await preview.$eval("#product-buy", (button) => button.disabled),
      "Publishing preview cannot place an order or alter cart data");
    check(new URL(page.url()).searchParams.get("tab") === "stock", "Opening storefront preview preserves the Admin tab and filters");
    for (const width of [1440, 390, 320])
    {
      await preview.setViewport({ width, height: 1000 });
      check(await preview.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "Publishing preview fits " + width + "px");
      check(await preview.$eval(".product-actions", (bar, mobile) => (getComputedStyle(bar).display === "none") === mobile,
        width < 768), "The publishing preview shows the purchase actions only at desktop width at " + width + "px");
      await preview.screenshot({ path: path.join(OUTPUT, "catalog-public-" + width + ".png"), fullPage: true });
      screenshots.push("catalog-public-" + width + ".png");
    }
    await preview.close();
    await open("/pages/staff/products.html?product=ficus&mode=edit", "#product-name");
    await page.$eval("#product-name", (input) =>
    {
      input.value = "Ficus Draf Pratinjau";
      input.dispatchEvent(new Event("input", { bubbles: true }));
      input.dispatchEvent(new Event("change", { bubbles: true }));
    });
    await page.select("#product-status", "inactive");
    if (!await page.$eval(".product-readiness-disclosure", (element) => element.open))
    {
      await page.click(".product-readiness-disclosure > summary");
    }
    const draftTargetPromise = browser.waitForTarget((target) => target.url().includes("preview=staff-catalog"));
    await page.click('#product-readiness a[target="_blank"]');
    const draftTarget = await draftTargetPromise;
    const draftPreview = await draftTarget.page();
    await draftPreview.waitForSelector("#product-title");
    check(await draftPreview.$eval("#product-title", (element) => element.textContent) === "Ficus Draf Pratinjau",
      "Draft preview uses unsaved editor values");
    check(await draftPreview.$eval("#storefront-preview-note", (element) => element.textContent.includes("belum disimpan")
      && element.textContent.includes("nonaktif")), "Inactive drafts are identified without publishing them");
    check(await page.evaluate(() => findCatalogProduct("ficus").name) === sourceName,
      "Previewing a draft leaves the saved catalog fixture unchanged");
    await draftPreview.close();
    await page.evaluate(() =>
    {
      document.getElementById("product-conflict-save").checked = true;
      document.getElementById("product-editor-form").requestSubmit();
    });
    await page.waitForSelector("#product-reload-latest");
    check(await page.$eval("#product-name", (input) => input.value === "Ficus Draf Pratinjau")
      && await page.evaluate(() => findCatalogProduct("ficus").name.endsWith(" — diperbarui")),
      "A concurrent catalog change refuses to overwrite the latest version and preserves draft input");
    check(await page.$$eval("#product-editor-errors dd", (items) => items.length === 2
      && items[0].textContent !== items[1].textContent),
      "The conflict compares the latest changed value with the unsaved draft");
    for (const width of [1440, 320])
    {
      await page.setViewport({ width, height: 1000 });
      await page.$eval("#product-editor-errors", (element) => element.scrollIntoView({ block: "start" }));
      check(await page.$eval("#product-editor-errors h2", (heading) =>
        heading.getBoundingClientRect().top >= document.querySelector(".product-editor-nav").getBoundingClientRect().bottom),
        "The conflict heading stays below the sticky editor navigation at " + width + "px");
      check(await page.$eval(".skip-link", (link) => link.getBoundingClientRect().bottom <= 0),
        "The skip link stays outside the viewport until keyboard focus at " + width + "px");
      await capture("catalog-edit-conflict-" + width, false);
    }
    await page.click("#product-reload-latest");
    await page.waitForSelector("#product-confirm[open]");
    await page.$eval('#product-confirm [value="cancel"]', (cancelButton) => new Promise((resolve) =>
    {
      cancelButton.closest("dialog").addEventListener("close", () => resolve(), { once: true });
      cancelButton.click();
    }));
    check(await page.$eval("#product-name", (input) => input.value === "Ficus Draf Pratinjau"),
      "Cancelling reload retains the unsaved catalog draft");
    await page.click("#product-reload-latest");
    await page.waitForSelector("#product-confirm[open]");
    await page.click("#product-confirm-submit");
    await page.waitForFunction(() => document.getElementById("product-name")?.value.endsWith(" — diperbarui")
      && !productDirty);
    check(true, "Explicitly confirming reload starts from the latest catalog version");
    await page.evaluate(() =>
    {
      const reason = document.getElementById("product-editReason");
      reason.value = "Melengkapi informasi produk setelah review.";
      reason.dispatchEvent(new Event("input", { bubbles: true }));
      document.getElementById("product-editor-form").requestSubmit();
      setTimeout(() => findCatalogProduct("ficus").name += " — revisi berikutnya", 50);
    });
    await page.waitForFunction(() => document.getElementById("product-reload-latest")
      && !document.getElementById("product-editor-errors").hidden);
    check(await page.evaluate(() => !productSaving && findCatalogProduct("ficus").name.endsWith(" — revisi berikutnya")),
      "A catalog change during the save request is also protected against overwrite");
    await page.click("#product-reload-latest");
    await page.waitForSelector("#product-confirm[open]");
    await page.click("#product-confirm-submit");
    await page.waitForFunction(() => document.getElementById("product-name")?.value.endsWith(" — revisi berikutnya")
      && !productDirty);
    await page.evaluate(() =>
    {
      const reason = document.getElementById("product-editReason");
      reason.value = "Diperiksa ulang setelah perubahan bersamaan.";
      reason.dispatchEvent(new Event("input", { bubbles: true }));
      document.getElementById("product-editor-form").requestSubmit();
    });
    await page.waitForFunction(() => catalogState.mode === "view");
    check(await page.evaluate(() => !productDirty && !productSaving),
      "The editor can successfully save again after reviewing a concurrent change");
    await page.setViewport({ width: 1440, height: 1000 });
    check(await page.evaluate(() =>
    {
      const stored = [...Object.values(localStorage), ...Object.values(sessionStorage)].join("\n");
      return !stored.includes("ContohStafSandi2026") && !stored.includes("ContohSandi2026")
        && !stored.includes("GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ");
    }), "Reviewing flows does not persist passwords or the enrollment key");

    const guarded = await browser.newPage();
    await guarded.setRequestInterception(true);
    guarded.on("request", (request) =>
    {
      const route = new URL(request.url()).pathname;
      if (request.resourceType() === "document" && ["/pages/auth/customer-login.html", "/pages/auth/staff-login.html", "/pages/public/product-detail.html"].includes(route))
      {
        const html = fs.readFileSync(path.join(ROOT, "public", route), "utf8")
          .replace(/<html\b[^>]*>/, '<html lang="id" data-backend-enabled="true">');
        request.respond({ status: 200, contentType: "text/html", body: html });
      }
      else
      {
        request.continue();
      }
    });
    await guarded.goto(origin + "/pages/auth/customer-login.html?preview=auth&googleFlow=new");
    await guarded.waitForFunction(() => document.getElementById("customer-auth-root").getAttribute("aria-busy") === "false");
    check(await guarded.$("#google-consent") === null, "A backend-enabled page cannot activate the Google design fixture");
    await guarded.goto(origin + "/pages/auth/staff-login.html?view=activation-mfa&role=superadmin");
    await guarded.waitForSelector("#auth-title");
    check(await guarded.$("#auth-enrollment-key") === null && await guarded.$eval(".auth-preview", (element) => element.hidden),
      "A backend-enabled staff page never exposes example enrollment secrets or development controls");
    await guarded.goto(origin + "/pages/public/product-detail.html?preview=staff-catalog&snapshot=00000000-0000-0000-0000-000000000000");
    check(await guarded.evaluate(() => !window.RylvaCatalogPublishingPreview.enabled
      && !window.RylvaProductDetailAdapter?.isPublishingPreview),
      "Backend pages cannot replace the product source with browser storage snapshots");
    await guarded.close();
    fs.writeFileSync(path.join(OUTPUT, "browser-errors.json"), JSON.stringify(errors, null, 2));
    check(errors.length === 0, "No JavaScript exceptions in reviewed flows: " + errors.join(" | "));
    fs.writeFileSync(path.join(OUTPUT, "tests.json"), JSON.stringify(
    { passed: true, checkedAt: new Date().toISOString(), count: checks.length, checks, screenshots,
      browserErrors: errors, realAccountsCreated: 0, realEmailsSent: 0, productionPublished: false }, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, screenshots: screenshots.length }));
  }
  finally
  {
    await browser?.close();
    server.kill();
  }
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
