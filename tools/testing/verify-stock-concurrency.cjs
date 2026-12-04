"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawn } = require("node:child_process");
const { runPhp } = require("./verify-auth-http.cjs");

const ROOT = path.resolve(__dirname, "../..");
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const ENGINE = process.argv[2] || "mysql";
const SCRIPT = "tests/integration/stock-concurrency.php";
if (!["mysql", "mariadb"].includes(ENGINE))
{
  throw new Error("Choose an isolated MySQL or MariaDB fixture.");
}

// Every worker is a separate PHP process with its own database connection, so InnoDB row locks really race.
function worker(args, environment)
{
  return new Promise((resolve) =>
  {
    const child = spawn(PHP, ["-d", "display_errors=0", "-d", "log_errors=1", SCRIPT, ...args],
    {
      cwd: ROOT,
      env: { ...process.env, ...environment },
      windowsHide: true,
      stdio: ["ignore", "pipe", "ignore"]
    });
    let output = "";
    child.stdout.on("data", (data) =>
    {
      output += data.toString();
    });
    child.on("close", (code) =>
    {
      try
      {
        resolve(JSON.parse(output.trim().split("\n").pop()));
      }
      catch
      {
        resolve({ outcome: "CRASH_" + code });
      }
    });
  });
}

const tally = (results) => results.reduce((counts, result) =>
{
  counts[result.outcome] = (counts[result.outcome] || 0) + 1;
  return counts;
}, {});

async function verify()
{
  runPhp("tools/maintenance/build-hosting-schema.php");
  runPhp("tools/testing/verify-hosting-schema.php", [ENGINE]);
  const { fixtureFile } = JSON.parse(runPhp("tools/testing/prepare-auth-fixture.php", [ENGINE]));
  const environment = { RYLVA_AUTH_FIXTURE_FILE: fixtureFile };
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const ids = JSON.parse(runPhp(SCRIPT, ["setup"], environment));
  const many = (count) => Array.from({ length: count }, (_, index) => index + 1);
  const lastUnits = tally(await Promise.all(many(16).map((number) =>
    worker(["sell", ids.last, ids.l1, number], environment))));
  check(lastUnits.APPLIED === 5 && lastUnits.INSUFFICIENT_STOCK === 11 && Object.keys(lastUnits).length === 2,
    "Sixteen simultaneous sales of a five-unit stock produce exactly five sales and eleven refusals: " + JSON.stringify(lastUnits));
  const receipts = tally(await Promise.all(many(12).map((number) =>
    worker(["receive", ids.receive, ids.l2, number], environment))));
  check(receipts.APPLIED === 12 && Object.keys(receipts).length === 1,
    "Twelve simultaneous receipts into a location without a balance row all succeed: " + JSON.stringify(receipts));
  const replays = tally(await Promise.all(many(8).map(() => worker(["replay", ids.replay, ids.l1], environment))));
  check(replays.APPLIED === 1 && replays.REPLAYED === 7 && Object.keys(replays).length === 2,
    "Eight simultaneous requests with one idempotency key apply once and replay seven times: " + JSON.stringify(replays));
  const mixed = await Promise.all([
    ...many(10).map((number) => worker(["sell", ids.mixed, ids.l1, number], environment)),
    ...many(10).map((number) => worker(["receive", ids.mixed, ids.l1, number], environment))
  ]);
  const mixedOutcomes = tally(mixed);
  const sold = mixedOutcomes.APPLIED === undefined ? 0 : mixed.filter((entry, index) => index < 10 && entry.outcome === "APPLIED").length;
  const received = mixed.filter((entry, index) => index >= 10 && entry.outcome === "APPLIED").length;
  check(received === 10 && Object.keys(mixedOutcomes).every((outcome) => ["APPLIED", "INSUFFICIENT_STOCK"].includes(outcome)),
    "Simultaneous sales and receipts on one product only ever succeed or report insufficient stock: " + JSON.stringify(mixedOutcomes));
  const final = JSON.parse(runPhp(SCRIPT, ["verify", JSON.stringify(ids)], environment));
  check(final.lastBalance === 0 && final.lastCounter === 0 && final.lastLedger === 6,
    "The last-unit product ends at zero with five sales and its receipt in the ledger");
  check(final.receiveRows === 1 && final.receiveBalance === 12 && final.receiveCounter === 12 && final.receiveLedger === 12,
    "Concurrent receipts for a NULL variant created exactly one balance row holding all twelve units");
  check(final.replayBalance === 1 && final.replayLedger === 1, "The replayed idempotency key left one unit and one ledger entry");
  check(final.mixedBalance === 10 + received - sold && final.mixedCounter === final.mixedBalance && final.mixedBalance >= 0,
    "The mixed product balance equals its starting stock plus receipts minus successful sales and never goes negative");
  check(Array.isArray(final.integrity) && final.integrity.length === 0,
    "Counters, location balances and the ledger agree for every product after the races");
  const report = { passed: true, count: checks.length, engine: ENGINE, checks, realEmailSent: false,
    productionDatabaseTouched: false };
  const reportDirectory = path.join(ROOT, "storage/reports/foundation");
  fs.mkdirSync(reportDirectory, { recursive: true });
  fs.writeFileSync(path.join(reportDirectory, "stock-concurrency-" + ENGINE + ".json"), JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ passed: true, count: checks.length, engine: ENGINE }));
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
