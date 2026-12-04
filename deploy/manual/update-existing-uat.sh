#!/usr/bin/env bash
set -euo pipefail
umask 077

if [ "$#" -ne 2 ]; then
  printf '%s\n' 'Pemakaian: bash update-existing-uat.sh /folder/induk-domain ID_RILIS_LAMA' >&2
  exit 1
fi

phpBinary="${RYLVA_PHP_BIN:-/usr/bin/php}"
scriptRoot="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)"
accountRoot="$(realpath -- "$1")"
oldReleaseId="$2"
newReleaseId='__RELEASE_ID__'
releasePattern='^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$'
if [[ ! "$oldReleaseId" =~ $releasePattern || ! "$newReleaseId" =~ $releasePattern ]]; then
  printf '%s\n' 'Identitas rilis tidak valid. Gunakan script dari ZIP yang sudah dibangun.' >&2
  exit 1
fi

publicRoot="$accountRoot/rylvagreen.biz.id"
privateRoot="$accountRoot/_rylva_green_private"
oldReleaseRoot="$privateRoot/releases/$oldReleaseId"
newReleaseRoot="$privateRoot/releases/$newReleaseId"
oldAnchor="$oldReleaseRoot/storage/audit/chain-anchor.json"
oldOwners="$oldReleaseRoot/config/staff-bootstrap.local.json"
maintenanceSource="$scriptRoot/payload/private/deploy/hosting-self-service/maintenance-gateway.php"
backupRoot="$privateRoot/ui-update-backups/$newReleaseId"
temporaryGateway="$publicRoot/index.php.ui-maintenance-$newReleaseId"
maintenanceEntered=0

"$phpBinary" -r '
$root = $argv[1];
$manifest = json_decode(file_get_contents($root . "/manifest.json"), true, 64, JSON_THROW_ON_ERROR);
if (($manifest["deploymentProfile"] ?? "") !== "shared-account-uat"
  || !hash_equals($manifest["updateScriptSha256"] ?? "", hash_file("sha256", $root . "/update-existing-uat.sh")))
{
  fwrite(STDERR, "Checksum/profil pembaruan tidak cocok.\n");
  exit(1);
}
' "$scriptRoot"

if [ ! -d "$publicRoot" ] || [ ! -d "$oldReleaseRoot" ] || [ ! -f "$oldAnchor" ] \
  || [ -e "$newReleaseRoot" ] || [ -e "$backupRoot" ] || [ -e "$temporaryGateway" ]; then
  printf '%s\n' 'Folder/rilis/jangkar tidak cocok atau ID pembaruan sudah dipakai. Belum ada aktivasi.' >&2
  exit 1
fi
if ! grep -Fq -- "/releases/$oldReleaseId" "$publicRoot/index.php"; then
  printf '%s\n' 'Gateway aktif tidak menunjuk rilis lama yang disebutkan. Pembaruan dihentikan.' >&2
  exit 1
fi
if ! cmp -s "$oldReleaseRoot/config/.env" "$scriptRoot/payload/private/config/.env"; then
  printf '%s\n' 'Konfigurasi lama dan paket berbeda. Tinjau sebelum pembaruan rilis; nilainya tidak dicetak.' >&2
  exit 1
fi
if [ -L "$oldOwners" ] || { [ -e "$oldOwners" ] && [ ! -f "$oldOwners" ]; }; then
  printf '%s\n' 'Konfigurasi pemegang harus file privat biasa. Belum ada aktivasi.' >&2
  exit 1
fi
for migrationRoot in "$oldReleaseRoot" "$scriptRoot/payload/private"; do
  for migration in "$migrationRoot"/database/migrations/*.sql; do
    migrationName="$(basename -- "$migration")"
    if ! cmp -s "$oldReleaseRoot/database/migrations/$migrationName" \
      "$scriptRoot/payload/private/database/migrations/$migrationName"; then
      printf '%s\n' 'Daftar/isi migrasi berbeda. Script ini hanya untuk pembaruan tanpa migrasi.' >&2
      exit 1
    fi
  done
done

if command -v crontab >/dev/null 2>&1; then
  cronReadStatus=0
  currentCron="$(LC_ALL=C crontab -l 2>&1)" || cronReadStatus=$?
  if [ "$cronReadStatus" -ne 0 ] && [ "$currentCron" != "no crontab for $(id -un)" ]; then
    printf '%s\n' 'Jadwal cron tidak dapat diperiksa. Belum ada aktivasi.' >&2
    exit 1
  fi
  if printf '%s\n' "$currentCron" | awk -v privateRoot="$privateRoot" '
    /^[[:space:]]*#/ { next }
    index($0, privateRoot "/releases/") && /bin\/cron\/(notification-retry|audit-chain-verify)\.php/ { active = 1 }
    END { exit !active }
  '; then
    printf '%s\n' 'Cron aplikasi masih aktif. Jeda job email/audit melalui crontab -e sebelum mengganti rilis.' >&2
    exit 1
  fi
fi

RYLVA_ENV_FILE="$oldReleaseRoot/config/.env" \
  "$phpBinary" "$oldReleaseRoot/bin/cron/audit-chain-verify.php"
RYLVA_ENV_FILE="$scriptRoot/payload/private/config/.env" \
  "$phpBinary" "$scriptRoot/payload/private/tools/maintenance/check-uat-audit.php" --anchor="$oldAnchor"
RYLVA_ENV_FILE="$oldReleaseRoot/config/.env" \
  "$phpBinary" "$scriptRoot/payload/private/bin/system-parameters.php" --check
printf '%s\n' 'PARAMETERS_PREFLIGHT=OK'

mkdir -p -- "$backupRoot"
cp -p -- "$publicRoot/index.php" "$backupRoot/index-before-update.php"
cp -p -- "$oldAnchor" "$backupRoot/chain-anchor-before-update.json"
if [ -f "$oldOwners" ]; then
  cp -p -- "$oldOwners" "$backupRoot/staff-bootstrap-before-update.json"
fi

keepMaintenanceOnFailure()
{
  exitStatus="$?"
  trap - EXIT
  if [ "$exitStatus" -ne 0 ] && [ "$maintenanceEntered" -eq 1 ]; then
    if cmp -s "$publicRoot/index.php" "$maintenanceSource" \
      || cmp -s "$publicRoot/index.php" "$scriptRoot/payload/public/index.php"; then
      if cp -- "$maintenanceSource" "$temporaryGateway" \
        && chmod 0644 "$temporaryGateway" \
        && mv -f -- "$temporaryGateway" "$publicRoot/index.php"; then
        printf '%s\n' 'MAINTENANCE=KEPT; pembaruan gagal, simpan output dan jangan ulang installer.' >&2
      else
        printf '%s\n' 'Pembaruan gagal; gateway maintenance perlu diperiksa pemilik.' >&2
      fi
    else
      printf '%s\n' 'Gateway berubah di luar script; tidak ditimpa. Simpan output untuk diperiksa.' >&2
    fi
  fi
  exit "$exitStatus"
}
trap keepMaintenanceOnFailure EXIT

cp -- "$maintenanceSource" "$temporaryGateway"
chmod 0644 "$temporaryGateway"
mv -f -- "$temporaryGateway" "$publicRoot/index.php"
maintenanceEntered=1
maintenanceReady=0
for attempt in 1 2 3 4 5 6 7 8 9 10; do
  status="$(curl --silent --output /dev/null --connect-timeout 3 --max-time 5 \
    --write-out '%{http_code}' 'https://rylvagreen.biz.id/index.php?route=/pages/public/home.html' || true)"
  if [ "$status" = '503' ]; then
    maintenanceReady=1
    break
  fi
  sleep 1
done
if [ "$maintenanceReady" -ne 1 ]; then
  printf '%s\n' 'HTTP 503 belum terkonfirmasi. Installer belum dijalankan.' >&2
  exit 1
fi
printf '%s\n' 'MAINTENANCE=OK'

RYLVA_ENV_FILE="$oldReleaseRoot/config/.env" \
  "$phpBinary" "$scriptRoot/payload/private/bin/system-parameters.php" --check
"$phpBinary" "$scriptRoot/install.php" --defer-activation "$accountRoot"
if [ -f "$oldOwners" ]; then
  newOwners="$newReleaseRoot/config/staff-bootstrap.local.json"
  if [ -e "$newOwners" ] || [ -L "$newOwners" ]; then
    printf '%s\n' 'Konfigurasi pemegang tujuan sudah ada; tidak ditimpa.' >&2
    exit 1
  fi
  cp -p -- "$oldOwners" "$newOwners"
  printf '%s\n' 'OWNER_CONFIG_PRESERVED=OK'
fi
mkdir -p -- "$newReleaseRoot/storage/audit"
if [ -e "$newReleaseRoot/storage/audit/chain-anchor.json" ]; then
  printf '%s\n' 'Jangkar tujuan sudah ada; tidak ditimpa atau diinisialisasi ulang.' >&2
  exit 1
fi
cp -p -- "$oldAnchor" "$newReleaseRoot/storage/audit/chain-anchor.json"
RYLVA_ENV_FILE="$newReleaseRoot/config/.env" \
  "$phpBinary" "$newReleaseRoot/bin/cron/audit-chain-verify.php"
RYLVA_ENV_FILE="$newReleaseRoot/config/.env" \
  "$phpBinary" "$newReleaseRoot/bin/system-parameters.php" --check
if ! cmp -s "$publicRoot/index.php" "$maintenanceSource"; then
  printf '%s\n' 'Gateway berubah di luar script. Aktivasi dibatalkan; simpan output untuk diperiksa.' >&2
  exit 1
fi
cp -- "$scriptRoot/payload/public/index.php" "$temporaryGateway"
chmod 0644 "$temporaryGateway"
mv -f -- "$temporaryGateway" "$publicRoot/index.php"
printf '%s\n' 'ANCHOR_PRESERVED=OK' 'PARAMETERS_POSTFLIGHT=OK' 'UPDATE_UAT=OK'
