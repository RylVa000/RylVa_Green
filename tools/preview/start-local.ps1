$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$projectDirectory = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$databaseScript = Join-Path $projectDirectory 'tools/testing/start-foundation-mariadb.ps1'
$serverScript = Join-Path $PSScriptRoot 'start-local.cjs'

if (!(Get-Command node -ErrorAction SilentlyContinue))
{
  throw 'Node.js belum tersedia di PATH.'
}

Push-Location -LiteralPath $projectDirectory
try
{
  & $databaseScript
  & node $serverScript
  if ($LASTEXITCODE -ne 0)
  {
    throw 'Server lokal belum lengkap. Periksa pesan di atas; database tidak dibuat ulang.'
  }
}
finally
{
  Pop-Location
}
