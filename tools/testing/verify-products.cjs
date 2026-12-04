"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { runPhp } = require("./catalog-test-runtime.cjs");
const root = path.resolve(__dirname, "../..");
const engine = process.argv.includes("mariadb") ? "mariadb" : "mysql";
try
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [engine]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
  const result = JSON.parse(runPhp("tests/integration/products.php", [], { RYLVA_AUTH_FIXTURE_FILE: fixtureFile }));
  const output = path.join(root, "storage/reports/foundation/products");
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(output, engine + ".json"), JSON.stringify({ ...result, engine }, null, 2));
  console.log(JSON.stringify({ passed: result.passed, engine, count: result.count }));
}
catch (error)
{
  console.error(error.message);
  process.exitCode = 1;
}
