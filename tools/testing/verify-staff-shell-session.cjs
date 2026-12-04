"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { runPhp, freePort } = require("./verify-auth-http.cjs");
const browserRuntime = require("./browser-runtime.cjs");
const { adaptJavaScript, adaptHtml } = require("../maintenance/prepare-query-routing.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv.includes("mariadb") ? "mariadb" : "mysql";
const QUERY_MODE = process.argv.includes("--query");

async function verify()
{
  const output = path.join(ROOT, "storage/reports/foundation/staff-shell-session", ENGINE,
    QUERY_MODE ? "query" : "direct");
  fs.mkdirSync(output, { recursive: true });
  const pagePaths = ["staff", "superadmin"].flatMap((directory) =>
    fs.readdirSync(path.join(ROOT, "public/pages", directory)).filter((file) => file.endsWith(".html"))
      .map((file) => "/pages/" + directory + "/" + file));
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [ENGINE]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [ENGINE]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const logicalPath = (value) => new URL(value).searchParams.get("route") || new URL(value).pathname;
  const route = (value) =>
  {
    const logical = new URL(value, baseUrl);
    if (!QUERY_MODE)
    {
      return logical.href;
    }
    const physical = new URL("/index.php", baseUrl);
    physical.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((entry, key) => physical.searchParams.append(key, entry));
    return physical.href;
  };
  if (QUERY_MODE)
  {
    const prepareScripts = (directory) =>
    {
      for (const entry of fs.readdirSync(path.join(ROOT, "public", directory), { withFileTypes: true }))
      {
        const relative = directory + "/" + entry.name;
        if (entry.isDirectory())
        {
          prepareScripts(relative);
        }
        else if (relative.endsWith(".js") && !relative.endsWith("/query-routing.js"))
        {
          const target = path.join(fixture.directory, "query", relative);
          fs.mkdirSync(path.dirname(target), { recursive: true });
          fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(path.join(ROOT, "public", relative), "utf8")));
        }
      }
    };
    prepareScripts("assets/js");
    for (const pagePath of [...pagePaths, "/pages/auth/staff-login.html"])
    {
      const target = path.join(fixture.directory, "query", pagePath);
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(ROOT, "public", pagePath), "utf8"), pagePath, baseUrl));
    }
  }
  const server = spawn(PHP, ["-d", "display_errors=0", "-S", new URL(baseUrl).host, "tests/fixtures/auth-router.php"],
  {
    cwd: ROOT, windowsHide: true, stdio: "ignore",
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: baseUrl, RYLVA_AUTH_QUERY_MODE: String(QUERY_MODE) }
  });
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  let browser;
  try
  {
    for (let attempt = 0; attempt < 40; attempt++)
    {
      try
      {
        if ((await fetch(route("/staff/auth/config"))).ok)
        {
          break;
        }
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    browser = await browserRuntime.launch({ headless: true });
    const page = await browser.newPage();
    const errors = [];
    await page.setViewport({ width: 1440, height: 1000 });
    let abortSessionOnce = false;
    let interruptedSessionReads = 0;
    const preparePage = async (target) =>
    {
      target.on("pageerror", (error) => errors.push(error.message));
      await target.setRequestInterception(true);
      target.on("request", (request) =>
      {
        if (abortSessionOnce && request.method() === "GET" && logicalPath(request.url()) === "/staff/auth/session")
        {
          abortSessionOnce = false;
          interruptedSessionReads++;
          request.abort("failed");
          return;
        }
        if (new URL(request.url()).origin !== baseUrl)
        {
          request.respond({ status: 200, contentType: "text/javascript",
            body: request.url().startsWith("https://cdn.tailwindcss.com") ? "window.tailwind = {};" : "" });
        }
        else
        {
          request.continue();
        }
      });
    };
    await preparePage(page);
    const ready = (target = page) => target.waitForFunction(() => document.documentElement.dataset.staffSession === "ready");
    const signIn = async (email) =>
    {
      await page.goto(route("/pages/auth/staff-login.html"));
      await page.waitForFunction(() => Boolean(window.RylvaBackend));
      const outcome = await page.evaluate(async (email, password, code) =>
      {
        const client = window.RylvaBackend.channel("/staff/auth/config");
        await client.loadConfiguration();
        await client.request("/staff/auth/login", { email, password, captchaToken: "local-fixture-staff-login" });
        return (await client.request("/staff/auth/mfa", { code, captchaToken: "local-fixture-staff-mfa" })).outcome;
      }, email, fixture.password, control("totp"));
      check(outcome === "authenticated", "The shell test uses a real verified " + (email.startsWith("superadmin") ? "SuperAdmin" : "Admin") + " session");
    };
    await signIn("superadmin@auth.example.test");
    const originalId = await page.evaluate(async () =>
      (await window.RylvaBackend.channel("/staff/auth/config").request("/staff/auth/session")).account.id);
    for (const pagePath of pagePaths)
    {
      await page.goto(route(pagePath));
      await ready();
      await page.waitForFunction(() => document.getElementById("profile-name")?.textContent === "Local Test superadmin");
      check(await page.evaluate(() => document.documentElement.dataset.staffRole === "SUPERADMIN"
        && document.getElementById("profile-name").textContent === "Local Test superadmin"),
      "Verified SuperAdmin identity survives navigation to " + pagePath);
      check(await page.evaluate(() => [...document.querySelectorAll(".product-preview-controls, .staff-preview-controls")]
        .every((control) => getComputedStyle(control).display === "none")),
      "Live role simulation controls are hidden on " + pagePath);
    }
    abortSessionOnce = true;
    await page.goto(route("/pages/staff/staff-profile.html?role=admin&actor=sa-02"));
    await ready();
    await page.waitForSelector('[data-profile-action="edit-profile"]');
    check(interruptedSessionReads === 1, "One interrupted session read recovers without repeating authentication or showing a fixture identity");
    check(await page.$eval("#support-root", (element) => element.textContent.includes("superadmin@auth.example.test")
      && !element.textContent.includes("superadmin@rylva.green") && !element.textContent.includes("Nadia Putri")),
    "The account settings body uses the signed-in identity instead of a fixture account");
    check(await page.evaluate(async () =>
    {
      const logout = document.getElementById("staff-shell-logout");
      await window.RylvaStaffSession.check();
      return logout === document.getElementById("staff-shell-logout");
    }), "Rechecking the same profile preserves its controls and keyboard focus");
    check(await page.evaluate(() => document.querySelector('[data-hub-action="edit-profile"]') === null),
      "Live account settings do not simulate saving profile or password changes");
    check(await page.evaluate(async (id) =>
      (await window.RylvaBackend.channel("/staff/auth/config").request("/staff/auth/session")).account.id === id, originalId),
    "Changing menu tabs and forged actor parameters does not change the server account");
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "The real staff profile fits at " + width + "px");
      await page.screenshot({ path: path.join(output, "staff-profile-" + width + ".png"), fullPage: true });
    }
    await page.setViewport({ width: 1440, height: 1000 });
    const otherTab = await browser.newPage();
    await preparePage(otherTab);
    await otherTab.goto(route("/pages/staff/staff-profile.html"));
    await ready(otherTab);
    await otherTab.waitForSelector('[data-profile-action="edit-profile"]');
    await Promise.all([
      otherTab.waitForNavigation({ waitUntil: "domcontentloaded" }),
      otherTab.click("#staff-shell-logout")
    ]);
    check(logicalPath(otherTab.url()) === "/pages/auth/staff-login.html", "Logout from account settings ends the real staff session");
    await page.bringToFront();
    await page.waitForFunction(() => Boolean(document.querySelector('[data-form="login"]')));
    check(logicalPath(page.url()) === "/pages/auth/staff-login.html", "Another open staff tab rechecks the revoked session when shown");
    await otherTab.close();
    await page.goto(route("/pages/staff/staff-profile.html?role=superadmin"));
    await page.waitForFunction(() => Boolean(document.querySelector('[data-form="login"]')));
    check(logicalPath(page.url()) === "/pages/auth/staff-login.html", "Opening account settings after logout never restores a preview identity");
    control("reset-rate-fixture");
    await signIn("admin@auth.example.test");
    for (const pagePath of ["/pages/staff/admin-dashboard.html", "/pages/staff/staff-profile.html", "/pages/staff/products.html", "/pages/superadmin/audit-log.html"])
    {
      await page.goto(route(pagePath + "?role=superadmin"));
      await ready();
      check(await page.evaluate(() => document.documentElement.dataset.staffRole === "ADMIN"
        && document.getElementById("profile-name").textContent === "Local Test admin"),
      "Verified Admin identity and role override the URL on " + pagePath);
    }
    await page.goto(route("/pages/superadmin/system-parameters.html?role=superadmin"));
    await page.waitForFunction(() => document.documentElement.dataset.staffSession === "denied");
    check(await page.$eval(".app-shell", (element) => getComputedStyle(element).display === "none"),
      "An Admin cannot open the privileged settings shell by forging a role parameter");
    await page.goto(route("/pages/staff/products.html?role=admin"));
    await ready();
    check(await page.evaluate(() =>
    {
      const url = new URL(location.href);
      url.searchParams.set("role", "superadmin");
      history.pushState(null, "", url);
      window.dispatchEvent(new PopStateEvent("popstate"));
      return document.documentElement.dataset.staffRole === "ADMIN"
        && new URL(location.href).searchParams.get("role") === "admin";
    }), "In-document history navigation cannot replace the verified role with a preview role");
    check(errors.length === 0, "All staff tabs finish without browser exceptions");
    const files = [...pagePaths.map((value) => "public" + value), "public/assets/js/shared/staff-session.js",
      "public/assets/css/shared/staff-session.css", "public/assets/js/staff/support/staff-profile-backend.js",
      "public/assets/js/staff/support/staff-profile.js", "public/assets/js/staff/dashboard/staff-dashboard-session.js"];
    const sourceHashes = Object.fromEntries(files.map((file) => [file,
      crypto.createHash("sha256").update(fs.readFileSync(path.join(ROOT, file))).digest("hex")]));
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify({ passed: true, engine: ENGINE,
      queryMode: QUERY_MODE, count: checks.length, checks, pageCount: pagePaths.length,
      sourceHashes, browserErrors: errors, realProviderTested: false, hostingOperations: 0 }, null, 2));
    console.log(JSON.stringify({ passed: true, engine: ENGINE, queryMode: QUERY_MODE, count: checks.length, pageCount: pagePaths.length }));
  }
  catch (error)
  {
    const active = (await browser?.pages())?.at(-1);
    const state = await active?.evaluate(() => ({
      path: window.location.pathname,
      route: new URL(window.location.href).searchParams.get("route"),
      title: document.title,
      sessionState: document.documentElement.dataset.staffSession,
      message: document.getElementById("staff-session-message")?.textContent,
      errorHeading: document.querySelector("h1")?.textContent
    })).catch(() => ({}));
    fs.writeFileSync(path.join(output, "failure-state.json"), JSON.stringify({ checks, state, error: error.message }, null, 2));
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
