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
const php = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(root, "storage/cache/php-8.2.36/php.exe") : "php");

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const origin = "http://127.0.0.1:" + await freePort();
  const route = (logicalPath) =>
  {
    const logical = new URL(logicalPath, origin);
    const url = new URL("/index.php", origin);
    url.searchParams.set("route", logical.pathname);
    logical.searchParams.forEach((value, key) => url.searchParams.append(key, value));
    return url.href;
  };
  const output = path.join(root, "storage/reports/foundation/staff-profile", engine, "browser");
  fs.mkdirSync(output, { recursive: true });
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
  for (const logicalPath of ["/pages/staff/staff-profile.html", "/pages/auth/staff-login.html"])
  {
    const target = path.join(fixture.directory, "query", logicalPath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, adaptHtml(fs.readFileSync(path.join(root, "public", logicalPath), "utf8"), logicalPath, origin));
  }
  const server = spawn(php, ["-d", "display_errors=0", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  {
    cwd: root, windowsHide: true, env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: origin, RYLVA_AUTH_QUERY_MODE: "true" },
    stdio: "ignore"
  });
  let browser;
  let page;
  const checks = [];
  const errors = [];
  const check = (passed, message) =>
  {
    if (!passed)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const request = (target, endpoint, values = null, method = "POST") => target.evaluate(async (input) =>
  {
    window.staffProfileTestClient ||= window.RylvaBackend.channel("/staff/auth/config");
    try
    {
      return { status: 200, data: await window.staffProfileTestClient.request(input.endpoint, input.values,
        input.values === null ? {} : { method: input.method }) };
    }
    catch (error)
    {
      return { status: error.status, code: error.code };
    }
  }, { endpoint, values, method });
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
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
    browser = await runtime.launch({ headless: true, pipe: true });
    let badCsrfOnce = false;
    let writes = 0;
    let profileReads = 0;
    const prepare = async (target) =>
    {
      target.setDefaultTimeout(20000);
      target.on("pageerror", (error) => errors.push(error.message));
      target.on("dialog", (dialog) => dialog.accept());
      await target.setViewport({ width: 1440, height: 1000 });
      await target.evaluateOnNewDocument(() =>
      {
        const nativeInterval = window.setInterval;
        window.setInterval = (callback, delay, ...args) =>
        {
          if (delay === 60000)
          {
            window.staffProfileRefreshTick = callback;
          }
          return nativeInterval(callback, delay, ...args);
        };
      });
      await target.setRequestInterception(true);
      target.on("request", (incoming) =>
      {
        const url = new URL(incoming.url());
        if ((url.searchParams.get("route") || url.pathname) === "/staff/me" && incoming.method() === "GET")
        {
          profileReads++;
        }
        if (url.origin !== origin && url.protocol !== "data:")
        {
          incoming.respond({ status: 200, contentType: "application/javascript", body: "" });
          return;
        }
        if ((url.searchParams.get("route") || url.pathname).startsWith("/staff/me") && incoming.method() !== "GET")
        {
          writes++;
          if (badCsrfOnce)
          {
            badCsrfOnce = false;
            incoming.continue({ headers: { ...incoming.headers(), "x-csrf-token": "invalid-fixture-token" } });
            return;
          }
        }
        incoming.continue();
      });
    };
    const newDevice = async () =>
    {
      const context = await browser.createBrowserContext();
      const target = await context.newPage();
      await prepare(target);
      await target.goto(route("/pages/auth/staff-login.html"));
      await target.waitForFunction(() => Boolean(window.RylvaBackend));
      return target;
    };
    const signIn = async (target, email, password, backup = false) =>
    {
      const pending = await request(target, "/staff/auth/login", { email, password, captchaToken: "local-fixture-staff-login" });
      check(pending.data?.outcome === "mfaRequired", "Staff passwords alone do not establish an authenticated profile session");
      const code = backup ? JSON.parse(control("staff-backup-fixture")).code : control("totp");
      const authenticated = await request(target, "/staff/auth/mfa", { code,
        method: backup ? "backup" : "totp", captchaToken: "local-fixture-staff-mfa" });
      check(authenticated.data?.outcome === "authenticated", "The browser uses a real MFA-verified staff session");
    };
    page = await newDevice();
    check((await request(page, "/staff/me")).status === 401, "Anonymous API requests cannot inspect staff profiles");
    await signIn(page, "superadmin@auth.example.test", fixture.password);
    await page.goto(route("/pages/staff/staff-profile.html"));
    await page.waitForSelector('[data-profile-action="edit-profile"]');
    check(await page.$eval("#support-root", (element) => element.textContent.includes("superadmin@auth.example.test")
      && !element.textContent.includes("superadmin@rylva.green") && !element.textContent.includes("contoh")),
      "The profile surface uses the authenticated identity without prototype data");
    const readsBeforeIdleTick = profileReads;
    await page.evaluate(async () =>
    {
      const now = Date.now;
      try
      {
        Date.now = () => now() + 16 * 60 * 1000;
        window.staffProfileRefreshTick();
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
      finally
      {
        Date.now = now;
      }
    });
    check(profileReads === readsBeforeIdleTick, "An idle auto-refresh tick performs no request that could extend the staff session");
    const tab = (name) => page.click('[data-profile-action="tab"][data-id="' + name + '"]');
    const fill = (name, value) => page.$eval('#staff-profile-form [name="' + name + '"]', (input, text) => input.value = text, value);
    const submit = () => page.click('#staff-profile-form [type="submit"]');
    const success = (text) => page.waitForFunction((message) => document.getElementById("staff-profile-feedback").textContent.includes(message), {}, text);
    await page.click('[data-profile-action="edit-profile"]');
    await page.click('[data-profile-action="cancel"]');
    check(await page.$('[data-profile-action="edit-profile"]') !== null && await page.$("#staff-profile-discard") === null,
      "An unchanged form cancels immediately without an unnecessary discard confirmation");
    await page.click('[data-profile-action="edit-profile"]');
    await fill("name", "Edited Staff Owner");
    await page.click('[data-profile-action="cancel"]');
    await page.waitForSelector("#staff-profile-discard");
    await page.click('[data-profile-action="keep"]');
    check(await page.$eval('#staff-profile-form [name="name"]', (input) => input.value === "Edited Staff Owner"),
      "Discard protection preserves a dirty draft when the user continues editing");
    const version = (await request(page, "/staff/me")).data.account.version;
    check((await request(page, "/staff/me", { name: "Competing Staff Name", phone: "+628123456789", expectedVersion: version }, "PATCH")).status === 200,
      "A competing editor can save a valid own profile revision");
    await submit();
    await success("sudah berubah");
    check(await page.$eval('#staff-profile-form [name="name"]', (input) => input.value === "Edited Staff Owner"),
      "A revision conflict preserves the unsaved profile draft");
    const beforeRead = writes;
    await page.click('[data-profile-action="reload"]');
    await page.waitForSelector('[data-profile-action="rebase"]');
    check(writes === beforeRead && await page.$eval('#staff-profile-form [type="submit"]', (button) => button.disabled),
      "Reading a fresh profile does not replay a mutation or silently rebase a draft");
    await page.click('[data-profile-action="rebase"]');
    await submit();
    await success("Profil tersimpan");
    await page.waitForFunction(() => document.getElementById("profile-name").textContent === "Edited Staff Owner");
    check((await request(page, "/staff/me")).data.account.name === "Edited Staff Owner", "Saving an explicitly reviewed revision updates both profile and shell identity");
    await page.reload();
    await page.waitForSelector('[data-profile-action="edit-profile"]');
    check(await page.$eval("#support-root", (element) => element.textContent.includes("Edited Staff Owner")), "Profile edits survive a full page reload");
    await page.click('[data-profile-action="edit-profile"]');
    await fill("name", "CSRF Checked Owner");
    badCsrfOnce = true;
    await submit();
    await success("Periksa data terbaru");
    const csrfRead = writes;
    await page.click('[data-profile-action="reload"]');
    await page.waitForSelector('[data-profile-action="rebase"]');
    check(writes === csrfRead, "Expired CSRF requires an explicit fresh read and never retries the write automatically");
    await page.click('[data-profile-action="rebase"]');
    await submit();
    await success("Profil tersimpan");
    const active = (await request(page, "/staff/me")).data.account;
    check((await request(page, "/staff/me", { name: "Forged", phone: "", expectedVersion: active.version, role: "SUPERADMIN" }, "PATCH")).code === "VALIDATION_FAILED",
      "Role and identity fields cannot be smuggled into the own-profile endpoint");
    const second = await newDevice();
    await signIn(second, "superadmin@auth.example.test", fixture.password, true);
    await page.reload();
    await page.waitForSelector('[data-profile-action="edit-profile"]');
    await tab("sessions");
    await page.waitForSelector('[data-profile-action="revoke-session"]');
    check(await page.$eval(".staff-profile-live-body", (element) => !element.textContent.includes("Mozilla/")),
      "Device labels are readable browser/platform names");
    await page.click('[data-profile-action="revoke-session"]');
    await fill("currentPassword", "incorrect-proof");
    await submit();
    await success("tidak cocok");
    check(await page.$eval('#staff-profile-form [name="currentPassword"]', (input) => input.value === ""),
      "Wrong session-revocation proof keeps the editor open and clears the password");
    await fill("currentPassword", fixture.password);
    await submit();
    await success("telah diakhiri");
    check((await request(second, "/staff/me")).status === 401 && (await request(page, "/staff/me")).status === 200,
      "Revoking the selected real browser session blocks that device and preserves this one");
    await second.close();
    const other = await newDevice();
    await signIn(other, "superadmin@auth.example.test", fixture.password, true);
    const pending = await newDevice();
    check((await request(pending, "/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password })).data?.outcome === "mfaRequired",
      "A separate device can hold a pending password challenge before the password change");
    await tab("security");
    await page.click('[data-profile-action="change-password"]');
    for (const width of [1440, 390, 320])
    {
      await page.setViewport({ width, height: 1000 });
      check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), "The password form fits at " + width + "px");
      await page.screenshot({ path: path.join(output, "password-" + width + ".png"), fullPage: true });
    }
    await page.setViewport({ width: 1440, height: 1000 });
    const newPassword = "Staff-browser-" + crypto.randomBytes(14).toString("hex");
    await fill("currentPassword", fixture.password);
    await fill("newPassword", newPassword);
    await fill("confirmPassword", newPassword);
    await submit();
    await success("Kata sandi diubah");
    check((await request(other, "/staff/me")).status === 401 && (await request(page, "/staff/me")).status === 200,
      "A real password change revokes other devices without ending the current verified session");
    const staleMfa = await request(pending, "/staff/auth/mfa", { code: control("totp"), captchaToken: "local-fixture-staff-mfa" });
    check(staleMfa.code === "AUTHENTICATION_REQUIRED", "A password challenge issued before the change cannot finish MFA afterward");
    await other.close();
    await pending.close();
    const loginAgain = await newDevice();
    check((await request(loginAgain, "/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password,
      captchaToken: "local-fixture-staff-login" })).code === "INVALID_CREDENTIALS", "The old password is rejected by the real staff login endpoint");
    control("reset-rate-fixture");
    await signIn(loginAgain, "superadmin@auth.example.test", newPassword, true);
    check((await request(loginAgain, "/staff/me")).status === 200, "The new password and valid MFA can establish a new staff session");
    await loginAgain.close();
    check(JSON.parse(control("deliver")).processed === 1, "The real outbox worker delivers exactly one queued security message through the fixture transport");
    const messages = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    check(messages.length === 1 && messages[0].body.includes("staff-login") && !messages[0].body.includes("forgot-password")
      && !JSON.stringify(messages).includes(newPassword), "The staff notification points to staff help and contains no password");
    for (const view of ["profile", "security", "sessions", "activity"])
    {
      await tab(view);
      for (const width of [1440, 320])
      {
        await page.setViewport({ width, height: 1000 });
        check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), view + " fits at " + width + "px");
        await page.screenshot({ path: path.join(output, view + "-" + width + ".png"), fullPage: true });
      }
    }
    const admin = await newDevice();
    await signIn(admin, "admin@auth.example.test", fixture.password);
    await admin.goto(route("/pages/staff/staff-profile.html?role=superadmin&actor=sa-02"));
    await admin.waitForSelector('[data-profile-action="edit-profile"]');
    check((await request(admin, "/staff/me")).data.account.role === "ADMIN", "Forged preview parameters cannot change the authenticated Admin role");
    const adminSnapshot = (await request(admin, "/staff/me")).data.account;
    const ownOwnerSession = (await request(page, "/staff/me")).data.account.sessions.find((item) => item.current);
    check((await request(admin, "/staff/me/sessions/revoke", { id: ownOwnerSession.id, currentPassword: fixture.password,
      expectedVersion: adminSnapshot.version })).code === "SESSION_NOT_FOUND", "An Admin cannot revoke a SuperAdmin session by guessing its ID");
    for (let attempt = 0; attempt < 5; attempt++)
    {
      await request(admin, "/staff/me/sessions/revoke", { id: ownOwnerSession.id, currentPassword: "incorrect-proof", expectedVersion: adminSnapshot.version });
    }
    check((await request(admin, "/staff/me/sessions/revoke", { id: ownOwnerSession.id, currentPassword: fixture.password,
      expectedVersion: adminSnapshot.version })).status === 429, "Five failed security confirmations activate the server-side reauthentication limit");
    check(errors.length === 0, "The complete staff profile flow has no browser exceptions");
    const files = ["src/Domain/Accounts/Services/StaffProfileService.php", "src/Domain/Accounts/Services/StaffMfaService.php",
      "src/Http/Controllers/Auth/StaffProfileController.php", "src/Http/Controllers/Auth/AuthController.php",
      "src/Infrastructure/Security/MySqlSessionHandler.php", "src/Infrastructure/Security/SessionService.php",
      "src/Infrastructure/Mail/PasswordEmailTemplate.php",
      "public/assets/js/staff/support/staff-profile-backend.js", "public/assets/js/staff/support/staff-support.js",
      "public/assets/css/staff/support/staff-support.css", "config/routes.php"];
    const sourceHashes = Object.fromEntries(files.map((file) => [file,
      crypto.createHash("sha256").update(fs.readFileSync(path.join(root, file))).digest("hex")]));
    fs.rmSync(path.join(output, "failure.json"), { force: true });
    fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify({ passed: true, engine, queryMode: true,
      count: checks.length, checks, browserErrors: errors, sourceHashes, hostingOperations: 0, realProvidersUsed: false }, null, 2));
    console.log(JSON.stringify({ passed: true, engine, count: checks.length }));
  }
  catch (error)
  {
    const state = await page?.evaluate(() => ({ path: location.pathname,
      route: new URL(location.href).searchParams.get("route"), title: document.title,
      feedback: document.getElementById("staff-profile-feedback")?.textContent,
      session: document.documentElement.dataset.staffSession })).catch(() => ({}));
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
