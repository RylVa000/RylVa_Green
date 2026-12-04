#!/usr/bin/env bash
set -euo pipefail

if [[ "${1:-}" == "--help" || "${1:-}" == "-h" ]]; then
  printf '%s\n' \
    'Pemakaian: bash ./start-local.sh' \
    'Menyalakan MariaDB lokal, prototipe 4178, dan PHP 4186.' \
    'Login Admin memakai pintu masuk lokal tanpa Cloudflare.'
  exit 0
fi

if [[ $# -ne 0 ]]; then
  printf '%s\n' 'Argumen tidak dikenali. Gunakan bash ./start-local.sh --help.' >&2
  exit 1
fi

projectDirectory="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
startupScript="$projectDirectory/tools/preview/start-local.ps1"

if command -v cygpath >/dev/null 2>&1; then
  startupScript="$(cygpath -w "$startupScript")"
elif command -v wslpath >/dev/null 2>&1; then
  startupScript="$(wslpath -w "$startupScript")"
fi

if ! command -v powershell.exe >/dev/null 2>&1; then
  printf '%s\n' 'Gunakan Git Bash pada Windows, atau WSL dengan powershell.exe tersedia.' >&2
  exit 1
fi

exec powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File "$startupScript"
