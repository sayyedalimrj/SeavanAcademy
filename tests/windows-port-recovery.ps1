param([Parameter(Mandatory)][string]$Fixture)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 3.0
$launcher = 'windows-native/academy.ps1'
$processFile = 'local-data/processes.json'
$settingsPath = 'local-data/settings.json'
$preferred = @(9336, 9081, 9082, 8080)
$oldProcesses = Get-Content -LiteralPath $processFile -Raw | ConvertFrom-Json
$oldPids = @($oldProcesses.PSObject.Properties | ForEach-Object { $_.Value.id })
Set-Content -LiteralPath $processFile -Encoding UTF8 -Value '{}'
& powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File $launcher -Action Stop -NoBrowser
if ($LASTEXITCODE -ne 0) { throw 'The Academy stop command failed.' }
if (Get-Process -Id $oldPids -ErrorAction SilentlyContinue) { throw 'An unregistered Academy process was not stopped.' }

$listeners = @()
try {
    foreach ($port in $preferred) {
        $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $port)
        $listeners += $listener
        $listener.ExclusiveAddressUse = $true
        $listener.Start()
    }

    & powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File $launcher -Action Start -NoBrowser
    if ($LASTEXITCODE -ne 0) { throw 'Academy could not start with occupied ports.' }
    $settings = Get-Content -LiteralPath $settingsPath -Raw | ConvertFrom-Json
    $actual = @($settings.databasePort, $settings.php1Port, $settings.php2Port, $settings.webPort)
    if (@($actual | Select-Object -Unique).Count -ne 4 -or ($actual | Where-Object { $_ -in $preferred })) {
        throw "Expected four different free ports. Found: $actual"
    }

    $env:SEAVAN_NATIVE_STATE = Join-Path (Get-Location).Path 'local-data'
    $dbStatus = & local-data/runtime/php-8.3.37/php.exe -c local-data/php.ini windows-native/database.php status
    if ($LASTEXITCODE -or $dbStatus -ne 'existing') { throw "Existing database could not be read: $dbStatus" }
    $env:SEAVAN_TEST_URL = "http://127.0.0.1:$($settings.webPort)"
    python tests/windows-media-browsers.py $Fixture
    if ($LASTEXITCODE) { exit $LASTEXITCODE }

    foreach ($action in @('Stop', 'Start')) {
        & powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File $launcher -Action $action -NoBrowser
        if ($LASTEXITCODE) { exit $LASTEXITCODE }
    }
    $restarted = Get-Content -LiteralPath $settingsPath -Raw | ConvertFrom-Json
    if ($settings.webPort -ne $restarted.webPort -or $settings.php1Port -ne $restarted.php1Port -or
        $settings.php2Port -ne $restarted.php2Port -or $settings.databasePort -ne $restarted.databasePort) {
        throw 'The chosen ports were not kept after a restart.'
    }
    foreach ($listener in $listeners) {
        if (!(Get-NetTCPConnection -OwningProcess $PID -LocalPort $listener.LocalEndpoint.Port -State Listen -ErrorAction SilentlyContinue)) {
            throw 'Another program listening on a preferred port was interrupted.'
        }
    }
    Write-Host 'PASS: stopped abandoned Academy workers, left unrelated listeners running, retained the database and links, and reused all four ports after restart.'
} finally {
    foreach ($listener in $listeners) { $listener.Stop() }
    Remove-Item Env:SEAVAN_TEST_URL -ErrorAction SilentlyContinue
}
