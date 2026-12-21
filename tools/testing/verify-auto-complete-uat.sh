#!/usr/bin/env bash
set -Eeuo pipefail

[[ "$#" == 2 ]] || {
  printf 'Gunakan bash verify-auto-complete-uat.sh NOMOR_DENGAN_KOMPLAIN NOMOR_TANPA_KOMPLAIN\n' >&2
  exit 2
}

packageRoot="$(cd -- "$(dirname -- "$0")" && pwd -P)"
accountRoot="$(realpath -- /home/berryl/public_html)"
privateRoot="$accountRoot/_rylva_green_uat"
gateway="$accountRoot/uat.rylvagreen.biz.id/index.php"
reference="$(grep -oE '/_rylva_green_uat/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}' "$gateway" | sort -u)"
[[ "$reference" =~ ^/_rylva_green_uat/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$ ]]
releaseRoot="$accountRoot$reference"
[[ -d "$releaseRoot" && "$(realpath -- "$releaseRoot")" == "$releaseRoot" ]]
[[ "$packageRoot" == "$privateRoot/"* ]]
exec "${PHP_BIN:-/usr/bin/php}" "$packageRoot/verify-auto-complete-uat.php" "$releaseRoot" "$@"
