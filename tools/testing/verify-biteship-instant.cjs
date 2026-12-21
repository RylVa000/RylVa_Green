"use strict";

const { runPhp, environment } = require("./catalog-test-runtime.cjs");
const engine = process.argv[2] || "mysql";
runPhp("tools/maintenance/build-hosting-schema.php");
runPhp("tools/testing/verify-hosting-schema.php", [engine]);
const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine]));
const env = { ...environment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
console.log(runPhp("tests/integration/bouquet-production.php", ["--seed"], env));
console.log(runPhp("tests/integration/biteship-instant.php", [], env));
