param([string]$AcademyPath)
Set-StrictMode -Version 3.0
$ErrorActionPreference = 'Stop'
$manifestPath = Join-Path $PSScriptRoot 'manifest.json'
$payload = Join-Path $PSScriptRoot 'payload'
if (!(Test-Path -LiteralPath $manifestPath -PathType Leaf) -or !(Test-Path -LiteralPath $payload -PathType Container)) {
    throw 'The patch is incomplete. Extract all files from the ZIP before running APPLY-PATCH.cmd.'
}

function Test-AcademyFolder([string]$Path) {
    return (Test-Path -LiteralPath (Join-Path $Path 'START.cmd') -PathType Leaf) -and
        (Test-Path -LiteralPath (Join-Path $Path 'windows-native/academy.ps1') -PathType Leaf) -and
        (Test-Path -LiteralPath (Join-Path $Path 'RELEASE-COMMIT.txt') -PathType Leaf)
}

if ($AcademyPath) {
    $root = (Get-Item -LiteralPath $AcademyPath).FullName
    if (!(Test-AcademyFolder $root)) {
        throw "No Seavan Academy Windows installation at: $root"
    }
} else {
    $folder = Get-Item -LiteralPath $PSScriptRoot
    while ($null -ne $folder -and !(Test-AcademyFolder $folder.FullName)) {
        $folder = $folder.Parent
    }
    if ($null -eq $folder) {
        throw 'Put the extracted patch folder inside the folder containing START.cmd and RELEASE-COMMIT.txt, then run APPLY-PATCH.cmd again.'
    }
    $root = $folder.FullName
}
Write-Host "Seavan Academy folder: $root"
$launcher = Join-Path $root 'windows-native/academy.ps1'
$revisionFile = Join-Path $root 'RELEASE-COMMIT.txt'
$manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
$current = (Get-Content -LiteralPath $revisionFile -Raw).Trim()
$baseIndex = [Array]::IndexOf([string[]]$manifest.bases, $current)
if ($baseIndex -lt 0 -and $current -ne $manifest.release) {
    throw "This patch requires Seavan Academy 1.2 through 1.7.6 Windows Native. Found release $current."
}
$changed = @()
foreach ($file in $manifest.files) {
    if ($file.path -cne 'moodle/calendar/classes/local/event/mappers/create_update_form_mapper.php' -and
            $file.path -cne 'moodle/local/seavanmedia/amd/build/player.min.js' -and
            $file.path -cnotmatch '^moodle/calendar/type/jalali/(?:README[.]md|version[.]php|(?:classes|lang)/[a-z0-9_/-]+[.]php)$' -and
            $file.path -cnotmatch '^moodle/(?:course/view[.]php|user/editadvanced_form[.]php|(?:local/seavan(?:media)?/|theme/seavan/)[a-z0-9_/-]+[.](?:php|css|js|mustache))$' -and $file.path -cnotin @('windows-native/academy.ps1', 'windows-native/network-firewall.ps1', 'windows-native/moodle-config.php', 'windows-native/database.php', 'windows-native/refresh-media-links.php')) {
        throw "Unexpected patch path: $($file.path)"
    }
    $source = Join-Path $payload $file.path
    $target = Join-Path $root $file.path
    if ((Get-FileHash -LiteralPath $source).Hash -ne $file.after) {
        throw "The patch file failed integrity verification: $($file.path)"
    }
    $exists = Test-Path -LiteralPath $target -PathType Leaf
    $hash = if ($exists) { (Get-FileHash -LiteralPath $target).Hash } else { '' }
    if ($hash -eq $file.after) { continue }
    if ($baseIndex -lt 0 -or $hash -ne $file.before[$baseIndex]) {
        throw "The installation file has local changes: $($file.path)"
    }
    $changed += @{path = $file.path; before = $file.before[$baseIndex]; after = $file.after}
}
if (!$changed.Count -and $current -eq $manifest.release) {
    Write-Host 'Seavan Academy 1.7.7 patch is already installed.'
    exit 0
}
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $launcher -Action Stop
if ($LASTEXITCODE -ne 0) { throw 'Could not stop Seavan Academy. No changes have been copied.' }

$state = Join-Path $root 'local-data'
$guard = $null
if (Test-Path -LiteralPath $state -PathType Container) {
    $guard = [IO.File]::Open((Join-Path $state 'control.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
}
try {
    $processFile = Join-Path $state 'processes.json'
    if (Test-Path -LiteralPath $processFile) {
        $running = Get-Content -LiteralPath $processFile -Raw | ConvertFrom-Json
        if ($running -and @($running.PSObject.Properties | Where-Object { $_.Name -in 'db', 'web', 'php1', 'php2', 'cron' }).Count) {
            throw 'Seavan Academy started again. Stop it before retrying the patch.'
        }
    }
    $backup = Join-Path $root ('patch-backups/1.7.7-' + [DateTime]::Now.ToString('yyyyMMdd-HHmmssfff'))
    [void][IO.Directory]::CreateDirectory($backup)
    Copy-Item -LiteralPath $revisionFile -Destination (Join-Path $backup 'RELEASE-COMMIT.txt')
    $applied = @()
    try {
        foreach ($file in $changed) {
            $source = Join-Path $payload $file.path
            $target = Join-Path $root $file.path
            if ($file.before) {
                $saved = Join-Path $backup $file.path
                [void][IO.Directory]::CreateDirectory((Split-Path -Parent $saved))
                Copy-Item -LiteralPath $target -Destination $saved
            }
            [void][IO.Directory]::CreateDirectory((Split-Path -Parent $target))
            $applied += $file
            Copy-Item -LiteralPath $source -Destination $target -Force
            if ((Get-FileHash -LiteralPath $target).Hash -ne $file.after) { throw "Copy failed: $($file.path)" }
        }
        [IO.File]::WriteAllText($revisionFile, $manifest.release + [Environment]::NewLine)
    } catch {
        $failure = $_
        foreach ($file in $applied) {
            $target = Join-Path $root $file.path
            if ($file.before) {
                Copy-Item -LiteralPath (Join-Path $backup $file.path) -Destination $target -Force
            } else {
                Remove-Item -LiteralPath $target -Force -ErrorAction SilentlyContinue
            }
        }
        Copy-Item -LiteralPath (Join-Path $backup 'RELEASE-COMMIT.txt') -Destination $revisionFile -Force
        throw $failure
    }
} finally {
    if ($guard) { $guard.Dispose() }
}
Write-Host 'Seavan Academy 1.7.7 patch installed. Open START.cmd.'
