"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { runPhp } = require("./verify-auth-http.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";

try
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  const report = JSON.parse(runPhp("tests/integration/system-parameters.php", [], { RYLVA_AUTH_FIXTURE_FILE: fixtureFile }));
  const cliEnvironment = {
    RYLVA_ENV_FILE: path.join(fixture.directory, ".env"), APP_ENV: "testing",
    DB_HOST: "127.0.0.1", DB_PORT: String(fixture.connection.port), DB_NAME: fixture.database,
    DB_USER: fixture.connection.user, DB_PASSWORD: fixture.connection.password || "",
    APP_KEY: fixture.settings.appKey, SESSION_SECRET: fixture.settings.sessionSecret
  };
  const cliChecks = [];
  const preflight = JSON.parse(runPhp("bin/system-parameters.php", ["--check"], cliEnvironment));
  if (!preflight.configurationValid || preflight.parameters !== 46 || preflight.persisted !== 46 || preflight.databaseChanges !== 0)
  {
    throw new Error("The real CLI must read its configured fixture without changing data.");
  }
  cliChecks.push("The CLI loads its private environment and performs a read-only preflight");
  const initialized = JSON.parse(runPhp("bin/system-parameters.php", ["--initialize"], cliEnvironment));
  if (initialized.initializedCount !== 0 || !initialized.existingValuesPreserved)
  {
    throw new Error("The CLI must preserve the existing settings.");
  }
  cliChecks.push("The CLI initializer preserves existing rows");
  let productionRefused = false;
  try
  {
    runPhp("bin/system-parameters.php", ["--initialize"], { ...cliEnvironment, APP_ENV: "production" });
  }
  catch
  {
    productionRefused = true;
  }
  if (!productionRefused)
  {
    throw new Error("The CLI must refuse unreviewed production initialization.");
  }
  cliChecks.push("Production initialization is refused");
  const output = path.join(root, "storage/reports/foundation/system-parameters");
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(output, engine + ".json"), JSON.stringify({ ...report, engine, cliChecks }, null, 2));
  console.log(JSON.stringify({ passed: report.passed, engine, count: report.count, cliCount: cliChecks.length }));
}
catch (error)
{
  console.error(error.message);
  process.exitCode = 1;
}
