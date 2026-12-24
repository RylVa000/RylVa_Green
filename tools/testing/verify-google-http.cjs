"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn } = require("node:child_process");
const { runPhp, freePort } = require("./verify-auth-http.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv[2] || "mysql";

function prepareFixture(engine = ENGINE)
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const pair = crypto.generateKeyPairSync("rsa", { modulusLength: 2048 });
  const material = { privateKey: pair.privateKey.export({ type: "pkcs8", format: "pem" }),
    publicJwk: { ...pair.publicKey.export({ format: "jwk" }), kid: "fixture-google", use: "sig", alg: "RS256" } };
  fs.writeFileSync(path.join(fixture.directory, "google-key.json"), JSON.stringify(material), { mode: 0o600 });
  const env = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile, RYLVA_GOOGLE_FIXTURE: "1" };
  runPhp("tools/testing/prepare-google-fixture.php", [], env);
  return { fixture, fixtureFile, env };
}

async function verify()
{
  const { fixture, fixtureFile, env } = prepareFixture();
  const origin = "http://127.0.0.1:" + await freePort();
  const server = spawn(PHP, ["-d", "display_errors=0", "-d", "log_errors=1", "-S", new URL(origin).host, "tests/fixtures/auth-router.php"],
  { cwd: ROOT, env: { ...process.env, ...env, RYLVA_AUTH_FIXTURE_ORIGIN: origin }, windowsHide: true,
    stdio: ["ignore", "ignore", "pipe"] });
  let log = "";
  server.stderr.on("data", (data) => log = (log + data.toString()).slice(-40000));
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  function client()
  {
    const jar = new Map();
    let csrf = "";
    return {
      jar,
      async request(route, values = null, options = {})
      {
        const response = await fetch(origin + route,
        {
          method: values === null ? "GET" : "POST", redirect: "manual",
          headers: { Accept: "application/json", Cookie: [...jar].map(([key, value]) => key + "=" + value).join("; "),
            ...(values === null ? {} : { Origin: origin, "Content-Type": "application/json", "X-CSRF-Token": options.noCsrf ? "" : csrf }) },
          body: values === null ? undefined : JSON.stringify(values), signal: AbortSignal.timeout(15000)
        });
        for (const cookie of response.headers.getSetCookie())
        {
          const pair = cookie.split(";")[0];
          jar.set(pair.slice(0, pair.indexOf("=")), pair.slice(pair.indexOf("=") + 1));
        }
        const data = response.headers.get("content-type")?.includes("application/json") ? await response.json() : null;
        csrf = data?.csrfToken || csrf;
        return { status: response.status, data, location: response.headers.get("location") };
      }
    };
  }
  const authorize = async (browser, code, returnTo = "/pages/customer/account.html", remember = false) =>
  {
    await browser.request("/auth/config");
    const start = await browser.request("/auth/google/start", { returnTo, remember });
    check(start.status === 200 && start.data.authorizationUrl.startsWith("https://accounts.google.com/"),
      "Google start returns only the fixed authorization destination: " + code);
    const state = new URL(start.data.authorizationUrl).searchParams.get("state");
    const callback = "/auth/google/callback?state=" + state + "&code=" + code;
    return { response: await browser.request(callback), callback };
  };
  try
  {
    for (let attempt = 0; attempt < 60; attempt++)
    {
      try
      {
        if ((await fetch(origin + "/auth/config")).status === 200)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    const browser = client();
    check((await browser.request("/auth/config")).data.googleAvailable, "The fixture exposes Google only when explicitly enabled");
    check(!(await browser.request("/staff/auth/config")).data.googleAvailable, "Staff authentication never advertises Google sign-in");
    check((await browser.request("/auth/google/context")).status === 422, "A browser without verified provider context cannot provision an account");
    check((await browser.request("/auth/google/start", {}, { noCsrf: true })).status === 403, "Starting OAuth requires the customer's CSRF proof");
    let flow = await authorize(browser, "new", "/pages/customer/checkout.html?cart=retained", true);
    check(flow.response.status === 302 && flow.response.location === "/pages/auth/customer-login.html?google=continue",
      "A new provider identity reaches consent without an automatic account or session");
    check((await browser.request("/auth/session")).status === 401, "A successful Google callback alone is not a newly registered account");
    let response = await browser.request("/auth/google/context");
    check(response.data.state === "new" && !JSON.stringify(response.data).includes("subject")
      && !JSON.stringify(response.data).includes("nonce"), "The consent context omits tokens, subject and nonce");
    response = await browser.request("/auth/google/create", { name: "Local New Google", consent: false,
      policyVersion: "TEST-v1", captchaToken: "local-fixture-register" });
    check(response.status === 422 && response.data.error.code === "POLICY_CONSENT_REQUIRED", "New Google accounts require explicit current policy consent");
    response = await browser.request("/auth/google/create", { name: "Local New Google", consent: true,
      policyVersion: "TEST-v1" });
    check(response.status === 422 && response.data.error.code === "CAPTCHA_REQUIRED", "Google registration preserves the server anti-bot requirement");
    response = await browser.request("/auth/google/create", { name: "Local New Google", consent: true,
      policyVersion: "TEST-v1", captchaToken: "local-fixture-register", email: "admin@auth.example.test", role: "SUPERADMIN" });
    check(response.status === 200 && response.data.returnTo === "/pages/customer/checkout.html?cart=retained", "Registration restores the original checkout context");
    response = await browser.request("/auth/session");
    check(response.data.account.role === "CUSTOMER" && response.data.account.email === "google-new@auth.example.test",
      "Client-supplied email or role cannot replace the server-verified Google identity");
    check((await browser.request(flow.callback)).location.includes("googleResult=expired"), "A completed callback cannot be replayed to create another account");
    browser.jar.delete("__Host-rg_sid");
    check(browser.jar.has("__Host-rg_remember") && (await browser.request("/auth/session")).status === 200,
      "Remember preference survives new Google registration and browser restart");
    const linked = client();
    flow = await authorize(linked, "new", "/pages/customer/wishlist.html", true);
    check(flow.response.location === "/pages/customer/wishlist.html" && (await linked.request("/auth/session")).status === 200,
      "A previously linked Google subject authenticates its active customer directly");
    linked.jar.delete("__Host-rg_sid");
    check(linked.jar.has("__Host-rg_remember") && (await linked.request("/auth/session")).status === 200,
      "An existing Google customer can restore a remembered browser");
    const renamed = client();
    await authorize(renamed, "new-email");
    check((await renamed.request("/auth/session")).data.account.email === "google-new@auth.example.test",
      "A changed provider email does not replace the local account email or the stable linked subject");
    for (const [code, result] of [["unverified", "unverified"], ["staff", "failed"], ["suspended", "blocked"]])
    {
      const denied = client();
      flow = await authorize(denied, code);
      check(flow.response.location.includes("googleResult=" + result) && (await denied.request("/auth/session")).status === 401,
        "Google refuses an unverified, staff or suspended identity: " + code);
    }
    const pending = client();
    await authorize(pending, "pending");
    check((await pending.request("/auth/google/context")).data.state === "pending", "A locally unverified account retains its verification requirement");
    const local = client();
    await authorize(local, "customer");
    check((await local.request("/auth/google/context")).data.state === "link" && (await local.request("/auth/session")).status === 401,
      "An email matching a local account is never linked or signed in automatically");
    response = await local.request("/auth/google/link", { method: "password", password: "incorrect-proof" });
    check(response.status === 422 && response.data.error.code === "INVALID_CREDENTIALS", "Incorrect local password leaves Google unlinked");
    response = await local.request("/auth/google/link", { method: "password", password: fixture.password });
    check(response.status === 422 && response.data.error.code === "CAPTCHA_REQUIRED", "A repeated password proof requires fresh anti-bot verification");
    response = await local.request("/auth/google/link", { method: "password", password: fixture.password, captchaToken: "local-fixture-google-link" });
    check(response.status === 200 && (await local.request("/auth/session")).data.account.email === "customer@auth.example.test",
      "Correct local password and anti-bot proof link the existing customer without a duplicate account");
    const conflict = client();
    await authorize(conflict, "conflict-customer");
    check((await conflict.request("/auth/google/context")).data.state === "conflict"
      && (await conflict.request("/auth/google/link", { password: fixture.password, captchaToken: "local-fixture-google-link" })).status === 409,
      "A different Google subject cannot overwrite an existing customer identity even with a matching email");
    const proof = client();
    await authorize(proof, "proof");
    response = await proof.request("/auth/google/request-code", {});
    check(response.status === 200 && response.data.challenge.expiresAt > Date.now(), "Email ownership proof queues a bounded single-use challenge");
    check((await proof.request("/auth/google/request-code", {})).status === 429, "Link-code resend has a real server cooldown");
    const messages = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    const message = messages.findLast((entry) => entry.recipient === "google-proof@auth.example.test");
    const code = message.body.match(/\b([0-9]{6})\b/)[1];
    const wrong = (code[0] === "0" ? "1" : "0") + code.slice(1);
    response = await proof.request("/auth/google/link", { method: "code", code: wrong });
    check(response.status === 422 && response.data.error.code === "INVALID_CODE", "An incorrect linking OTP is rejected without authenticating");
    response = await proof.request("/auth/google/link", { method: "code", code });
    check(response.status === 200 && (await proof.request("/auth/session")).data.account.email === "google-proof@auth.example.test",
      "A correct linking OTP authenticates only its bound local account");
    check((await proof.request("/auth/google/link", { method: "code", code })).status === 422,
      "Linking success consumes both the pending context and the email proof");
    const locked = client();
    await authorize(locked, "locked");
    await locked.request("/auth/google/request-code", {});
    let lockedMail = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse)
      .findLast((entry) => entry.recipient === "google-locked@auth.example.test");
    const lockedCode = lockedMail.body.match(/\b([0-9]{6})\b/)[1];
    const wrongLocked = (lockedCode[0] === "0" ? "1" : "0") + lockedCode.slice(1);
    for (let attempt = 0; attempt < 5; attempt++)
    {
      response = await locked.request("/auth/google/link", { method: "code", code: wrongLocked });
    }
    check(response.status === 422 && response.data.error.code === "CODE_LOCKED", "Five incorrect linking codes cancel the proof durably");
    check((await locked.request("/auth/google/context")).data.challenge.expiresAt === 0,
      "Reloading the Google context retains the cancelled-code state");
    runPhp("tests/fixtures/auth-control.php", ["google-expire-cooldown"], env);
    response = await locked.request("/auth/google/request-code", {});
    check(response.status === 200 && response.data.challenge.expiresAt > Date.now(), "Resend restores a new linking proof after the real cooldown");
    lockedMail = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse)
      .findLast((entry) => entry.recipient === "google-locked@auth.example.test");
    response = await locked.request("/auth/google/link", { method: "code", code: lockedMail.body.match(/\b([0-9]{6})\b/)[1] });
    check(response.status === 200, "A newly issued linking code can recover after a locked proof");
    const cancelled = client();
    await authorize(cancelled, "browser-password");
    check((await cancelled.request("/auth/google/cancel", {})).status === 200
      && (await cancelled.request("/auth/google/context")).status === 422, "Cancellation removes pending provider identity from the server session");
    const notifications = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n").map(JSON.parse);
    check(notifications.filter((entry) => entry.subject === "Google ditautkan ke akun RylVa Green").length === 3,
      "Each successful local linking queues one separate N-17 security notice");
    const inspect = JSON.parse(runPhp("tests/fixtures/auth-control.php", ["google-inspect"], env));
    check(inspect.newGoogleAccountHasNoPassword && inspect.consentRecorded && inspect.activeCustomer && inspect.linkedIdentities === 4,
      "The database retains one password-free new account, consent evidence and one identity per linked customer");
    check(!log.includes("PHP Warning") && !log.includes("PHP Fatal"), "Google HTTP flows finish without PHP warnings or fatal errors");
    const report = { passed: true, count: checks.length, engine: ENGINE, checks,
      realGoogleAccountsUsed: false, realEmailsSent: 0, productionDatabaseTouched: false };
    fs.writeFileSync(path.join(ROOT, "storage/reports/foundation/google-http-" + ENGINE + ".json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, engine: ENGINE }));
    return { fixture, fixtureFile, env };
  }
  catch (error)
  {
    fs.writeFileSync(path.join(fixture.directory, "google-server.log"), log);
    throw error;
  }
  finally
  {
    server.kill();
  }
}

module.exports = { verify, prepareFixture };
if (require.main === module)
{
  verify().catch((error) =>
  {
    console.error(error.message);
    process.exitCode = 1;
  });
}
