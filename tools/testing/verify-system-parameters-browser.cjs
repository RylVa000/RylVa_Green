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
const php = process.env.RYLVA_PHP_BIN || path.join(root, "storage/cache/php-8.2.36/php.exe");

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logicalPath) => origin + "/index.php?route=" + encodeURIComponent(logicalPath);
  const output = path.join(root, "storage/reports/foundation/system-parameters", engine, "browser");
  fs.mkdirSync(output, { recursive: true });
  for (const file of fs.readdirSync(path.join(root, "public/assets/js"), { recursive: true, withFileTypes: true }))
  {
    if (!file.isFile() || !file.name.endsWith(".js") || file.name === "query-routing.js")
    {
      continue;
    }
    const source = path.join(file.parentPath || file.path, file.name);
    const relative = path.relative(path.join(root, "public"), source);
    const target = path.join(fixture.directory, "query", relative);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptJavaScript(fs.readFileSync(source, "utf8")));
  }
  for (const logicalPath of ["/pages/superadmin/system-parameters.html", "/pages/auth/staff-login.html"])
  {
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(root, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  {
    cwd: root, windowsHide: true, env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" },
    stdio: ["ignore", "ignore", "pipe"]
  });
  server.stderr.on("data", () => {});
  let browser;
  const checks = [];
  const errors = [];
  const responses = [];
  const check = (passed, message) =>
  {
    if (!passed)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        await fetch(origin + "/auth/config");
        break;
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    browser = await runtime.launch({ headless: true, pipe: true });
    const page = await browser.newPage();
    page.setDefaultTimeout(20000);
    await page.setViewport({ width: 1440, height: 1000 });
    let badCsrfOnce = false;
    let writes = 0;
    await page.setRequestInterception(true);
    page.on("request", (request) =>
    {
      const url = new URL(request.url());
      if (url.origin !== origin && url.protocol !== "data:")
      {
        request.respond({ status: 200, contentType: "application/javascript", body: "" });
        return;
      }
      if (request.method() === "PUT")
      {
        writes++;
        if (badCsrfOnce)
        {
          badCsrfOnce = false;
          request.continue({ headers: { ...request.headers(), "x-csrf-token": "invalid-fixture-token" } });
          return;
        }
      }
      request.continue();
    });
    page.on("pageerror", (error) => errors.push(error.message));
    page.on("response", (response) =>
    {
      const url = new URL(response.url());
      const endpoint = url.searchParams.get("route") || url.pathname;
      if (url.origin === origin && !endpoint.startsWith("/assets/"))
      {
        responses.push({ endpoint, method: response.request().method(), status: response.status() });
      }
    });
    page.on("dialog", (dialog) => dialog.accept());
    await page.goto(route("/pages/superadmin/system-parameters.html"));
    await page.waitForFunction(() => new URL(location.href).searchParams.get("route") === "/pages/auth/staff-login.html");
    check(await page.$(".settings-live-table") === null, "Anonymous visitors cannot inspect parameter rows");
    const request = async (endpoint, values = null, method = "POST") => page.evaluate(async (input) =>
    {
      window.parameterTestClient ||= window.RylvaBackend.channel("/staff/auth/config");
      try
      {
        return { status: 200, data: await window.parameterTestClient.request(input.endpoint, input.values,
          input.values === null ? {} : { method: input.method }) };
      }
      catch (error)
      {
        return { status: error.status, code: error.code };
      }
    }, { endpoint, values, method });
    const signIn = async (email) =>
    {
      await page.waitForFunction(() => Boolean(window.RylvaBackend));
      const first = await request("/staff/auth/login", { email, password: fixture.password, captchaToken: "local-fixture-staff-login" });
      check(first.data?.outcome === "mfaRequired", "A password alone does not establish a staff session"
        + (first.status === 200 ? "" : " (" + first.status + ":" + first.code + ")"));
      const code = runPhp("tests/fixtures/auth-control.php", ["totp"], environment);
      const result = await request("/staff/auth/mfa", { code, captchaToken: "local-fixture-staff-mfa" });
      check(result.data?.outcome === "authenticated", "The test uses a real MFA-verified staff session");
    };
    await signIn("superadmin@auth.example.test");
    await page.goto(route("/pages/superadmin/system-parameters.html"));
    await page.waitForSelector(".settings-live-table");
    const initial = await request("/super/parameters");
    check(await page.$$eval('#settings-tabs [aria-current="page"]', (items) => items.length === 1),
      "Only the active parameter view is marked current");
    check(initial.data.parameters.length === 46 && initial.data.parameters.find((item) => item.code === "P-28").readonly,
      "The API supplies all definitions and protects deployed technical policy");
    check(await page.$eval("#settings-view", (element) => !element.textContent.includes("simulasi")),
      "The live settings surface never offers a simulated save");
    check((await request("/super/parameters", { changes: [] })).status === 405,
      "The registered endpoint rejects an unconfigured mutation method");
    const filter = async (code) =>
    {
      await page.$eval('#settings-live-filter [name="search"]', (input, value) => input.value = value, code);
      await page.$eval("#settings-live-filter", (form) => form.requestSubmit());
    };
    const fill = async (selector, value) => page.$eval(selector, (input, text) => input.value = text, value);
    await filter("P-28");
    await page.click('[data-parameter-action="edit"][data-code="P-28"]');
    check(await page.$eval("#settings-live-editor", (form) => [...form.querySelectorAll("input")].every((input) => input.disabled)
      && !form.querySelector('[type="submit"]')), "Technical policy details are read-only in the editor");
    await page.click('[data-parameter-action="close"]');
    await filter("P-01");
    await page.click('[data-parameter-action="edit"][data-code="P-01"]');
    await fill('#settings-live-editor [name="minutes"]', "30");
    await page.$eval("#settings-live-editor", (form) => form.requestSubmit());
    await page.click('#settings-tabs [data-parameter-action="review"]');
    check(Boolean(await page.$('#settings-live-review [name="mfaCode"]'))
      && Boolean(await page.$('#settings-live-review [name="reviewed"]')), "Sensitive changes require explicit impact review and a fresh authenticator code");
    await page.screenshot({ path: path.join(output, "review-sensitive-1440.png"), fullPage: true });
    await page.setViewport({ width: 320, height: 1000 });
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "Sensitive review fits a 320px viewport");
    await page.screenshot({ path: path.join(output, "review-sensitive-320.png"), fullPage: true });
    await page.click('[data-parameter-action="remove"][data-code="P-01"]');
    await page.setViewport({ width: 1440, height: 1000 });
    await page.click('#settings-tabs [data-parameter-action="list"]');
    const stage = async (units) =>
    {
      await filter("P-22");
      await page.click('[data-parameter-action="edit"][data-code="P-22"]');
      await fill('#settings-live-editor [name="units"]', String(units));
      await page.$eval("#settings-live-editor", (form) => form.requestSubmit());
      await page.click('#settings-tabs [data-parameter-action="review"]');
    };
    await stage(6);
    await fill('#settings-live-review [name="reason"]', "Testing audited changes");
    await fill('#settings-live-review [name="reference"]', "TEST-CR-1");
    await fill('#settings-live-review [name="currentPassword"]', "incorrect-proof");
    await page.click('#settings-live-review [type="submit"]');
    await page.waitForFunction(() => document.getElementById("settings-feedback").textContent.includes("Konfirmasi kata sandi"));
    check(await page.$eval('#settings-live-review [name="reason"]', (input) => input.value === "Testing audited changes"),
      "Wrong reauthentication proof preserves the business draft and reason");
    badCsrfOnce = true;
    await fill('#settings-live-review [name="currentPassword"]', fixture.password);
    await page.click('#settings-live-review [type="submit"]');
    await page.waitForFunction(() => document.getElementById("settings-feedback").textContent.includes("Periksa nilai terbaru"));
    check(await page.$eval('#settings-live-review [type="submit"]', (button) => button.disabled),
      "CSRF failure requires a fresh read without silently replaying a mutation");
    const writesBeforeRead = writes;
    await page.click('[data-parameter-action="reload"]');
    await page.waitForFunction(() => !document.querySelector('#settings-live-review [type="submit"]').disabled);
    check(writes === writesBeforeRead && await page.$eval('#settings-live-review [name="reference"]', (input) => input.value === "TEST-CR-1"),
      "Refreshing CSRF preserves review notes and performs no automatic write");
    await fill('#settings-live-review [name="currentPassword"]', fixture.password);
    await page.click('#settings-live-review [type="submit"]');
    await page.waitForFunction(() => document.getElementById("settings-feedback").textContent.includes("Pengaturan tersimpan"));
    await page.reload();
    await page.waitForSelector(".settings-live-table");
    await filter("P-22");
    check(await page.$eval(".settings-live-table", (table) => table.textContent.includes("6 unit") && table.textContent.includes("revisi 1")),
      "A real persisted setting survives document reload");
    await stage(8);
    const active = (await request("/super/parameters")).data.parameters.find((item) => item.code === "P-22");
    await request("/super/parameters", { changes: [{ code: "P-22", values: { units: 7 }, expectedVersion: active.version }],
      reason: "Competing change from another editor", reference: "TEST-CR-2", currentPassword: fixture.password }, "PUT");
    await fill('#settings-live-review [name="reason"]', "Review competing change");
    await fill('#settings-live-review [name="reference"]', "TEST-CR-3");
    await fill('#settings-live-review [name="currentPassword"]', fixture.password);
    await page.click('#settings-live-review [type="submit"]');
    await page.waitForFunction(() => document.getElementById("settings-feedback").textContent.includes("sudah berubah"));
    await page.click('[data-parameter-action="reload"]');
    await page.waitForSelector('[data-parameter-action="rebase"]');
    check(await page.$eval('#settings-live-review [type="submit"]', (button) => button.disabled),
      "A conflicting revision remains blocked until the user explicitly reviews it");
    await page.click('[data-parameter-action="rebase"]');
    await fill('#settings-live-review [name="currentPassword"]', fixture.password);
    await page.click('#settings-live-review [type="submit"]');
    await page.waitForFunction(() => document.getElementById("settings-feedback").textContent.includes("Pengaturan tersimpan"));
    check((await request("/super/parameters")).data.parameters.find((item) => item.code === "P-22").values.units === 8,
      "Explicitly rebasing then saving preserves the intended updated value");
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "No page overflow at " + width + "px");
      if (width < 1024)
      {
        await page.waitForFunction(() =>
        {
          const sidebar = document.getElementById("sidebar");
          return sidebar?.inert && getComputedStyle(sidebar).visibility === "hidden";
        });
        check(true, "The mobile menu starts collapsed at " + width + "px");
      }
      await page.screenshot({ path: path.join(output, "parameters-" + width + ".png"), fullPage: true });
    }
    await page.click("#mobile-open");
    check(await page.$eval("#sidebar", (element) => !element.inert), "The mobile menu opens on request");
    await page.keyboard.press("Escape");
    check(await page.$eval("#mobile-open", (element) => element.getAttribute("aria-expanded") === "false"),
      "Escape closes the mobile menu and returns control to the page");
    await page.click('#settings-tabs [data-parameter-action="history"]');
    await page.waitForSelector("#settings-view details");
    check(await page.$eval("#settings-view", (element) => element.textContent.includes("TEST-CR-3")),
      "History reads real persisted audit reasons and change references");
    await page.screenshot({ path: path.join(output, "history-320.png"), fullPage: true });
    await request("/staff/auth/logout", {});
    await page.goto(route("/pages/auth/staff-login.html"));
    await signIn("admin@auth.example.test");
    check((await request("/super/parameters")).status === 403 && (await request("/super/parameters/history")).status === 403,
      "An MFA-verified Admin cannot read system settings or their history");
    check((await request("/super/parameters", { changes: [] }, "PUT")).status === 403,
      "An Admin cannot mutate settings by calling the endpoint directly");
    check(errors.length === 0, "The settings flow finishes without browser exceptions");
    const files = ["config/system-parameters.json", "src/Domain/Settings/SystemParameterCatalog.php",
      "src/Domain/Settings/SystemParameterStore.php", "src/Domain/Settings/SystemParameterService.php",
      "src/Http/Controllers/SuperAdmin/SystemParameterController.php", "public/assets/js/staff/superadmin/system-parameters.js",
      "public/assets/js/shared/backend-client.js",
      "public/assets/js/staff/superadmin/system-parameters-backend.js", "public/assets/css/staff/superadmin/system-parameters.css"];
    const sourceHashes = Object.fromEntries(files.map((file) => [file,
      crypto.createHash("sha256").update(fs.readFileSync(path.join(root, file))).digest("hex")]));
    fs.rmSync(path.join(output, "failure.json"), { force: true });
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify({ passed: true, engine, queryMode: true,
      count: checks.length, checks, sourceHashes, browserErrors: errors, hostingOperations: 0 }, null, 2));
    console.log(JSON.stringify({ passed: true, engine, count: checks.length }));
  }
  catch (error)
  {
    const current = (await browser?.pages())?.at(-1);
    const state = await current?.evaluate(() => ({ path: location.pathname,
      route: new URL(location.href).searchParams.get("route"), title: document.title,
      session: document.documentElement.dataset.staffSession,
      sessionMessage: document.getElementById("staff-session-message")?.textContent,
      feedback: document.getElementById("settings-feedback")?.textContent })).catch(() => ({}));
    fs.writeFileSync(path.join(output, "failure.json"), JSON.stringify({ error: error.message, checks, errors, state, responses }, null, 2));
    throw error;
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
