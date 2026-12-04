"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { runPhp } = require("./verify-auth-http.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
let fixtureFile;

try
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  ({ fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine])));
  const report = JSON.parse(runPhp("tests/integration/staff-profile.php", [], { RYLVA_AUTH_FIXTURE_FILE: fixtureFile }));
  const output = path.join(root, "storage/reports/foundation/staff-profile");
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(output, engine + ".json"), JSON.stringify({ ...report, engine }, null, 2));
  console.log(JSON.stringify({ passed: report.passed, engine, count: report.count }));
}
catch (error)
{
  const failure = fixtureFile && path.join(path.dirname(fixtureFile), "staff-profile-failure.json");
  if (failure && fs.existsSync(failure))
  {
    console.error(fs.readFileSync(failure, "utf8"));
  }
  console.error(error.message);
  process.exitCode = 1;
}
