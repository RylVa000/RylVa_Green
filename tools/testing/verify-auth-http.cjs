"use strict";

const fs = require("node:fs");
const path = require("node:path");
const net = require("node:net");
const crypto = require("node:crypto");
const { spawn, spawnSync } = require("node:child_process");

const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv[2] || "mysql";

function currentTotp(secret)
{
  const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  const bits = [...secret].map((letter) => alphabet.indexOf(letter).toString(2).padStart(5, "0")).join("");
  const key = Buffer.from(bits.match(/.{8}/g).map((byte) => Number.parseInt(byte, 2)));
  const time = Buffer.alloc(8);
  time.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = crypto.createHmac("sha1", key).update(time).digest();
  return String((digest.readUInt32BE(digest[19] & 15) & 0x7fffffff) % 1000000).padStart(6, "0");
}

function runPhp(file, args = [], env = {})
{
  const result = spawnSync(PHP, [file, ...args],
  {
    cwd: ROOT,
    env: { ...process.env, ...env },
    encoding: "utf8",
    windowsHide: true,
    timeout: 120000
  });
  if (result.status !== 0)
  {
    // Expose only the stage, source location and SQLSTATE; never print raw fixture logs.
    const location = result.stderr?.match(/(?:in |at )([^\r\n]*?\.php)(?::| on line )(\d+)/);
    const sqlState = result.stderr?.match(/SQLSTATE\[([A-Z0-9]{5})\]/);
    const details = location ? " at " + path.basename(location[1]) + ":" + location[2] : "";
    throw new Error("PHP test stage failed: " + path.basename(file) + details
      + (sqlState ? " (SQLSTATE " + sqlState[1] + ")" : ""));
  }
  return result.stdout.trim();
}

async function freePort()
{
  const listener = net.createServer();
  await new Promise((resolve, reject) =>
  {
    listener.once("error", reject);
    listener.listen(0, "127.0.0.1", resolve);
  });
  const port = listener.address().port;
  await new Promise((resolve) => listener.close(resolve));
  return port;
}

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [ENGINE]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [ENGINE]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const control = (command) => runPhp("tests/fixtures/auth-control.php", [command], environment);
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const server = spawn(PHP, ["-d", "display_errors=0", "-d", "log_errors=1", "-S",
    new URL(baseUrl).host, "tests/fixtures/auth-router.php"],
  {
    cwd: ROOT,
    env: { ...process.env, ...environment, RYLVA_AUTH_FIXTURE_ORIGIN: baseUrl },
    windowsHide: true,
    stdio: ["ignore", "ignore", "pipe"]
  });
  let serverLog = "";
  server.stderr.on("data", (data) =>
  {
    serverLog = (serverLog + data.toString()).slice(-40000);
  });
  server.on("error", () =>
  {
  });
  function client(channel = "customer", copy = null)
  {
    const jar = new Map(copy?.jar || []);
    const state = { jar, csrf: copy?.csrf || "" };
    const prefix = channel === "staff" ? "/staff/auth/" : "/auth/";
    state.request = async (name, values = null, options = {}) =>
    {
      const headers = { Accept: "application/json", "User-Agent": "Rylva local auth regression", ...options.headers };
      if (jar.size)
      {
        headers.Cookie = [...jar].map(([key, value]) => key + "=" + value).join("; ");
      }
      if (values !== null)
      {
        headers["Content-Type"] = options.contentType || "application/json";
        headers.Origin = options.origin || baseUrl;
        if (options.csrf !== false)
        {
          headers["X-CSRF-Token"] = state.csrf;
        }
      }
      const response = await fetch(baseUrl + (name.startsWith("/") ? name : prefix + name),
      {
        method: options.method || (values === null ? "GET" : "POST"),
        headers,
        body: values === null ? undefined : (options.rawBody ?? JSON.stringify(values)),
        signal: AbortSignal.timeout(15000)
      });
      const cookies = response.headers.getSetCookie();
      for (const cookie of cookies)
      {
        const [pair] = cookie.split(";");
        const separator = pair.indexOf("=");
        jar.set(pair.slice(0, separator), pair.slice(separator + 1));
      }
      const data = await response.json();
      if (data.csrfToken)
      {
        state.csrf = data.csrfToken;
      }
      return { status: response.status, headers: response.headers, cookies, data };
    };
    return state;
  }
  const capturedMail = () =>
  {
    const file = path.join(fixture.directory, "mail.jsonl");
    return fs.existsSync(file) ? fs.readFileSync(file, "utf8").trim().split("\n").filter(Boolean).map(JSON.parse) : [];
  };
  const mail = () =>
  {
    control("deliver");
    return capturedMail();
  };
  try
  {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++)
    {
      try
      {
        const response = await fetch(baseUrl + "/auth/config", { signal: AbortSignal.timeout(1000) });
        ready = response.status === 200;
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
    check(ready, "The real PHP authentication HTTP fixture starts successfully");
    const customer = client();
    let response = await customer.request("config");
    check(response.status === 200 && /^[a-f0-9]{64}$/.test(customer.csrf), "Anonymous sessions receive a cryptographic CSRF token");
    check(response.cookies.some((cookie) => cookie.startsWith("__Host-rg_sid=")
      && /secure/i.test(cookie) && /httponly/i.test(cookie) && /samesite=lax/i.test(cookie)), "Customer cookies enforce Secure, HttpOnly, host scope and SameSite Lax");
    check(response.headers.get("cache-control") === "no-store", "Authentication responses cannot be cached");
    response = await customer.request("config", null, { headers: { "X-Request-Id": "untrusted-client-request-id" } });
    check(response.headers.get("x-request-id") !== "untrusted-client-request-id", "Request IDs are generated by the server rather than accepted from the client");
    const fixedSession = client();
    fixedSession.jar.set("__Host-rg_sid", "a".repeat(32));
    await fixedSession.request("config");
    check(fixedSession.jar.get("__Host-rg_sid") !== "a".repeat(32), "Strict session mode replaces an unissued attacker-supplied session ID");
    check((await customer.request("login")).status === 405, "Login accepts POST and rejects GET");
    check((await customer.request("login", {}, { rawBody: "{" })).status === 400, "Malformed authentication JSON is rejected before processing");
    check((await customer.request("login", {}, { contentType: "text/plain" })).status === 415, "Authentication inputs require the declared JSON media type");
    check((await customer.request("login", { extra: "x".repeat(8192) })).status === 413, "Oversized authentication input is rejected before JSON processing");
    check((await customer.request("session")).status === 401, "Anonymous sessions cannot read an account");
    check((await customer.request("logout", {}, { csrf: false })).status === 403, "POST without a CSRF token is rejected");
    check((await customer.request("logout", {}, { origin: "https://foreign.example.test" })).status === 403,
      "A valid token does not authorize a request from another origin");
    const password = "Local-Plant-" + crypto.randomBytes(12).toString("hex");
    const registration = { name: "Local Registration", email: "registered@auth.example.test", phone: "08123456789",
      password, confirmPassword: password, consent: true, captchaToken: "local-fixture-register", policyVersion: fixture.settings.policyVersion };
    response = await customer.request("register", { ...registration, captchaToken: "" });
    check(response.status === 422 && response.data.error?.code === "CAPTCHA_REQUIRED", "Registration requires server-validated CAPTCHA");
    control("reset-rate-fixture");
    response = await customer.request("register", { ...registration, consent: false });
    check(response.status === 422 && response.data.error?.field === "consent", "Registration requires explicit policy consent");
    response = await customer.request("register", { ...registration, policyVersion: "outdated-local-fixture" });
    check(response.status === 409 && response.data.error?.code === "POLICY_CHANGED", "Registration rejects consent for an outdated policy version");
    response = await customer.request("register", { ...registration, confirmPassword: "different" });
    check(response.status === 422 && response.data.error?.field === "confirmPassword", "Password confirmation is validated by the server");
    response = await customer.request("register", registration);
    check(response.status === 202 && response.data.outcome === "verificationPending" && response.data.isPreview === false,
      "Registration commits an unverified account and queues verification");
    check(capturedMail().filter((message) => message.recipient === registration.email).length === 1,
      "The first verification email is dispatched after commit without a cron invocation");
    check(!response.data.challenge.email.includes("registered"), "Verification responses mask the email address");
    response = await customer.request("register", registration);
    check(response.status === 202 && response.data.outcome === "verificationPending", "Duplicate registration returns the same generic outcome");
    response = await customer.request("login", { email: registration.email, password });
    check(response.status === 401, "An unverified customer cannot log in");
    response = await customer.request("resend-code", {});
    check(response.status === 202, "Resend during cooldown returns a non-enumerating response");
    const verificationMail = mail().filter((message) => message.recipient === registration.email);
    check(verificationMail.length === 1, "Registration duplicates and resend cooldown do not queue duplicate codes");
    control("expire-registration-cooldown");
    const simulatedMailDelayMs = 1800;
    const delayFile = path.join(fixture.directory, "mail-delay-ms");
    fs.writeFileSync(delayFile, String(simulatedMailDelayMs));
    const resendStarted = performance.now();
    response = await customer.request("resend-code", {});
    const registrationResendMs = performance.now() - resendStarted;
    check(response.status === 202 && registrationResendMs < simulatedMailDelayMs * 0.75,
      "A valid registration resend responds without waiting for the slow SMTP transport");
    check(capturedMail().filter((message) => message.recipient === registration.email).length === 1,
      "The resend persists its code without submitting email inside the HTTP request");
    const workerStarted = performance.now();
    const newestVerificationMail = mail().filter((message) => message.recipient === registration.email).at(-1);
    const workerDeliveryMs = performance.now() - workerStarted;
    fs.unlinkSync(delayFile);
    check(workerDeliveryMs >= simulatedMailDelayMs && newestVerificationMail,
      "The worker performs the slow delivery after the HTTP request has already completed");
    const otp = newestVerificationMail.body.match(/:\s*(\d{6})/)[1];
    check(newestVerificationMail.subject.startsWith(otp + " - ")
      && newestVerificationMail.htmlBody.includes(">" + otp + "</p>")
      && newestVerificationMail.htmlBody.includes("Hubungi RylVa Green"),
      "Delivered OTP mail includes the complete code in the subject and branded HTML alongside plain text");
    response = await customer.request("verify-email", { code: otp === "000000" ? "000001" : "000000" });
    check(response.status === 422, "An incorrect email verification code cannot activate the account");
    const preVerification = client("customer", customer);
    response = await customer.request("verify-email", { code: otp });
    check(response.status === 200 && response.data.outcome === "emailVerified", "A valid code activates and authenticates the customer atomically");
    check(customer.jar.get("__Host-rg_sid") !== preVerification.jar.get("__Host-rg_sid"), "Email verification regenerates the session ID");
    check((await preVerification.request("session")).status === 401, "The pre-verification session ID cannot access the authenticated account");
    await customer.request("config");
    response = await customer.request("session");
    check(response.status === 200 && response.data.account.role === "CUSTOMER"
      && !JSON.stringify(response.data).includes("hash_kata_sandi"), "Account responses expose only the authenticated customer profile");
    check((await customer.request("verify-email", { code: otp })).status === 422, "A consumed verification code cannot be replayed");
    const formerSession = client("customer", customer);
    check((await customer.request("logout", {})).status === 200, "Logout succeeds with a valid origin and token");
    check((await formerSession.request("session")).status === 401, "Logout immediately revokes a copied session cookie");
    const remembered = client();
    await remembered.request("config");
    response = await remembered.request("login", { email: "registered@auth.example.test", password, remember: true,
      captchaToken: "local-fixture-login" });
    const rememberCookie = response.cookies.find((cookie) => cookie.startsWith("__Host-rg_remember="));
    check(response.status === 200 && rememberCookie && /Max-Age=(?:120959[89]|1209600)/i.test(rememberCookie)
      && /secure/i.test(rememberCookie) && /httponly/i.test(rememberCookie) && /samesite=lax/i.test(rememberCookie),
      "Opt-in login issues a secure fourteen-day device cookie");
    const oldToken = remembered.jar.get("__Host-rg_remember");
    const beforeRestart = remembered.jar.get("__Host-rg_sid");
    remembered.jar.delete("__Host-rg_sid");
    response = await remembered.request("session");
    check(response.status === 200 && response.data.account.email === "registered@auth.example.test"
      && remembered.jar.get("__Host-rg_sid") !== beforeRestart && remembered.jar.get("__Host-rg_remember") !== oldToken,
      "A browser restart restores the customer with fresh session and device credentials");
    const replay = client();
    replay.jar.set("__Host-rg_remember", oldToken);
    check((await replay.request("session")).status === 401, "The rotated device token cannot be replayed");
    const afterLogout = client("customer", remembered);
    afterLogout.jar.delete("__Host-rg_sid");
    await remembered.request("config");
    response = await remembered.request("logout", {});
    check(response.status === 200 && (await afterLogout.request("session")).status === 401,
      "Logout invalidates the persistent device token");
    await remembered.request("config");
    response = await remembered.request("login", { email: "registered@auth.example.test", password, remember: false,
      captchaToken: "local-fixture-login" });
    check(response.status === 200 && !response.cookies.some((cookie) =>
      cookie.startsWith("__Host-rg_remember=") && /Max-Age=1209/.test(cookie)),
      "Unchecked remember preference creates no persistent device cookie");
    remembered.jar.delete("__Host-rg_sid");
    check((await remembered.request("session")).status === 401, "Unchecked login cannot be restored after a browser restart");
    await remembered.request("config");
    await remembered.request("login", { email: "registered@auth.example.test", password, remember: true,
      captchaToken: "local-fixture-login" });
    control("expire-remembered-devices");
    remembered.jar.delete("__Host-rg_sid");
    check((await remembered.request("session")).status === 401, "The persistent token expires after its fixed retention period");

    const active = client();
    await active.request("config");
    response = await active.request("login", { email: "customer@auth.example.test", password: fixture.password,
      captchaToken: "local-fixture-login" });
    check(response.status === 200 && response.data.outcome === "authenticated", "An active customer can authenticate using the database hash");
    await active.request("config");
    response = await active.request("/me");
    const version = response.data.account?.version;
    check(response.status === 200 && response.data.account?.name === "Local Test customer",
      "Account profile reads the authenticated owner from the database (HTTP " + response.status + ", " + (response.data.error?.code || "ok") + ")");
    check(!JSON.stringify(response.data).includes("hash_kata_sandi") && !JSON.stringify(response.data).includes("hash_id_sesi"),
      "Account profile never exposes password hashes or session identifiers");
    check(response.data.account.sessions.some((entry) => entry.current), "The account session list identifies the current browser");
    response = await active.request("/me", { name: "Updated Local Customer", phone: "081234567890", expectedVersion: version }, { method: "PATCH" });
    check(response.status === 200 && response.data.account.name === "Updated Local Customer"
      && response.data.account.phone === "+6281234567890", "Profile updates persist with server-side phone normalization");
    response = await active.request("/me", { name: "Stale overwrite", phone: "", expectedVersion: version }, { method: "PATCH" });
    check(response.status === 409 && response.data.error.code === "ACCOUNT_CONFLICT", "An outdated profile revision cannot overwrite a newer edit");
    const other = client();
    await other.request("config");
    await other.request("login", { email: "registered@auth.example.test", password, captchaToken: "local-fixture-login" });
    response = await other.request("/me");
    check(response.data.account.email === "registered@auth.example.test", "Another customer receives only their own profile");
    const foreignSessionId = response.data.account.sessions.find((entry) => entry.current).id;
    response = await active.request("/me/sessions/revoke", { id: foreignSessionId });
    check(response.status === 404, "A customer cannot revoke a session belonging to another account");
    check((await other.request("session")).status === 200, "A rejected cross-account revocation leaves the other customer authenticated");
    let addressAccount = (await active.request("/me")).data.account;
    const addressValues = { label: "Rumah Contoh", recipient: "Penerima Contoh", recipientPhone: "081234567890",
      street: "Jalan Pengujian Nomor 1", village: "Kelurahan Contoh", district: "Kecamatan Contoh", city: "Bandung",
      province: "Jawa Barat", postcode: "40111", note: "Pagar contoh", point: null, primary: false };
    check(addressAccount.addressesAvailable && addressAccount.capabilities.address && addressAccount.addresses.length === 0,
      "The customer address book loads real empty data with available server capability");
    const beforeAddressVersion = addressAccount.version;
    response = await active.request("/me/addresses/save", { ...addressValues, expectedVersion: beforeAddressVersion });
    addressAccount = response.data.account;
    check(response.status === 200 && addressAccount.addresses.length === 1 && addressAccount.addresses[0].primary,
      "Saving the first address persists it as the primary address");
    response = await active.request("/me/addresses/save", { ...addressValues, expectedVersion: beforeAddressVersion });
    check(response.status === 409 && response.data.error?.code === "ACCOUNT_CONFLICT", "A stale address form cannot duplicate or overwrite newer data");
    const foreignAddressId = addressAccount.addresses[0].id;
    const otherAddressVersion = (await other.request("/me")).data.account.version;
    response = await other.request("/me/addresses/remove", { id: foreignAddressId, expectedVersion: otherAddressVersion });
    check(response.status === 404, "A customer cannot remove an address owned by another customer");
    response = await active.request("/me/addresses/save", { ...addressValues, point: { latitude: 91, longitude: 107 }, expectedVersion: addressAccount.version });
    check(response.status === 422 && response.data.error?.field === "point", "The server rejects out-of-range map coordinates");
    for (let index = 1; index < 5; index++)
    {
      response = await active.request("/me/addresses/save", { ...addressValues, label: "Alamat " + index, expectedVersion: addressAccount.version });
      addressAccount = response.data.account;
    }
    response = await active.request("/me/addresses/save", { ...addressValues, expectedVersion: addressAccount.version });
    check(response.status === 422 && response.data.error?.code === "ADDRESS_LIMIT", "The server enforces the five-active-address limit");
    const nextPrimary = addressAccount.addresses[1].id;
    response = await active.request("/me/addresses/primary", { id: nextPrimary, expectedVersion: addressAccount.version });
    addressAccount = response.data.account;
    check(addressAccount.addresses.filter((address) => address.primary).length === 1 && addressAccount.addresses[0].id === nextPrimary,
      "Selecting a primary address updates exactly one owned address atomically");
    response = await active.request("/me/addresses/remove", { id: nextPrimary, expectedVersion: addressAccount.version });
    addressAccount = response.data.account;
    const addressCounts = JSON.parse(control("address-counts"));
    check(addressAccount.addresses.length === 4 && addressAccount.addresses.filter((address) => address.primary).length === 1
      && Number(addressCounts.total) === 5 && Number(addressCounts.active) === 4,
      "Removing the primary address preserves its stored row and selects another active primary");
    const sameOwner = client();
    await sameOwner.request("config");
    await sameOwner.request("login", { email: "customer@auth.example.test", password: fixture.password, remember: true,
      captchaToken: "local-fixture-login" });
    response = await sameOwner.request("/me");
    const ownSessionId = response.data.account.sessions.find((entry) => entry.current).id;
    response = await active.request("/me/sessions/revoke", { id: ownSessionId });
    check(response.status === 200, "The owner can revoke another browser session");
    check((await sameOwner.request("session")).status === 401, "Revocation immediately invalidates the other browser cookie");
    sameOwner.jar.delete("__Host-rg_sid");
    check((await sameOwner.request("session")).status === 401, "Revocation also invalidates the other browser's remembered device");
    check((await customer.request("/me")).status === 401, "Anonymous account profile access is rejected by the server");
    const recovery = client();
    await recovery.request("config");
    const recoveryCounts = JSON.parse(control("recovery-counts"));
    response = await recovery.request("forgot-password", { email: "unknown@auth.example.test" });
    check(response.status === 422 && response.data.error.code === "EMAIL_NOT_REGISTERED"
      && response.data.error.field === "email", "Unknown customer emails receive the owner-requested not-registered result");
    check(JSON.stringify(JSON.parse(control("recovery-counts"))) === JSON.stringify(recoveryCounts),
      "An unknown recovery address creates no account, reset challenge or queued recovery email");
    check(!mail().some((message) => message.recipient === "unknown@auth.example.test"),
      "An unknown recovery address receives no delivered email");
    for (const prefix of ["unverified", "suspended", "admin"])
    {
      response = await recovery.request("forgot-password", { email: prefix + "@auth.example.test" });
      const expectedOutcome = prefix === "admin"
        ? response.status === 422 && response.data.error.code === "EMAIL_NOT_REGISTERED"
        : response.status === 200 && response.data.outcome === "recoveryRequested";
      check(expectedOutcome
        && JSON.stringify(JSON.parse(control("recovery-counts"))) === JSON.stringify(recoveryCounts),
        "Recovery sends no email for an ineligible account: " + prefix);
    }
    response = await recovery.request("forgot-password", { email: "customer@auth.example.test" });
    check(response.status === 200 && response.data.outcome === "recoveryRequested",
      "An active customer email can request a password recovery message");
    const resetMail = mail().find((message) => message.recipient === "customer@auth.example.test" && message.body.includes("#token="));
    check(Boolean(resetMail) && !resetMail.body.includes("&token="), "Reset email links carry the token in the fragment instead of server access logs");
    const token = resetMail.body.match(/#token=([a-f0-9]{64})/)[1];
    const resetUrl = resetMail.body.match(/https?:\/\/[^\s]+#token=[a-f0-9]{64}/)[0];
    check(resetMail.htmlBody?.includes("Atur Ulang Kata Sandi")
      && resetMail.htmlBody.includes("Jika tombol tidak terbuka")
      && resetMail.htmlBody.split(resetUrl).length === 4,
      "Recovery delivery contains the branded HTML button and the same visible fallback URL");
    response = await recovery.request("reset-context", { token });
    check(response.status === 200 && response.data.resetAvailable === true, "Reset context validates the token through a POST body");
    const newPassword = "Changed-" + crypto.randomBytes(12).toString("hex");
    response = await recovery.request("reset-password", { token, password: newPassword, confirmPassword: newPassword });
    check(response.status === 200 && response.data.outcome === "passwordReset", "A valid reset replaces the password without automatic login");
    const resetNotice = mail().find((message) => message.recipient === "customer@auth.example.test"
      && message.subject === "Kata sandi RylVa Green diubah");
    check(resetNotice?.htmlBody?.includes("Amankan Akun")
      && resetNotice.htmlBody.includes("forgot-password.html")
      && resetNotice.htmlBody.includes("Jika tombol tidak terbuka")
      && !resetNotice.htmlBody.includes("#token="),
      "Password reset delivers an HTML security notice with recovery action and no new reset token");
    check((await active.request("session")).status === 401, "Password reset revokes every prior account session");
    await recovery.request("config");
    check((await recovery.request("reset-context", { token })).status === 422, "A used reset token cannot be reused");
    check((await recovery.request("session")).status === 401, "Reset does not authenticate the recovery browser");
    for (let attempt = 0; attempt < 4; attempt++)
    {
      response = await recovery.request("forgot-password", { email: "absent-budget@auth.example.test" });
    }
    check(response.status === 429 && response.data.error.code === "RATE_LIMITED"
      && Number(response.headers.get("retry-after")) > 0,
      "Recovery email lookup stops at the configured limit and supplies a retry time");
    response = await recovery.request("login", { email: "customer@auth.example.test", password: fixture.password,
      captchaToken: "local-fixture-login" });
    check(response.status === 401, "The old password stops working after reset");
    response = await recovery.request("login", { email: "customer@auth.example.test", password: newPassword,
      captchaToken: "local-fixture-login" });
    check(response.status === 200, "The replacement password can authenticate");
    let currentPassword = newPassword;
    await recovery.request("config");
    const passwordObserver = client();
    await passwordObserver.request("config");
    await passwordObserver.request("login", { email: "customer@auth.example.test", password: currentPassword,
      captchaToken: "local-fixture-login" });
    response = await recovery.request("/me");
    const passwordVersion = response.data.account.version;
    const changedPassword = "AccountChange-" + crypto.randomBytes(12).toString("hex");
    response = await recovery.request("/me/password", { currentPassword: "incorrect", newPassword: changedPassword,
      confirmPassword: changedPassword, expectedVersion: passwordVersion });
    check(response.status === 422 && response.data.error.field === "currentPassword", "Account password changes require valid reauthentication");
    response = await recovery.request("/me/password", { currentPassword, newPassword: changedPassword,
      confirmPassword: changedPassword, expectedVersion: passwordVersion });
    check(response.status === 200, "An authenticated customer can change their password after reauthentication");
    const changedNotices = mail().filter((message) => message.recipient === "customer@auth.example.test"
      && message.subject === "Kata sandi RylVa Green diubah");
    check(changedNotices.length === 2 && changedNotices.every((message) =>
      message.htmlBody?.includes("Amankan Akun") && message.htmlBody.includes("Jika tombol tidak terbuka")),
      "An authenticated password change uses the same branded security email as password reset");
    currentPassword = changedPassword;
    check((await passwordObserver.request("session")).status === 401, "Account password changes revoke other browser sessions");
    check((await recovery.request("session")).status === 200, "Account password changes retain the current authorized session");
    let newest = null;
    for (let index = 0; index < 5; index++)
    {
      newest = client();
      await newest.request("config");
      await newest.request("login", { email: "customer@auth.example.test", password: currentPassword,
        captchaToken: "local-fixture-login" });
    }
    check((await recovery.request("session")).status === 401, "A sixth concurrent customer login revokes the oldest active session");
    response = await newest.request("/me");
    check(response.data.account.sessions.length === 5, "The customer session list enforces the configured five-session limit");

    const staff = client("staff");
    response = await staff.request("config");
    check(response.cookies.some((cookie) => cookie.startsWith("__Host-rg_staff=") && /samesite=strict/i.test(cookie)),
      "Staff use a separate host cookie with SameSite Strict");
    response = await staff.request("login", { email: "admin@auth.example.test", password: fixture.password, remember: true });
    check(response.status === 200 && response.data.outcome === "mfaRequired", "Staff password verification creates only an MFA challenge");
    check((await staff.request("session")).status === 401, "Staff cannot access an account before completing MFA");
    const beforeMfa = client("staff", staff);
    const usedStaffTotp = control("totp");
    response = await staff.request("mfa", { code: usedStaffTotp });
    check(response.status === 200 && response.data.outcome === "authenticated", "A current TOTP code completes staff authentication");
    check(staff.jar.get("__Host-rg_staff") !== beforeMfa.jar.get("__Host-rg_staff"), "MFA completion regenerates the staff session ID");
    check((await beforeMfa.request("session")).status === 401, "A copied pre-MFA cookie remains unauthenticated");
    response = await staff.request("session");
    check(response.status === 200 && response.data.account.role === "ADMIN", "Only an MFA-verified staff session receives its profile");
    check(!staff.jar.has("__Host-rg_remember"), "Staff login never issues a persistent customer device cookie");
    check((await staff.request("/me")).status === 401, "A staff cookie cannot be used to read a customer profile");
    const secondStaff = client("staff");
    await secondStaff.request("config");
    await secondStaff.request("login", { email: "admin@auth.example.test", password: fixture.password });
    response = await secondStaff.request("mfa", { code: usedStaffTotp });
    check(response.status === 401 && response.data.error?.code === "MFA_INVALID", "A staff TOTP time counter cannot be replayed in another session");
    const backupFixture = JSON.parse(control("staff-backup-fixture"));
    response = await secondStaff.request("mfa", { code: backupFixture.code, method: "backup", captchaToken: "local-fixture-staff-mfa" });
    check(response.status === 401, "Admin accounts cannot authenticate using SuperAdmin backup codes");
    control("reset-rate-fixture");
    const superadmin = client("staff");
    await superadmin.request("config");
    await superadmin.request("login", { email: "superadmin@auth.example.test", password: fixture.password });
    response = await superadmin.request("mfa", { code: backupFixture.code, method: "backup" });
    check(response.status === 200 && response.data.outcome === "authenticated", "A valid SuperAdmin backup code establishes an MFA-verified session");
    response = await superadmin.request("session");
    check(response.status === 200 && response.data.account.role === "SUPERADMIN", "Backup authentication retains the role read from the database");
    const invitationEmail = "invited@auth.example.test";
    response = await superadmin.request("invite", { email: invitationEmail, name: "Admin Undangan",
      currentPassword: fixture.password });
    check(response.status === 200 && response.data.outcome === "invitationQueued", "An MFA-verified SuperAdmin can issue a password-free staff invitation: "
      + response.status + " " + (response.data.error?.code || ""));
    const invitationMail = fs.readFileSync(path.join(fixture.directory, "mail.jsonl"), "utf8").trim().split("\n")
      .map((line) => JSON.parse(line)).findLast((entry) => entry.recipient === invitationEmail);
    const activationToken = invitationMail.body.match(/#activation=([a-f0-9]{64})/)[1];
    check(!invitationMail.body.includes(fixture.password) && invitationMail.htmlBody.includes("Aktifkan Akun Staf"),
      "Staff invitations contain a branded activation action and no initial password");
    const invited = client("staff");
    await invited.request("config");
    response = await invited.request("login", { email: invitationEmail, password: fixture.password });
    check(response.status === 401, "An invited staff account cannot log in before enrolling MFA");
    control("reset-rate-fixture");
    response = await invited.request("enrollment-begin", { token: activationToken, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 200 && /^[A-Z2-7]{32}$/.test(response.data.secret), "A valid staff invitation provides an authenticator key after password validation");
    const enrollmentSecret = response.data.secret;
    response = await invited.request("enrollment-complete", { code: "wrong" });
    check(response.status === 422 && response.data.error?.code === "MFA_INVALID", "Wrong enrollment codes leave activation incomplete and retryable");
    response = await invited.request("enrollment-complete", { code: currentTotp(enrollmentSecret) });
    check(response.status === 200 && response.data.outcome === "activated" && response.data.backupCodes.length === 0,
      "A matching authenticator code activates an Admin without SuperAdmin backup privileges");
    check((await invited.request("session")).status === 401, "Activation does not silently create a fully authenticated staff session");
    response = await invited.request("enrollment-begin", { token: activationToken, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 422 && response.data.error?.code === "INVITATION_UNAVAILABLE", "A consumed activation invitation cannot be replayed");
    const replayBackup = client("staff");
    await replayBackup.request("config");
    await replayBackup.request("login", { email: "superadmin@auth.example.test", password: fixture.password });
    response = await replayBackup.request("mfa", { code: backupFixture.code, method: "backup" });
    check(response.status === 401 && response.data.error?.code === "MFA_INVALID", "A consumed SuperAdmin backup code cannot be reused");
    control("reset-rate-fixture");
    const customerRole = client();
    await customerRole.request("config");
    response = await customerRole.request("login", { email: "admin@auth.example.test", password: fixture.password,
      captchaToken: "local-fixture-login" });
    check(response.status === 401, "A staff identity cannot log in through the customer channel");
    response = await secondStaff.request("login", { email: "customer@auth.example.test", password: currentPassword,
      captchaToken: "local-fixture-staff-login" });
    check(response.status === 401, "A customer identity cannot log in through the staff channel");

    control("reset-rate-fixture");
    const limited = client();
    await limited.request("config");
    for (let attempt = 1; attempt <= 5; attempt++)
    {
      response = await limited.request("login", { email: "customer@auth.example.test", password: "incorrect",
        captchaToken: "local-fixture-login" });
      check(response.status === 401, "Customer account failure " + attempt + " is recorded");
    }
    response = await limited.request("login", { email: "customer@auth.example.test", password: currentPassword,
      captchaToken: "local-fixture-login" });
    check(response.status === 429 && Number(response.headers.get("retry-after")) > 0, "Five account failures block even the correct password with a recovery delay");
    for (let attempt = 6; attempt <= 20; attempt++)
    {
      response = await limited.request("login", { email: "budget-" + attempt + "@auth.example.test", password: "incorrect",
        captchaToken: "local-fixture-login" }, { headers: { "X-Forwarded-For": "192.0.2." + attempt } });
      check(response.status === 401, "The shared IP budget permits failure " + attempt + " across different accounts");
    }
    response = await limited.request("login", { email: "one-more@auth.example.test", password: "incorrect",
      captchaToken: "local-fixture-login" }, { headers: { "X-Forwarded-For": "198.51.100.50" } });
    check(response.status === 429, "Twenty failures per IP block another account and ignore an untrusted forwarded address");
    const inspection = JSON.parse(control("inspect"));
    check(inspection.registeredCount === 1 && inspection.registeredActive && inspection.passwordHashed,
      "The database contains one activated registered account with a real password hash");
    check(inspection.consentVersionRecorded, "Registration records the exact approved consent version and server timestamp");
    check(inspection.otpAbsentFromStoredSubjects, "OTP delivery subjects never expose the code in the plain database subject column");
    mail();
    const delivery = JSON.parse(control("outbox-recovery"));
    check(delivery.retryDelayed && delivery.providerDetailsHidden, "SMTP failures schedule a delayed retry without exposing provider details");
    check(delivery.retryDelivered, "A recoverable outbox failure can be delivered on the next due attempt");
    check(delivery.expiredCancelled, "Expired challenge emails are cancelled instead of being delivered");
    check(JSON.parse(control("inspect")).deliveredSecretsCleared, "Delivered outbox rows no longer retain encrypted OTP or reset bodies");
    control("reset-rate-fixture");
    const emailOwner = client();
    await emailOwner.request("config");
    await emailOwner.request("login", { email: "registered@auth.example.test", password, captchaToken: "local-fixture-login" });
    await emailOwner.request("config");
    let emailAccount = (await emailOwner.request("/me")).data.account;
    response = await emailOwner.request("/me/email", { email: "changed@auth.example.test", currentPassword: "incorrect",
      expectedVersion: emailAccount.version });
    check(response.status === 401 && response.data.error?.code === "WRONG_PASSWORD", "Changing an email requires proof of the current password");
    response = await emailOwner.request("/me/email", { email: "customer@auth.example.test", currentPassword: password,
      expectedVersion: emailAccount.version });
    check(response.status === 409 && response.data.error?.code === "EMAIL_CONFLICT", "An existing account email cannot be claimed by another customer");
    response = await emailOwner.request("/me/email", { email: "changed@auth.example.test", currentPassword: password,
      expectedVersion: emailAccount.version });
    emailAccount = response.data.account;
    check(response.status === 200 && emailAccount.email === "registered@auth.example.test"
      && emailAccount.pendingEmail.email === "changed@auth.example.test" && emailAccount.pendingEmail.sent,
      "Requesting an email change retains the old address until the new address is verified");
    const changeMail = capturedMail().findLast((message) => message.recipient === "changed@auth.example.test");
    const changeCode = changeMail.body.match(/\b([0-9]{6})\b/)[1];
    response = await emailOwner.request("/me/email/resend", { expectedVersion: emailAccount.version });
    check(response.status === 429 && Number(response.headers.get("retry-after")) > 0, "Email-change resends enforce the 60-second cooldown");
    const wrongChangeCode = (changeCode[0] === "0" ? "1" : "0") + changeCode.slice(1);
    response = await emailOwner.request("/me/email/verify", { code: wrongChangeCode, expectedVersion: emailAccount.version });
    check(response.status === 422 && response.data.error?.code === "CODE_INVALID", "Wrong email-change codes are rejected without changing the account address");
    const otherEmailSession = client();
    await otherEmailSession.request("config");
    await otherEmailSession.request("login", { email: "registered@auth.example.test", password, captchaToken: "local-fixture-login" });
    response = await emailOwner.request("/me/email/verify", { code: changeCode, expectedVersion: emailAccount.version });
    emailAccount = response.data.account;
    check(response.status === 200 && emailAccount.email === "changed@auth.example.test" && emailAccount.pendingEmail === null,
      "A correct one-time code atomically completes the email change and clears its pending state");
    check(capturedMail().some((message) => message.recipient === "registered@auth.example.test"
      && message.subject === "Email akun RylVa Green diubah" && message.htmlBody.includes("Hubungi Bantuan")),
      "A completed email change sends a branded security notification to the previous address");
    check((await otherEmailSession.request("session")).status === 401, "Email changes revoke other customer sessions while keeping the current session usable");
    response = await emailOwner.request("/me/email/verify", { code: changeCode, expectedVersion: emailAccount.version });
    check(response.status === 422 && response.data.error?.code === "CODE_EXPIRED", "A consumed email-change code cannot be replayed");
    control("reset-rate-fixture");
    response = await emailOwner.request("/me/email", { email: "locked-change@auth.example.test", currentPassword: password,
      expectedVersion: emailAccount.version });
    emailAccount = response.data.account;
    const lockedMail = capturedMail().findLast((message) => message.recipient === "locked-change@auth.example.test");
    const lockedCode = lockedMail.body.match(/\b([0-9]{6})\b/)[1];
    const rejectedCode = (lockedCode[0] === "0" ? "1" : "0") + lockedCode.slice(1);
    for (let attempt = 0; attempt < 5; attempt++)
    {
      response = await emailOwner.request("/me/email/verify", { code: rejectedCode, expectedVersion: emailAccount.version });
    }
    check(response.status === 422 && response.data.error?.code === "CODE_LOCKED", "Five incorrect email-change codes cancel the challenge durably");
    response = await emailOwner.request("/me");
    check(response.data.account.email === "changed@auth.example.test"
      && response.data.account.pendingEmail.expiresAt <= response.data.account.serverNow,
      "Reloading after a locked challenge retains the account email and an expired verification state");
    control("expire-email-change");
    response = await emailOwner.request("/me/email/resend", { expectedVersion: emailAccount.version });
    emailAccount = response.data.account;
    check(response.status === 200 && emailAccount.pendingEmail.failures === 0
      && emailAccount.pendingEmail.verificationAvailable && !emailAccount.pendingEmail.sent,
      "Requesting a new email-change code restores verification after the cooldown");
    control("expire-email-change");
    response = await emailOwner.request("/me/email/verify", { code: lockedCode, expectedVersion: emailAccount.version });
    check(response.status === 422 && response.data.error?.code === "CODE_EXPIRED", "Expired email-change challenges never change the account email");
    control("defer-next-mail");
    response = await emailOwner.request("/me/email/resend", { expectedVersion: emailAccount.version });
    check(response.status === 200 && response.data.account.pendingEmail.deliveryStatus === "queued"
      && !response.data.account.pendingEmail.sent,
      "An email-change resend returns its queued state before contacting SMTP");
    control("deliver");
    response = await emailOwner.request("/me");
    check(response.status === 200 && response.data.account.pendingEmail.deliveryStatus === "retrying"
      && !response.data.account.pendingEmail.sent && response.data.account.pendingEmail.verificationAvailable,
      "Deferred delivery is not claimed as sent and does not prevent entering a code received later");
    check(!serverLog.includes("PHP Warning") && !serverLog.includes("PHP Fatal"), "Authentication flows complete without PHP warnings or fatal errors");
    const report = { passed: true, checkedAt: new Date().toISOString(), engine: ENGINE, count: checks.length, checks,
      resendTiming: { simulatedMailDelayMs, registrationResendMs, workerDeliveryMs } };
    fs.mkdirSync(path.join(ROOT, "storage/reports/foundation"), { recursive: true });
    fs.writeFileSync(path.join(ROOT, "storage/reports/foundation/auth-http-" + ENGINE + ".json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, engine: ENGINE, count: checks.length }));
  }
  catch (error)
  {
    fs.writeFileSync(path.join(fixture.directory, "server.log"), serverLog);
    throw error;
  }
  finally
  {
    server.kill();
    if (server.exitCode === null)
    {
      await new Promise((resolve) => server.once("exit", resolve));
    }
  }
}

module.exports = { runPhp, freePort, currentTotp };

if (require.main === module)
{
  verify().catch((error) =>
  {
    console.error(error.message);
    process.exitCode = 1;
  });
}
