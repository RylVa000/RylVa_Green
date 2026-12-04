"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { runPhp } = require("./catalog-test-runtime.cjs");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
let fixtureDirectory;
try
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  fixtureDirectory = path.dirname(fixtureFile);
  runPhp("tests/integration/products.php", ["--seed"], environment);
  const result = JSON.parse(runPhp("tests/integration/public-catalog.php", [], environment));
  const directory = path.resolve(__dirname, "../../storage/reports/foundation/public-catalog");
  fs.mkdirSync(directory, { recursive: true });
  fs.writeFileSync(path.join(directory, engine + ".json"), JSON.stringify({ ...result, engine }, null, 2));
  console.log(JSON.stringify({ passed: result.passed, engine, count: result.count }));
}
catch (error)
{
  const failureFile = fixtureDirectory && path.join(fixtureDirectory, "public-catalog-failure.json");
  if (failureFile && fs.existsSync(failureFile))
  {
    console.error(fs.readFileSync(failureFile, "utf8"));
  }
  console.error(error.message);
  process.exitCode = 1;
}
