"use strict";

const { runPhp } = require("./verify-auth-http.cjs");
const engine = process.argv[2] || "mysql";
if (!["mysql", "mariadb"].includes(engine))
{
  throw new Error("Choose an isolated MySQL or MariaDB fixture.");
}
runPhp("tools/maintenance/build-hosting-schema.php");
runPhp("tools/testing/verify-hosting-schema.php", [engine]);
const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [engine, "--legacy-audit"]));
console.log(runPhp("tests/integration/audit-hardening.php", [], { RYLVA_AUTH_FIXTURE_FILE: fixtureFile }));
