"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawn, spawnSync } = require("node:child_process");
const { freePort } = require("./verify-auth-http.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || path.join(ROOT, "storage/cache/php-8.2.36/php.exe");
const packageReport = JSON.parse(fs.readFileSync(path.join(ROOT, "storage/reports/staging/manual/package.json")));
const hash = (file) => crypto.createHash("sha256").update(fs.readFileSync(file)).digest("hex");

async function verify()
{
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  check(hash(packageReport.archive) === packageReport.sha256, "The deployable ZIP matches its published SHA-256");
  const fixture = fs.mkdtempSync(path.join(ROOT, "storage/cache/manual-deployment-test-"));
  const extraction = path.join(fixture, "extracted");
  fs.mkdirSync(extraction);
  const extract = spawnSync(PHP, ["-r", "(new PharData($argv[1]))->extractTo($argv[2]);",
    packageReport.archive, extraction], { cwd: ROOT, windowsHide: true, encoding: "utf8" });
  check(extract.status === 0, "The archive extracts successfully without server-side Composer or npm");
  const bundle = path.join(extraction, "rylva-deploy-" + packageReport.releaseId);
  const installer = path.join(bundle, "install.php");
  const manifest = JSON.parse(fs.readFileSync(path.join(bundle, "manifest.json")));
  check(manifest.deploymentProfile === packageReport.deploymentProfile
    && manifest.productionAuditIsolation === false,
  "The package records its deployment profile without claiming production isolation");
  if (manifest.deploymentProfile === "shared-account-uat")
  {
    const readme = fs.readFileSync(path.join(bundle, "README.md"), "utf8");
    check(readme.includes("shared-account-uat") && readme.includes("DEFINER bawaan")
      && !readme.includes("__RELEASE_ID__"),
    "The UAT README describes own-account migration and contains the actual release ID");
    check(["tools/maintenance/check-uat-audit.php",
      "deploy/hosting-self-service/preflight-hosting-uat.sql",
      "deploy/hosting-self-service/maintenance-gateway.php"].every((relative) =>
      manifest.files.some((file) => file.area === "private" && file.relative === relative)),
    "Read-only UAT preflight, audit checker and maintenance gateway remain private payload files");
    const updateScript = fs.readFileSync(path.join(bundle, "update-existing-uat.sh"), "utf8");
    check(hash(path.join(bundle, "update-existing-uat.sh")) === manifest.updateScriptSha256
      && updateScript.includes(manifest.releaseId) && !updateScript.includes("__RELEASE_ID__")
      && !updateScript.includes("\r\n"),
    "The optional existing-UAT updater has a verified checksum, actual release ID and Linux line endings");
  }
  const requiredPrivateFiles = [
    "bin/cron/audit-chain-verify.php", "bin/cron/notification-retry.php",
    "bin/system-parameters.php", "config/system-parameters.json",
    "src/Domain/Accounts/Services/StaffProfileService.php", "src/Domain/Settings/SystemParameterService.php",
    "database/migrations/0003_customer_deletion_request.sql",
    "database/migrations/0004_stock_balance_guards.sql", "database/migrations/0005_audit_hash_v2.sql",
    "database/schema/rylva-staging-structure.sql", "config/audit-privileges.example.json",
    "tools/maintenance/prepare-audit-privileges.php", "tools/maintenance/check-audit-privileges.php",
    "docs/runbook/audit-hardening-preflight.sql", "docs/runbook/stock-guards-preflight.sql"
  ];
  check(requiredPrivateFiles.every((relative) => manifest.files.some((file) =>
    file.area === "private" && file.relative === relative)
    && fs.existsSync(path.join(bundle, "payload/private", relative))),
  "The audit migrations, preflights, both cron jobs and privilege tools are bundled outside the public directory");
  const publicRoot = (account) => path.join(account, manifest.domain);
  const write = (file, content) =>
  {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, content);
  };
  const account = (name) =>
  {
    const directory = path.join(fixture, name);
    write(path.join(publicRoot(directory), "index.php"), '<?php echo "old-release-fixture";');
    write(path.join(publicRoot(directory), "assets/css/storefront/customer-auth.css"), "old-css-fixture");
    write(path.join(publicRoot(directory), ".well-known/keep.txt"), "keep-acme");
    write(path.join(publicRoot(directory), "uploads/keep.txt"), "keep-upload");
    write(path.join(directory, "other.example/keep.txt"), "keep-other-domain");
    return directory;
  };
  const install = (...installerArguments) => spawnSync(PHP, [installer, ...installerArguments],
  { cwd: bundle, windowsHide: true, encoding: "utf8", timeout: 120000 });
  const stableAccount = account("normal");
  const oldGateway = hash(path.join(publicRoot(stableAccount), "index.php"));
  let result = install(stableAccount);
  check(result.status === 0, "The terminal installer deploys to an isolated account with the existing folder layout");
  const installedRoot = path.join(stableAccount, "_rylva_green_private/releases", manifest.releaseId);
  check(hash(path.join(installedRoot, "config/.env")) === hash(path.join(bundle, "payload/private/config/.env")),
    "Private configuration is copied intact outside the public directory");
  check(hash(path.join(publicRoot(stableAccount), "index.php")) === hash(path.join(bundle, "payload/public/index.php")),
    "The activated gateway points to the packaged immutable release");
  check(fs.existsSync(path.join(installedRoot, "vendor/autoload.php")), "Composer dependencies are included in the installed release");
  check(fs.readFileSync(path.join(publicRoot(stableAccount), ".well-known/keep.txt"), "utf8") === "keep-acme"
    && fs.readFileSync(path.join(publicRoot(stableAccount), "uploads/keep.txt"), "utf8") === "keep-upload"
    && fs.readFileSync(path.join(stableAccount, "other.example/keep.txt"), "utf8") === "keep-other-domain",
  "Existing uploads, certificate challenges and another domain remain unchanged");
  check(install(stableAccount).status !== 0, "Reinstalling the same release cannot overwrite its immutable files or backup");
  const deferredAccount = account("deferred-activation");
  const deferredGateway = hash(path.join(publicRoot(deferredAccount), "index.php"));
  result = install("--defer-activation", deferredAccount);
  check(result.status === 0 && result.stdout.includes("GATEWAY_ACTIVATION=DEFERRED")
    && hash(path.join(publicRoot(deferredAccount), "index.php")) === deferredGateway,
  "Deferred installation leaves the current gateway in place until private state has been verified");
  check(install("--rollback", deferredAccount).status === 0
    && hash(path.join(publicRoot(deferredAccount), "index.php")) === deferredGateway,
  "A deferred installation supports the same guarded public rollback");

  let server;
  try
  {
    const port = await freePort();
    const origin = "http://127.0.0.1:" + port;
    server = spawn(PHP, ["-d", "display_errors=0", "-S", "127.0.0.1:" + port, "-t", publicRoot(stableAccount)],
    { cwd: ROOT, windowsHide: true, stdio: ["ignore", "ignore", "ignore"] });
    let ready = false;
    for (let attempt = 0; attempt < 40; attempt++)
    {
      try
      {
        ready = (await fetch(origin + "/index.php", { signal: AbortSignal.timeout(1000) })).status === 401;
        if (ready)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    check(ready, "The installed PHP 8.2 gateway starts and requires reviewer authentication");
    const credentials = JSON.parse(fs.readFileSync(path.join(ROOT, "config/staging-review.local.json")));
    const authorization = "Basic " + Buffer.from(credentials.user + ":" + credentials.password).toString("base64");
    for (const name of ["public/home", "auth/customer-register", "public/privacy-policy", "staff/staff-profile",
      "staff/products", "superadmin/system-parameters"])
    {
      const url = new URL("/index.php", origin);
      url.searchParams.set("route", "/pages/" + name + ".html");
      const response = await fetch(url, { headers: { Authorization: authorization } });
      const html = await response.text();
      check(response.status === 200 && html.includes('data-backend-enabled="true"')
        && html.includes('<base href="/index.php?route=') && !/Fatal error:|DB_PASSWORD=/.test(html),
      "Installed query routing serves " + name + " with backend mode and protected configuration");
    }
    const asset = await fetch(origin + "/assets/js/shared/backend-client.js");
    check(asset.status === 200 && Boolean(await asset.text()), "First-party static assets resolve from the actual document root");
    const guideUrl = new URL("/index.php", origin);
    guideUrl.searchParams.set("route", "/pages/public/care-guide-detail.html");
    guideUrl.searchParams.set("guide", "peace-lily");
    guideUrl.searchParams.set("utm_source", "local-metadata-fixture");
    const guideResponse = await fetch(guideUrl, { headers: { Authorization: authorization } });
    const guideHtml = await guideResponse.text();
    const canonical = guideHtml.match(/<link rel="canonical" href="([^"]+)"/)[1].replaceAll("&amp;", "&");
    const canonicalUrl = new URL(canonical);
    check(guideResponse.status === 200 && guideHtml.includes('property="og:title" content="Perawatan Peace Lily | RylVa Green"')
      && canonicalUrl.searchParams.getAll("route").length === 1
      && canonicalUrl.searchParams.get("route") === "/pages/public/care-guide-detail.html"
      && canonicalUrl.searchParams.get("guide") === "peace-lily" && !canonicalUrl.searchParams.has("utm_source"),
    "Raw installed guide HTML provides share metadata and a clean canonical without database data");
    check(guideResponse.headers.get("x-robots-tag").includes("noindex"),
      "Staging review remains non-indexable even when public-page metadata is SEO ready");
    const shareImage = await fetch(origin + "/assets/images/social/rylva-green-share.png");
    const shareBytes = Buffer.from(await shareImage.arrayBuffer());
    check(shareImage.status === 200 && shareBytes.readUInt32BE(16) === 1200 && shareBytes.readUInt32BE(20) === 630,
      "The installed social preview image is available at its declared size");
    if (manifest.deploymentProfile === "shared-account-uat")
    {
      const liveGateway = path.join(publicRoot(stableAccount), "index.php");
      const originalGateway = fs.readFileSync(liveGateway);
      try
      {
        fs.copyFileSync(path.join(bundle, "payload/private/deploy/hosting-self-service/maintenance-gateway.php"), liveGateway);
        const maintenancePage = await fetch(origin + "/index.php?route=/pages/public/home.html");
        const maintenanceApi = await fetch(origin + "/index.php?route=/api/staff/accounts",
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: "{}"
        });
        check(maintenancePage.status === 503 && maintenanceApi.status === 503
          && maintenanceApi.headers.get("retry-after") === "600"
          && !(await maintenanceApi.text()).includes("DB_PASSWORD"),
        "The maintenance gateway blocks page and API writes with HTTP 503 before app boot");
        const maintenanceHead = await fetch(origin + "/index.php?route=/auth/config", { method: "HEAD" });
        check(maintenanceHead.status === 503 && (await maintenanceHead.text()) === "",
          "Maintenance HEAD requests return HTTP 503 without a body");
      }
      finally
      {
        fs.writeFileSync(liveGateway, originalGateway);
      }
    }
  }
  finally
  {
    if (server && server.exitCode === null)
    {
      const stopped = new Promise(resolve => server.once("exit", resolve));
      server.kill();
      await stopped;
    }
  }
  result = install("--rollback", stableAccount);
  check(result.status === 0 && hash(path.join(publicRoot(stableAccount), "index.php")) === oldGateway,
    "Manual rollback restores the previous gateway and public files");
  check(fs.readFileSync(path.join(publicRoot(stableAccount), "assets/css/storefront/customer-auth.css"), "utf8") === "old-css-fixture"
    && !fs.existsSync(path.join(publicRoot(stableAccount), "assets/js/shared/backend-client.js")),
  "Rollback removes only newly installed files while restoring existing asset contents");
  check(install("--rollback", stableAccount).status === 0, "Repeating rollback preserves the already restored state");

  const failureAccount = account("failed-activation");
  const collision = path.join(publicRoot(failureAccount), "index.php.rylva-" + manifest.releaseId);
  write(collision, "preserve-preexisting-temporary-file");
  result = install(failureAccount);
  check(result.status !== 0 && hash(path.join(publicRoot(failureAccount), "index.php")) === oldGateway
    && fs.readFileSync(path.join(publicRoot(failureAccount), "assets/css/storefront/customer-auth.css"), "utf8") === "old-css-fixture"
    && !fs.existsSync(path.join(publicRoot(failureAccount), "assets/js/shared/backend-client.js")),
  "A failure at final gateway activation automatically restores the old public release");
  check(fs.readFileSync(collision, "utf8") === "preserve-preexisting-temporary-file",
    "An unrelated temporary file is never overwritten or removed");

  const corruptAccount = account("corrupt-payload");
  const payloadGateway = path.join(bundle, "payload/public/index.php");
  const originalGateway = fs.readFileSync(payloadGateway);
  fs.appendFileSync(payloadGateway, "\ncorrupt-fixture");
  result = install(corruptAccount);
  check(result.status !== 0 && hash(path.join(publicRoot(corruptAccount), "index.php")) === oldGateway
    && !fs.existsSync(path.join(corruptAccount, "_rylva_green_private")),
  "A corrupt payload is rejected before any target files are written");
  fs.writeFileSync(payloadGateway, originalGateway);
  const wrongRoot = path.join(fixture, "wrong-root");
  fs.mkdirSync(wrongRoot);
  check(install(wrongRoot).status !== 0 && fs.readdirSync(wrongRoot).length === 0,
    "An incorrect account root is rejected without creating application directories");
  const unsafeBundle = path.join(publicRoot(corruptAccount), "accidental-upload");
  write(path.join(unsafeBundle, "install.php"), fs.readFileSync(installer));
  write(path.join(unsafeBundle, "manifest.json"), fs.readFileSync(path.join(bundle, "manifest.json")));
  result = spawnSync(PHP, [path.join(unsafeBundle, "install.php"), corruptAccount],
  { cwd: ROOT, windowsHide: true, encoding: "utf8" });
  check(result.status !== 0 && hash(path.join(publicRoot(corruptAccount), "index.php")) === oldGateway,
    "A package extracted inside the public domain is refused");

  const conflictAccount = account("rollback-conflict");
  check(install(conflictAccount).status === 0, "A separate account can install the same distributable without shared state");
  const editedAsset = path.join(publicRoot(conflictAccount), "assets/css/storefront/customer-auth.css");
  fs.writeFileSync(editedAsset, "later-owner-edit");
  result = install("--rollback", conflictAccount);
  check(result.status !== 0 && fs.readFileSync(editedAsset, "utf8") === "later-owner-edit"
    && hash(path.join(publicRoot(conflictAccount), "index.php")) === hash(payloadGateway),
  "Rollback detects later owner edits and refuses to overwrite them or partially restore the site");

  const output = path.join(ROOT, "storage/reports/staging/manual/tests.json");
  const report = { passed: true, checkedAt: new Date().toISOString(), releaseId: manifest.releaseId,
    archiveSha256: packageReport.sha256, count: checks.length, checks,
    isolatedFilesystem: true, databaseQueries: 0, remoteOperations: 0, messagesSent: 0 };
  fs.writeFileSync(output, JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ passed: true, count: checks.length, releaseId: manifest.releaseId }));
}

verify().catch(error =>
{
  console.error(error.message);
  process.exitCode = 1;
});
