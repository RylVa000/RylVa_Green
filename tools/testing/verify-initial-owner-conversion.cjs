"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp, freePort } = require("./verify-auth-http.cjs");
const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe")
  : "php");
const engine = process.argv[2] || "mariadb";
if (!["mysql", "mariadb"].includes(engine))
{
  throw new Error("Choose an isolated MySQL or MariaDB fixture.");
}
async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const summary = JSON.parse(runPhp("tests/integration/initial-owner-conversion.php", [],
    { RYLVA_AUTH_FIXTURE_FILE: fixtureFile }));
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const server = spawn(PHP, ["-d", "display_errors=0", "-S", new URL(baseUrl).host,
    "-t", path.join(ROOT, "tools/maintenance")], { cwd: ROOT, windowsHide: true, stdio: "ignore" });
  try
  {
    let response;
    for (let attempt = 0; attempt < 40; attempt++)
    {
      try
      {
        response = await fetch(baseUrl + "/convert-initial-staff-owners.php", { signal: AbortSignal.timeout(1000) });
        break;
      }
      catch
      {
        await new Promise((resolve) => setTimeout(resolve, 100));
      }
    }
    assert.equal(response?.status, 404, "The operator tool must refuse web execution before reading configuration");
    assert.equal(await response.text(), "", "A web request must not disclose configuration or tool output");
    const reportPath = path.join(ROOT, "storage/reports/foundation/initial-owner-conversion-" + engine + ".json");
    const report = JSON.parse(fs.readFileSync(reportPath, "utf8"));
    report.checks.push("Web execution returns an empty 404 before configuration is loaded");
    report.count = report.checks.length;
    report.cliOnlyHttpGuardPassed = true;
    fs.writeFileSync(reportPath, JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ ...summary, count: report.count, cliOnlyHttpGuardPassed: true }));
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
