"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp, freePort, currentTotp } = require("./verify-auth-http.cjs");

const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv[2] || "mysql";
if (!["mysql", "mariadb"].includes(ENGINE))
{
  throw new Error("Choose an isolated MySQL or MariaDB fixture.");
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
  function client()
  {
    const jar = new Map();
    const state = { jar, csrf: "" };
    state.request = async (url, values = null, options = {}) =>
    {
      const headers = { Accept: "application/json", "User-Agent": "Rylva staff management regression" };
      if (jar.size)
      {
        headers.Cookie = [...jar].map(([key, value]) => key + "=" + value).join("; ");
      }
      if (values !== null)
      {
        headers["Content-Type"] = "application/json";
        headers.Origin = baseUrl;
        if (options.csrf !== false)
        {
          headers["X-CSRF-Token"] = state.csrf;
        }
      }
      const response = await fetch(baseUrl + url,
      {
        method: values === null ? "GET" : "POST",
        headers,
        body: values === null ? undefined : JSON.stringify(values),
        signal: AbortSignal.timeout(15000)
      });
      for (const cookie of response.headers.getSetCookie())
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
      return { status: response.status, data };
    };
    return state;
  }
  const signIn = async (email) =>
  {
    const staff = client();
    await staff.request("/staff/auth/config");
    let response = await staff.request("/staff/auth/login", { email, password: fixture.password });
    if (response.status !== 200 || response.data.outcome !== "mfaRequired")
    {
      throw new Error("Staff password step failed for a fixture account.");
    }
    response = await staff.request("/staff/auth/mfa", { code: control("totp") });
    if (response.status !== 200 || response.data.outcome !== "authenticated")
    {
      throw new Error("Staff MFA step failed for a fixture account.");
    }
    response = await staff.request("/staff/auth/session");
    return { staff, account: response.data.account };
  };
  const latestMail = (recipient, pattern = /#activation=/) =>
  {
    control("deliver");
    const file = path.join(fixture.directory, "mail.jsonl");
    const lines = fs.existsSync(file) ? fs.readFileSync(file, "utf8").trim().split("\n").filter(Boolean) : [];
    return lines.map(JSON.parse).findLast((entry) => entry.recipient === recipient && pattern.test(entry.body));
  };
  const activationToken = (mail) => mail.body.match(/#activation=([a-f0-9]{64})/)[1];
  const waitForNextTotpWindow = async () =>
  {
    const window = Math.floor(Date.now() / 30000);
    while (Math.floor(Date.now() / 30000) === window)
    {
      await new Promise((resolve) => setTimeout(resolve, 500));
    }
  };
  const staffList = async (actor) => (await actor.request("/api/staff/accounts")).data.staff;
  const byEmail = (list, email) => list.find((row) => row.email === email);
  try
  {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++)
    {
      try
      {
        const response = await fetch(baseUrl + "/staff/auth/config", { signal: AbortSignal.timeout(1000) });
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
    check(ready, "The real PHP staff management HTTP fixture starts successfully");
    const anonymous = client();
    let response = await anonymous.request("/api/staff/accounts");
    check(response.status === 401 && response.data.error?.code === "AUTHENTICATION_REQUIRED",
      "Anonymous callers cannot list staff accounts");
    const { staff: superadmin, account: superadminAccount } = await signIn("superadmin@auth.example.test");
    const { staff: admin, account: adminAccount } = await signIn("admin@auth.example.test");
    check(superadminAccount.role === "SUPERADMIN" && adminAccount.role === "ADMIN",
      "The fixture SuperAdmin and Admin both hold MFA-verified staff sessions");
    response = await admin.request("/api/staff/accounts");
    check(response.status === 403 && response.data.error?.code === "ACCESS_DENIED", "An Admin session cannot list staff accounts");
    const command = (id, extra = {}) => ({ accountId: Number(id), currentPassword: fixture.password,
      reason: "Permintaan resmi pemilik toko untuk pengujian", ...extra });
    response = await admin.request("/api/staff/accounts/deactivate", command(superadminAccount.id));
    check(response.status === 403 && response.data.error?.code === "ACCESS_DENIED",
      "An Admin session cannot run staff management commands");
    let list = await staffList(superadmin);
    const listedAdmin = byEmail(list, "admin@auth.example.test");
    check(list.length >= 2 && listedAdmin.status === "AKTIF" && listedAdmin.role === "ADMIN" && listedAdmin.mfaActive === true
      && !byEmail(list, "customer@auth.example.test"), "A SuperAdmin sees staff accounts only, with status and MFA state");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(adminAccount.id), { csrf: false });
    check(response.status >= 400 && response.status < 500 && Boolean(response.data.error?.code)
      && byEmail(await staffList(superadmin), "admin@auth.example.test").status === "AKTIF",
      "A command without a CSRF token is refused and changes nothing");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(adminAccount.id, { currentPassword: "wrong-password" }));
    check(response.status === 401 && response.data.error?.code === "REAUTHENTICATION_REQUIRED",
      "A wrong SuperAdmin password is refused");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(adminAccount.id, { reason: "pendek" }));
    check(response.status === 422 && response.data.error?.code === "VALIDATION_FAILED", "A short reason is refused");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(999999999));
    check(response.status === 404 && response.data.error?.code === "STAFF_NOT_FOUND", "An unknown account is not found");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(superadminAccount.id));
    check(response.status === 409 && response.data.error?.code === "STAFF_TARGET_NOT_ALLOWED",
      "A SuperAdmin account cannot be managed through the staff management endpoints");
    response = await superadmin.request("/api/staff/accounts/deactivate", command(adminAccount.id,
      { reason: "Admin berhenti bertugas pada toko" }));
    check(response.status === 200 && response.data.outcome === "staffDeactivated" && response.data.sessionsRevoked >= 1
      && !("messageId" in response.data), "A SuperAdmin deactivates an Admin and revokes live sessions without leaking internals");
    response = await admin.request("/staff/auth/session");
    check([401, 403].includes(response.status), "The deactivated Admin's existing session stops working immediately");
    response = await signIn("admin@auth.example.test").then(() => ({ status: 200 }), () => ({ status: 401 }));
    check(response.status === 401, "A deactivated Admin cannot start a new staff session");
    control("reset-rate-fixture");
    list = await staffList(superadmin);
    check(byEmail(list, "admin@auth.example.test").status === "DINONAKTIFKAN"
      && byEmail(list, "admin@auth.example.test").deactivationReason === "Admin berhenti bertugas pada toko",
      "The staff list shows the deactivation status and reason");
    response = await superadmin.request("/api/staff/accounts/reactivate", command(adminAccount.id));
    check(response.status === 200 && response.data.outcome === "staffReactivated", "A SuperAdmin reactivates the Admin");
    await waitForNextTotpWindow();
    const { staff: returned } = await signIn("admin@auth.example.test");
    response = await returned.request("/staff/auth/session");
    check(response.status === 200 && response.data.account.role === "ADMIN", "A reactivated Admin regains real staff access");
    response = await superadmin.request("/api/staff/accounts/reset-mfa", command(adminAccount.id));
    check(response.status === 422 && response.data.error?.code === "VALIDATION_FAILED",
      "MFA reset requires an explicit identity verification statement");
    response = await superadmin.request("/api/staff/accounts/reset-mfa", command(adminAccount.id,
      { identityVerified: true, reason: "Identitas diverifikasi lewat panggilan video dengan pemilik" }));
    check(response.status === 200 && response.data.outcome === "mfaReset" && response.data.sessionsRevoked >= 1
      && !("messageId" in response.data), "A SuperAdmin resets Admin MFA and revokes the Admin's sessions");
    response = await returned.request("/staff/auth/session");
    check([401, 403].includes(response.status), "The Admin's session from before the MFA reset no longer works");
    control("reset-rate-fixture");
    const resetMail = latestMail("admin@auth.example.test");
    check(resetMail && !resetMail.body.includes(fixture.password) && /#activation=[a-f0-9]{64}/.test(resetMail.body),
      "The MFA reset sends a fresh activation link and never a password");
    check(Boolean(latestMail("admin@auth.example.test", /MFA akun staf Anda telah direset/)),
      "The MFA reset also queues the N-17 security notification");
    const oldPasswordClient = client();
    await oldPasswordClient.request("/staff/auth/config");
    response = await oldPasswordClient.request("/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password });
    check(response.status === 401, "After an MFA reset the old password no longer signs the Admin in");
    control("reset-rate-fixture");
    const token = activationToken(resetMail);
    const reenroll = client();
    await reenroll.request("/staff/auth/config");
    response = await reenroll.request("/staff/auth/enrollment-begin", { token, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 200 && /^[A-Z2-7]{32}$/.test(response.data.secret), "The Admin starts re-enrollment with a new authenticator key");
    const reenrollmentSecret = response.data.secret;
    response = await reenroll.request("/staff/auth/enrollment-complete", { code: currentTotp(response.data.secret) });
    check(response.status === 200 && response.data.outcome === "activated", "The Admin completes re-enrollment with the new key");
    response = await reenroll.request("/staff/auth/enrollment-begin", { token, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 422 && response.data.error?.code === "INVITATION_UNAVAILABLE", "A used re-enrollment link cannot be replayed");
    list = await staffList(superadmin);
    check(byEmail(list, "admin@auth.example.test").status === "AKTIF" && byEmail(list, "admin@auth.example.test").mfaActive === true,
      "The re-enrolled Admin is active with MFA again");
    const pendingEmail = "pending-admin@auth.example.test";
    response = await superadmin.request("/staff/auth/invite", { email: pendingEmail, name: "Admin Menunggu",
      currentPassword: fixture.password });
    check(response.status === 200 && response.data.outcome === "invitationQueued", "The existing invite endpoint still queues an invitation");
    const firstToken = activationToken(latestMail(pendingEmail));
    const pending = byEmail(await staffList(superadmin), pendingEmail);
    check(pending.status === "BELUM_TERVERIFIKASI" && /Z$/.test(pending.invitationExpiresAt),
      "A pending Admin shows an invitation expiry in UTC");
    response = await superadmin.request("/api/staff/accounts/resend-invitation", { accountId: Number(pending.id),
      currentPassword: fixture.password });
    check(response.status === 200 && response.data.outcome === "invitationQueued", "A SuperAdmin resends a pending invitation");
    const secondToken = activationToken(latestMail(pendingEmail));
    check(secondToken !== firstToken, "Resending creates a different activation token");
    control("reset-rate-fixture");
    const stale = client();
    await stale.request("/staff/auth/config");
    response = await stale.request("/staff/auth/enrollment-begin", { token: firstToken, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 422 && response.data.error?.code === "INVITATION_UNAVAILABLE", "The replaced invitation token is refused");
    response = await superadmin.request("/api/staff/accounts/revoke-invitation", command(pending.id));
    check(response.status === 200 && response.data.outcome === "invitationRevoked", "A SuperAdmin revokes a pending invitation");
    check(byEmail(await staffList(superadmin), pendingEmail).invitationExpiresAt === null, "A revoked invitation no longer shows an expiry");
    control("reset-rate-fixture");
    response = await stale.request("/staff/auth/enrollment-begin", { token: secondToken, password: fixture.password,
      confirmPassword: fixture.password });
    check(response.status === 422 && response.data.error?.code === "INVITATION_UNAVAILABLE", "A revoked invitation token cannot start enrollment");
    const audit = JSON.parse(control("audit-summary"));
    const expected = { "STAFF_ACCOUNT_DEACTIVATED:BERHASIL": 1, "STAFF_ACCOUNT_DEACTIVATED:DITOLAK": 3,
      "STAFF_ACCOUNT_REACTIVATED:BERHASIL": 1, "STAFF_MFA_RESET:BERHASIL": 1, "STAFF_INVITATION_CREATED:BERHASIL": 1,
      "STAFF_INVITATION_REISSUED:BERHASIL": 1, "STAFF_INVITATION_REVOKED:BERHASIL": 1 };
    check(Object.entries(expected).every(([key, total]) => audit.counts[key] === total),
      "Every successful and refused staff operation left exactly one audit entry: " + JSON.stringify(audit.counts));
    check(audit.chainValid === true && audit.chainChecked >= 9, "The audit chain verifies after the HTTP operations");
    check(audit.successActors.length === 1 && audit.successActors[0] === Number(superadminAccount.id),
      "Every successful staff-management audit entry names the acting SuperAdmin");
    check((audit.counts['STAFF_LOGIN_SUCCEEDED:BERHASIL'] || 0) >= 3
      && (audit.counts['STAFF_LOGIN_FAILED:GAGAL'] || 0) >= 1,
      "Successful MFA logins and failed staff password attempts also enter the audit chain");
    check(JSON.stringify(audit.addresses) === JSON.stringify(["127.0.0.1"]) && audit.emailLeaks === 0,
      "Audit entries record the client address and never email addresses");
    response = await anonymous.request("/api/staff/audit");
    check(response.status === 401, "Anonymous callers cannot read the audit log");
    response = await superadmin.request("/api/staff/audit");
    check(response.status === 200 && response.data.scope === "all" && response.data.entries.length > 0,
      "A real SuperAdmin session reads the complete audit scope");
    const supervisorEntry = response.data.entries.find((entry) => entry.actorId === String(superadminAccount.id));
    response = await reenroll.request("/api/staff/audit");
    check(response.status === 401, "Enrollment without a staff session cannot read audit entries");
    response = await superadmin.request("/api/staff/audit/entry?id=" + supervisorEntry.id);
    check(response.status === 200 && response.data.entry.id === supervisorEntry.id
      && !("hash_entri" in response.data.entry), "Audit details return recorded metadata without internal chain fields");
    response = await superadmin.request("/api/staff/audit?result=DITOLAK");
    check(response.status === 200 && response.data.entries.every((entry) => entry.result === "DITOLAK"),
      "The HTTP result filter preserves the denied action state");
    response = await superadmin.request("/api/staff/audit?from=2026-02-30");
    check(response.status === 422, "The HTTP audit reader rejects invalid dates");
    await waitForNextTotpWindow();
    const ownAuditReader = client();
    await ownAuditReader.request("/staff/auth/config");
    await ownAuditReader.request("/staff/auth/login", { email: "admin@auth.example.test", password: fixture.password });
    await ownAuditReader.request("/staff/auth/mfa", { code: currentTotp(reenrollmentSecret) });
    response = await ownAuditReader.request("/api/staff/audit?role=SUPERADMIN");
    check(response.status === 200 && response.data.scope === "self"
      && response.data.entries.every((entry) => entry.actorId === String(adminAccount.id)),
      "A real Admin session cannot override its audit scope through URL input");
    response = await ownAuditReader.request("/api/staff/audit/entry?id=" + supervisorEntry.id);
    check(response.status === 404, "The real Admin session cannot read another staff actor's detail");
    control("block-audit-writes");
    try
    {
      response = await superadmin.request("/api/staff/audit");
      check(response.status === 503 && !response.data.entries,
        "An audit storage failure returns no audit rows through HTTP");
      const unrecordedLogin = client();
      await unrecordedLogin.request("/staff/auth/config");
      await unrecordedLogin.request("/staff/auth/login", { email: "superadmin@auth.example.test", password: fixture.password });
      response = await unrecordedLogin.request("/staff/auth/mfa", { code: control("totp") });
      check(response.status === 503, "A successful MFA proof is not reported as login success when its audit cannot be written");
      response = await unrecordedLogin.request("/staff/auth/session");
      check(response.status === 401, "The staff session created before the failed audit write is revoked immediately");
    }
    finally
    {
      control("unblock-audit-writes");
    }
    const report = { passed: true, count: checks.length, engine: ENGINE, checks, realEmailSent: false,
      productionDatabaseTouched: false };
    const reportDirectory = path.join(ROOT, "storage/reports/foundation");
    fs.mkdirSync(reportDirectory, { recursive: true });
    fs.writeFileSync(path.join(reportDirectory, "staff-management-http-" + ENGINE + ".json"), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, engine: ENGINE }));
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

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
