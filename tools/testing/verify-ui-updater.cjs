"use strict";

const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const { spawnSync } = require("node:child_process");

const ROOT = path.resolve(__dirname, "../..");
const BASH = "C:/Program Files/Git/bin/bash.exe";
const PHP = path.join(ROOT, "storage/cache/php-8.2.36/php.exe");
const OLD_ID = "20261127_062701_339ab190";
const NEW_ID = "20261127_235959_abcd1234";
const fixture = fs.mkdtempSync(path.join(ROOT, "storage/cache/ui-updater-test-"));
const template = fs.readFileSync(path.join(ROOT, "deploy/manual/update-existing-uat.sh"), "utf8")
  .replaceAll("\r\n", "\n").replaceAll("__RELEASE_ID__", NEW_ID);
const maintenance = fs.readFileSync(path.join(ROOT, "deploy/hosting-self-service/maintenance-gateway.php"));
const sha256 = (value) => crypto.createHash("sha256").update(value).digest("hex");
const posix = (value) => value.replaceAll("\\", "/").replace(/^([A-Za-z]):/, (_, drive) => "/" + drive.toLowerCase());
const quote = (value) => "'" + value.replaceAll("'", "'\\''") + "'";
const checks = [];

function write(filename, content)
{
  fs.mkdirSync(path.dirname(filename), { recursive: true });
  fs.writeFileSync(filename, content);
}

const modes = ["success", "env-mismatch", "migration-mismatch", "missing-anchor", "foreign-gateway",
  "checksum-mismatch", "old-verify-fail", "payload-check-fail", "http-fail", "installer-fail",
  "new-verify-fail", "owner-edit", "existing-release", "active-cron", "paused-cron",
  "cron-read-fail", "no-crontab", "owner-directory", "owner-conflict",
  "parameter-preflight-fail", "parameter-maintenance-fail", "parameter-postflight-fail", "activation-conflict"];
for (const mode of modes)
{
  const account = path.join(fixture, mode, "account");
  const privateRoot = path.join(account, "_rylva_green_private");
  const oldRoot = path.join(privateRoot, "releases", OLD_ID);
  const newRoot = path.join(privateRoot, "releases", NEW_ID);
  const bundle = path.join(privateRoot, "package");
  const publicRoot = path.join(account, "rylvagreen.biz.id");
  const bin = path.join(fixture, mode, "bin");
  const log = path.join(fixture, mode, "calls.txt");
  const oldGateway = '<?php $release = "/releases/' + OLD_ID + '";';
  const newGateway = '<?php $release = "/releases/' + NEW_ID + '";';
  const anchor = JSON.stringify({ id: 7, hash: "a".repeat(64), verifiedAt: "2026-11-27T00:00:00Z" });
  write(path.join(publicRoot, "index.php"), mode === "foreign-gateway" ? "owner-other-release" : oldGateway);
  write(path.join(oldRoot, "config/.env"), 'APP_ENV="staging"\nDB_NAME="synthetic_fixture"\n');
  const ownerSource = '{"owners":[{"name":"Synthetic one","email":"one@example.test"},{"name":"Synthetic two","email":"two@example.test"}]}';
  if (mode === "owner-directory")
  {
    fs.mkdirSync(path.join(oldRoot, "config/staff-bootstrap.local.json"));
  }
  else if (mode !== "no-crontab")
  {
    write(path.join(oldRoot, "config/staff-bootstrap.local.json"), ownerSource);
  }
  write(path.join(bundle, "payload/private/config/.env"), mode === "env-mismatch"
    ? 'APP_ENV="staging"\nDB_NAME="other_fixture"\n' : fs.readFileSync(path.join(oldRoot, "config/.env")));
  write(path.join(oldRoot, "database/migrations/0003.sql"), "ALTER TABLE synthetic_fixture ADD example INT;\n");
  write(path.join(bundle, "payload/private/database/migrations/0003.sql"), mode === "migration-mismatch"
    ? "ALTER TABLE synthetic_fixture ADD different INT;\n" : fs.readFileSync(path.join(oldRoot, "database/migrations/0003.sql")));
  if (mode !== "missing-anchor")
  {
    write(path.join(oldRoot, "storage/audit/chain-anchor.json"), anchor);
  }
  if (mode === "existing-release")
  {
    write(path.join(newRoot, "keep.txt"), "keep-existing-release");
  }
  write(path.join(bundle, "payload/public/index.php"), newGateway);
  write(path.join(bundle, "payload/private/deploy/hosting-self-service/maintenance-gateway.php"), maintenance);
  write(path.join(bundle, "update-existing-uat.sh"), template);
  write(path.join(bundle, "manifest.json"), JSON.stringify(
  {
    deploymentProfile: "shared-account-uat",
    updateScriptSha256: mode === "checksum-mismatch" ? "0".repeat(64) : sha256(template)
  }));
  write(path.join(bin, "curl"), "#!/usr/bin/env bash\nprintf 'curl\\n' >> \"$TEST_LOG\"\n"
    + "if [ \"$TEST_MODE\" = 'http-fail' ]; then printf '401'; else printf '503'; fi\n");
  write(path.join(bin, "sleep"), "#!/usr/bin/env bash\nexit 0\n");
  write(path.join(bin, "crontab"), `#!/usr/bin/env bash
if [ "$TEST_MODE" = 'active-cron' ]; then
  printf '* * * * * php %s/bin/cron/notification-retry.php\\n' "$TEST_OLD_ROOT"
elif [ "$TEST_MODE" = 'paused-cron' ]; then
  printf '# * * * * * php %s/bin/cron/notification-retry.php\\n' "$TEST_OLD_ROOT"
elif [ "$TEST_MODE" = 'cron-read-fail' ]; then
  printf 'Isolated fixture read error\\n' >&2
  exit 1
elif [ "$TEST_MODE" = 'no-crontab' ]; then
  printf 'no crontab for %s\\n' "$(id -un)" >&2
  exit 1
fi
`);
  write(path.join(bin, "php-stub"), `#!/usr/bin/env bash
set -eu
if [ "$1" = '-r' ]; then
  exec "$TEST_NATIVE_PHP" "$@"
fi
printf '%s\\n' "$*" >> "$TEST_LOG"
case "$1" in
  */system-parameters.php)
    parameterCalls=0
    if [ -f "$TEST_PARAMETER_CALLS" ]; then parameterCalls="$(cat "$TEST_PARAMETER_CALLS")"; fi
    parameterCalls=$((parameterCalls + 1))
    printf '%s' "$parameterCalls" > "$TEST_PARAMETER_CALLS"
    if { [ "$TEST_MODE" = 'parameter-preflight-fail' ] && [ "$parameterCalls" = 1 ]; } \\
      || { [ "$TEST_MODE" = 'parameter-maintenance-fail' ] && [ "$parameterCalls" = 2 ]; } \\
      || { [ "$TEST_MODE" = 'parameter-postflight-fail' ] && [ "$parameterCalls" = 3 ]; }; then exit 2; fi
    if [ "$parameterCalls" != 1 ] && [ "$(cat "$TEST_PUBLIC/index.php")" != "$(cat "$TEST_MAINTENANCE")" ]; then exit 95; fi
    if [ "$TEST_MODE" = 'activation-conflict' ] && [ "$parameterCalls" = 3 ]; then
      printf 'owner-concurrent-edit' > "$TEST_PUBLIC/index.php"
    fi
    printf '{"configurationValid":true,"databaseChanges":0}\\n'
    ;;
  */check-uat-audit.php)
    if [ "$TEST_MODE" = 'payload-check-fail' ]; then exit 2; fi
    printf '{"valid":true,"readOnly":true}\\n'
    ;;
  */audit-chain-verify.php)
    if [[ "$1" == *"${NEW_ID}"* ]]; then
      if [ "$TEST_MODE" = 'owner-edit' ]; then
        printf 'owner-concurrent-edit' > "$TEST_PUBLIC/index.php"
        exit 2
      fi
      if [ "$TEST_MODE" = 'new-verify-fail' ]; then exit 2; fi
    elif [ "$TEST_MODE" = 'old-verify-fail' ]; then
      exit 2
    fi
    printf '{"valid":true,"anchor":"used"}\\n'
    ;;
  */install.php)
    if [ "$TEST_MODE" = 'installer-fail' ]; then exit 1; fi
    if [ "$2" != '--defer-activation' ]; then exit 94; fi
    mkdir -p -- "$TEST_NEW_ROOT/config"
    cp -- "$TEST_BUNDLE/payload/private/config/.env" "$TEST_NEW_ROOT/config/.env"
    if [ "$TEST_MODE" = 'owner-conflict' ]; then
      printf 'owner-conflict' > "$TEST_NEW_ROOT/config/staff-bootstrap.local.json"
    fi
    printf 'GATEWAY_ACTIVATION=DEFERRED\\n'
    ;;
  *) exit 90 ;;
esac
`);
  const command = "export PATH=" + quote(posix(bin)) + ':"$PATH"\n'
    + 'test "$(command -v curl)" = ' + quote(posix(path.join(bin, "curl"))) + " || exit 97\n"
    + "exec /usr/bin/bash " + quote(posix(path.join(bundle, "update-existing-uat.sh")))
    + " " + quote(posix(account)) + " " + OLD_ID;
  const env = { ...process.env, RYLVA_PHP_BIN: posix(path.join(bin, "php-stub")),
    TEST_NATIVE_PHP: PHP.replaceAll("\\", "/"), TEST_MODE: mode, TEST_LOG: posix(log),
    TEST_NEW_ROOT: posix(newRoot), TEST_OLD_ROOT: posix(oldRoot), TEST_PUBLIC: posix(publicRoot), TEST_BUNDLE: posix(bundle),
    TEST_PARAMETER_CALLS: posix(path.join(fixture, mode, "parameter-calls.txt")),
    TEST_MAINTENANCE: posix(path.join(bundle, "payload/private/deploy/hosting-self-service/maintenance-gateway.php")) };
  delete env.BASH_ENV;
  const result = spawnSync(BASH, ["--noprofile", "--norc", "-c", command],
  { cwd: ROOT, env, encoding: "utf8", windowsHide: true, timeout: 30000 });
  const currentGateway = fs.readFileSync(path.join(publicRoot, "index.php"), "utf8");
  if (["success", "paused-cron", "no-crontab"].includes(mode))
  {
    assert.equal(result.status, 0, result.stderr);
    assert.ok(result.stdout.includes("UPDATE_UAT=OK") && result.stdout.includes("ANCHOR_PRESERVED=OK"));
    assert.ok(result.stdout.includes("PARAMETERS_PREFLIGHT=OK") && result.stdout.includes("PARAMETERS_POSTFLIGHT=OK"));
    assert.equal(fs.readFileSync(path.join(fixture, mode, "parameter-calls.txt"), "utf8"), "3");
    assert.equal(currentGateway, newGateway);
    assert.equal(fs.readFileSync(path.join(newRoot, "storage/audit/chain-anchor.json"), "utf8"), anchor);
    assert.equal(fs.readFileSync(path.join(privateRoot, "ui-update-backups", NEW_ID, "chain-anchor-before-update.json"), "utf8"), anchor);
    assert.ok(!fs.readFileSync(log, "utf8").includes("--initialize-anchor"));
    if (mode !== "no-crontab")
    {
      assert.equal(fs.readFileSync(path.join(newRoot, "config/staff-bootstrap.local.json"), "utf8"), ownerSource);
      assert.equal(fs.readFileSync(path.join(privateRoot, "ui-update-backups", NEW_ID, "staff-bootstrap-before-update.json"), "utf8"), ownerSource);
      assert.ok(result.stdout.includes("OWNER_CONFIG_PRESERVED=OK"));
    }
  }
  else
  {
    assert.notEqual(result.status, 0, mode + " must stop");
    assert.notEqual(result.status, 97, "The test must use the curl stub");
    if (["http-fail", "installer-fail", "new-verify-fail", "owner-conflict", "parameter-maintenance-fail", "parameter-postflight-fail"].includes(mode))
    {
      assert.deepEqual(fs.readFileSync(path.join(publicRoot, "index.php")), maintenance);
    }
    else if (["owner-edit", "activation-conflict"].includes(mode))
    {
      assert.equal(currentGateway, "owner-concurrent-edit");
    }
    else
    {
      assert.equal(currentGateway, mode === "foreign-gateway" ? "owner-other-release" : oldGateway);
    }
  }
  checks.push(mode);
}
const report = { passed: true, count: checks.length, checks,
  evidence: "Git Bash orchestration; real PHP checksum validation; mocked installer/audit/curl; no network",
  remoteOperations: 0 };
fs.writeFileSync(path.join(ROOT, "storage/reports/staging/manual/ui-updater-tests.json"), JSON.stringify(report, null, 2));
console.log(JSON.stringify(report));
