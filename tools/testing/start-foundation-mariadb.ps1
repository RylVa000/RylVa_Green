<#
  Starts (or stops) the isolated MariaDB 11.8.6 test server used by
  "node tools/testing/verify-*.cjs mariadb": 127.0.0.1:13368, user root, empty password.

  The server is only ever bound to the loopback address. The package, the data directory and the
  logs live under storage/cache/mariadb-11.8.6 and are never shared with any real database.

  Usage (Windows PowerShell 5.1 or later):
    powershell -ExecutionPolicy Bypass -File tools\testing\start-foundation-mariadb.ps1
    powershell -ExecutionPolicy Bypass -File tools\testing\start-foundation-mariadb.ps1 -Stop

  Already present files are reused. The archive is downloaded only when the binaries are missing,
  and it is extracted only after its SHA-256 matches the value published by MariaDB.
#>
[CmdletBinding()]
param(
  [switch] $Stop
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$expectedPort = 13368
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path
$cacheRoot = Join-Path $projectRoot 'storage\cache\mariadb-11.8.6'
$packageRoot = Join-Path $cacheRoot 'mariadb-11.8.6-winx64'
$binPath = Join-Path $packageRoot 'bin'
$serverPath = Join-Path $binPath 'mariadbd.exe'
$clientPath = Join-Path $binPath 'mariadb.exe'
$adminToolPath = Join-Path $binPath 'mariadb-admin.exe'
$installDbPath = Join-Path $binPath 'mariadb-install-db.exe'
$archivePath = Join-Path $cacheRoot 'mariadb-11.8.6-winx64.zip'
$archiveUrl = 'https://archive.mariadb.org/mariadb-11.8.6/winx64-packages/mariadb-11.8.6-winx64.zip'
$archiveSha256 = '98cb8429841fc558fbc48e8c979c3b66c88ac506d7505a589e8ac74a039b0b21'
$dataPath = Join-Path $cacheRoot 'data-test'
$configPath = Join-Path $dataPath 'my.ini'
$stdoutPath = Join-Path $dataPath 'server.stdout.log'
$stderrPath = Join-Path $dataPath 'server.stderr.log'
$processPath = Join-Path $cacheRoot 'process.json'

# Windows PowerShell 5.1 prepends a BOM when "-Encoding utf8" is used and MariaDB rejects it in .ini files.
$utf8NoBom = New-Object System.Text.UTF8Encoding $false

function Write-Utf8NoBom
{
  param([string] $path, [string] $content)

  [System.IO.File]::WriteAllText($path, $content, $utf8NoBom)
}

function Remove-Utf8Bom
{
  param([string] $path)

  if (!(Test-Path -LiteralPath $path))
  {
    return
  }
  $bytes = [System.IO.File]::ReadAllBytes($path)
  if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF)
  {
    $rest = if ($bytes.Length -gt 3) { [byte[]] $bytes[3..($bytes.Length - 1)] } else { [byte[]] @() }
    [System.IO.File]::WriteAllBytes($path, $rest)
  }
}

function ConvertTo-ComparablePath
{
  param([string] $path)

  return ($path -replace '\\', '/').TrimEnd('/').ToLowerInvariant()
}

function Test-PortOpen
{
  $client = New-Object System.Net.Sockets.TcpClient
  try
  {
    $pending = $client.BeginConnect('127.0.0.1', $expectedPort, $null, $null)
    if (!$pending.AsyncWaitHandle.WaitOne(1000))
    {
      return $false
    }
    $client.EndConnect($pending)
    return $true
  }
  catch
  {
    return $false
  }
  finally
  {
    $client.Close()
  }
}

function Invoke-MariaDbQuery
{
  param([string] $sql)

  # Windows PowerShell 5.1 turns native stderr into terminating errors under 'Stop'.
  $previous = $ErrorActionPreference
  $ErrorActionPreference = 'Continue'
  try
  {
    $output = & $clientPath --no-defaults --protocol=TCP --host=127.0.0.1 "--port=$expectedPort" --user=root `
      --batch --raw --skip-column-names --connect-timeout=3 -e $sql 2>$null
    if ($LASTEXITCODE -ne 0)
    {
      return $null
    }
    return ($output | Out-String).Trim()
  }
  finally
  {
    $ErrorActionPreference = $previous
  }
}

function Get-ServerIdentity
{
  $row = Invoke-MariaDbQuery 'SELECT @@datadir, @@port, VERSION();'
  if ($null -eq $row)
  {
    return $null
  }
  $parts = $row -split "`t"
  if ($parts.Count -lt 3)
  {
    return $null
  }
  return @{ dataPath = $parts[0]; port = [int] $parts[1]; version = $parts[2] }
}

function Assert-OwnedServer
{
  $identity = Get-ServerIdentity
  if ($null -eq $identity)
  {
    throw "Port $expectedPort is open but did not accept the root login with an empty password. Nothing was changed."
  }
  if ((ConvertTo-ComparablePath $identity.dataPath) -ne (ConvertTo-ComparablePath $dataPath) -or $identity.port -ne $expectedPort -or !$identity.version.StartsWith('11.8.6'))
  {
    throw "A different database server is listening on port $expectedPort. Nothing was stopped or changed."
  }
  return $identity
}

function Wait-PortClosed
{
  $deadline = (Get-Date).AddSeconds(30)
  while ((Get-Date) -lt $deadline)
  {
    if (!(Test-PortOpen))
    {
      return $true
    }
    Start-Sleep -Milliseconds 500
  }
  return $false
}

function Remove-PublicTestGrants
{
  # Windows initialization grants PUBLIC broad access to test/test_%. These rights
  # are inherited even by new application accounts. Never relax the privilege gate.
  Assert-OwnedServer | Out-Null
  $publicGrants = Invoke-MariaDbQuery 'SHOW GRANTS FOR PUBLIC'
  if ($null -eq $publicGrants)
  {
    throw 'The isolated MariaDB PUBLIC grants could not be inspected.'
  }
  foreach ($publicGrant in ($publicGrants -split '\r?\n'))
  {
    if ($publicGrant -match '^GRANT .+ ON (?<target>`test(?:\\+_%)?`\.\*) TO PUBLIC$')
    {
      $grantTarget = $Matches['target']
      $revocation = Invoke-MariaDbQuery "REVOKE ALL PRIVILEGES ON $grantTarget FROM PUBLIC"
      if ($null -eq $revocation)
      {
        throw 'The isolated MariaDB default PUBLIC test grants could not be revoked.'
      }
    }
  }
}

if ($Stop)
{
  if (!(Test-PortOpen))
  {
    Write-Output "The MariaDB test server is not running on 127.0.0.1:$expectedPort."
    return
  }
  Assert-OwnedServer | Out-Null
  & $adminToolPath --no-defaults --protocol=TCP --host=127.0.0.1 "--port=$expectedPort" --user=root shutdown
  if ($LASTEXITCODE -ne 0 -or !(Wait-PortClosed))
  {
    throw 'The MariaDB test server did not shut down cleanly. Check the logs in the data-test folder.'
  }
  if (Test-Path -LiteralPath $processPath)
  {
    Remove-Item -LiteralPath $processPath
  }
  Write-Output 'The MariaDB test server was stopped.'
  return
}

# 1. Package: reuse it when present, otherwise download, verify and extract it.
$binariesPresent = (Test-Path -LiteralPath $serverPath) -and (Test-Path -LiteralPath $clientPath) -and (Test-Path -LiteralPath $adminToolPath) -and (Test-Path -LiteralPath $installDbPath)
if (!$binariesPresent)
{
  if (Test-Path -LiteralPath $packageRoot)
  {
    throw 'The MariaDB package folder exists but is incomplete. Inspect or remove it manually; nothing was changed.'
  }
  New-Item -ItemType Directory -Path $cacheRoot -Force | Out-Null
  if (!(Test-Path -LiteralPath $archivePath))
  {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $temporaryArchive = $archivePath + '.download'
    $previousProgress = $ProgressPreference
    $ProgressPreference = 'SilentlyContinue'
    try
    {
      Invoke-WebRequest -Uri $archiveUrl -OutFile $temporaryArchive -UseBasicParsing
      Move-Item -LiteralPath $temporaryArchive -Destination $archivePath
    }
    finally
    {
      $ProgressPreference = $previousProgress
      if (Test-Path -LiteralPath $temporaryArchive)
      {
        Remove-Item -LiteralPath $temporaryArchive
      }
    }
  }
  $actualSha256 = (Get-FileHash -LiteralPath $archivePath -Algorithm SHA256).Hash.ToLowerInvariant()
  if ($actualSha256 -ne $archiveSha256)
  {
    throw 'The MariaDB archive checksum does not match the published SHA-256. Nothing was extracted.'
  }
  Expand-Archive -LiteralPath $archivePath -DestinationPath $cacheRoot
  if (!(Test-Path -LiteralPath $serverPath) -or !(Test-Path -LiteralPath $clientPath))
  {
    throw 'The MariaDB archive did not produce the expected bin folder.'
  }
}

# 2. Data directory: initialize only a missing or empty folder. An existing one is never overwritten.
if (!(Test-Path -LiteralPath (Join-Path $dataPath 'mysql')))
{
  if ((Test-Path -LiteralPath $dataPath) -and @(Get-ChildItem -LiteralPath $dataPath -Force).Count -gt 0)
  {
    throw 'data-test has files but no MariaDB system tables. Inspect it manually; nothing was overwritten.'
  }
  New-Item -ItemType Directory -Path $dataPath -Force | Out-Null
  $install = Start-Process -FilePath $installDbPath -Wait -PassThru -WindowStyle Hidden `
    -ArgumentList @(('--datadir="{0}"' -f $dataPath), "--port=$expectedPort") `
    -RedirectStandardOutput (Join-Path $cacheRoot 'install-db.stdout.log') `
    -RedirectStandardError (Join-Path $cacheRoot 'install-db.stderr.log')
  if ($install.ExitCode -ne 0 -or !(Test-Path -LiteralPath (Join-Path $dataPath 'mysql')))
  {
    throw 'mariadb-install-db failed. See install-db.stderr.log in storage\cache\mariadb-11.8.6.'
  }
}
if (!(Test-Path -LiteralPath $configPath))
{
  $dataForConfig = $dataPath -replace '\\', '/'
  $configLines = @('[mysqld]', "datadir=$dataForConfig", "port=$expectedPort", '[client]', "port=$expectedPort")
  Write-Utf8NoBom -path $configPath -content (($configLines -join "`r`n") + "`r`n")
}
Remove-Utf8Bom -path $configPath

# 3. Already running: accept it only when it is this workspace's test server.
if (Test-PortOpen)
{
  $identity = Assert-OwnedServer
  Remove-PublicTestGrants
  Write-Output "The MariaDB test server is already running: $($identity.version) on 127.0.0.1:$expectedPort."
  return
}

# 4. Start it bound to loopback only, since root has an empty password.
$process = Start-Process -FilePath $serverPath -WorkingDirectory $cacheRoot -WindowStyle Hidden -PassThru `
  -ArgumentList @(('--defaults-file="{0}"' -f $configPath), '--bind-address=127.0.0.1', "--port=$expectedPort", '--console') `
  -RedirectStandardOutput $stdoutPath -RedirectStandardError $stderrPath
$identity = $null
$deadline = (Get-Date).AddSeconds(90)
while ((Get-Date) -lt $deadline)
{
  if ($process.HasExited)
  {
    break
  }
  $identity = Get-ServerIdentity
  if ($null -ne $identity)
  {
    break
  }
  Start-Sleep -Milliseconds 500
}
if ($null -eq $identity)
{
  $excerpt = if (Test-Path -LiteralPath $stderrPath) { (Get-Content -LiteralPath $stderrPath -Tail 15) -join "`n" } else { '' }
  if (!$process.HasExited)
  {
    Stop-Process -Id $process.Id -Force
  }
  throw "The MariaDB test server did not become ready.`n$excerpt"
}
if ((ConvertTo-ComparablePath $identity.dataPath) -ne (ConvertTo-ComparablePath $dataPath) -or $identity.port -ne $expectedPort)
{
  Stop-Process -Id $process.Id -Force
  throw 'The started server does not use the workspace test data directory or port. It was stopped.'
}
Write-Utf8NoBom -path $processPath -content ((@{ processId = $process.Id; port = $expectedPort;
  startedAt = (Get-Date).ToUniversalTime().ToString('o') } | ConvertTo-Json))
Remove-PublicTestGrants
Write-Output "The MariaDB test server is ready: $($identity.version) on 127.0.0.1:$expectedPort (PID $($process.Id))."
Write-Output 'Stop it with: powershell -ExecutionPolicy Bypass -File tools\testing\start-foundation-mariadb.ps1 -Stop'
