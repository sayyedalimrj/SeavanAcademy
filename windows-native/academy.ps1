[CmdletBinding()]
param(
    [ValidateSet('Run', 'Start', 'Stop', 'Status', 'Sync')]
    [string]$Action = 'Run',
    [switch]$NoBrowser
)

Set-StrictMode -Version 3.0
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
if ($env:OS -ne 'Windows_NT' -or $env:PROCESSOR_ARCHITECTURE -ne 'AMD64') {
    throw 'Seavan Academy requires 64-bit Windows on an x64 processor.'
}

$Root = Split-Path -Parent $PSScriptRoot
$Site = Join-Path $Root 'moodle'
$State = Join-Path $Root 'local-data'
$Tools = Join-Path $State 'runtime'
$SettingsFile = Join-Path $State 'settings.json'
$ProcessFile = Join-Path $State 'processes.json'
$Installed = Join-Path $State 'installed'
$PhpIni = Join-Path $State 'php.ini'
$env:SEAVAN_NATIVE_STATE = $State
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$Utf8 = New-Object System.Text.UTF8Encoding($false)
$Services = [ordered]@{}
$Ports = @{ db = 9336; php1 = 9081; php2 = 9082; web = 8080 }
$PortSettings = [ordered]@{ db = 'databasePort'; php1 = 'php1Port'; php2 = 'php2Port'; web = 'webPort' }
$PortOptions = @{ db = (9336..9356); php1 = (9083..9199); php2 = (9083..9199); web = (8081..8180) }

function Write-LocalText([string]$Path, [string]$Content) {
    [IO.File]::WriteAllText($Path, $Content, $Utf8)
}

function Protect-LocalState {
    [void][IO.Directory]::CreateDirectory($State)
    $attributes = [IO.File]::GetAttributes($State)
    if ($attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw 'The local-data directory must be a regular directory on an NTFS drive.'
    }
    $acl = Get-Acl -LiteralPath $State
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($rule in @($acl.Access)) { $acl.RemoveAccessRuleAll($rule) }
    $current = [Security.Principal.WindowsIdentity]::GetCurrent().User
    foreach ($id in @($current.Value, 'S-1-5-18', 'S-1-5-32-544')) {
        $sid = New-Object Security.Principal.SecurityIdentifier($id)
        $rule = New-Object Security.AccessControl.FileSystemAccessRule(
            $sid, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
        )
        $acl.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $State -AclObject $acl
}

function New-Secret {
    $bytes = New-Object byte[] 24
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    return 'Aa9!' + [BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
}

function Get-Executable([string]$Name) {
    $item = $Dependencies.$Name
    return Join-Path $Tools "$Name-$($item.version)/$($item.executable)"
}

function Get-Runtimes {
    [void][IO.Directory]::CreateDirectory($Tools)
    foreach ($name in @('php', 'mariadb', 'caddy')) {
        if (Test-Path -LiteralPath (Get-Executable $name) -PathType Leaf) { continue }
        $item = $Dependencies.$name
        $dest = Join-Path $Tools "$name-$($item.version)"
        $archive = "$dest.zip"
        $stage = "$dest.stage"
        if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
        [void][IO.Directory]::CreateDirectory($stage)
        try {
            Write-Host "Preparing $name $($item.version)..."
            $bundled = Join-Path $PSScriptRoot "offline/$name.zip"
            if (Test-Path -LiteralPath $bundled -PathType Leaf) {
                $inputArchive = $bundled
            } else {
                $inputArchive = $archive
                if (!(Test-Path -LiteralPath $archive) -or (Get-FileHash -LiteralPath $archive).Hash -ne $item.sha256) {
                    Invoke-WebRequest -Uri $item.url -UseBasicParsing -OutFile $archive
                }
            }
            if ((Get-FileHash -LiteralPath $inputArchive).Hash -ne $item.sha256) {
                throw "SHA-256 verification failed for $name."
            }
            & "$env:SystemRoot\System32\tar.exe" -xf $inputArchive -C $stage
            if ($LASTEXITCODE -ne 0) { throw "Could not unpack $name." }
            $source = $stage
            if ($name -eq 'mariadb') { $source = Join-Path $stage "mariadb-$($item.version)-winx64" }
            if (!(Test-Path -LiteralPath (Join-Path $source $item.executable))) {
                throw "Unexpected $name archive layout."
            }
            if (Test-Path -LiteralPath $dest) { throw "Incomplete runtime directory: $dest" }
            Move-Item -LiteralPath $source -Destination $dest
        } finally {
            if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
            if (Test-Path -LiteralPath $archive) { Remove-Item -LiteralPath $archive -Force }
        }
    }
}

function Invoke-Checked([string]$Executable, [string[]]$Arguments, [string]$Label) {
    & $Executable @Arguments
    if ($LASTEXITCODE -ne 0) { throw "$Label failed (exit $LASTEXITCODE)." }
}

function Invoke-MoodlePhp([string[]]$Arguments, [string]$Label) {
    Invoke-Checked (Get-Executable 'php') (@('-c', $PhpIni) + $Arguments) $Label
}

function Quote-Arguments([string[]]$Arguments) {
    $quoted = foreach ($arg in $Arguments) {
        '"' + ($arg -replace '(\\*)"', '$1$1\"' -replace '(\\+)$', '$1$1') + '"'
    }
    return $quoted -join ' '
}

function Write-ProcessList {
    Write-LocalText "$ProcessFile.tmp" ($Services | ConvertTo-Json -Depth 4)
    if (Test-Path -LiteralPath $ProcessFile) {
        [IO.File]::Replace("$ProcessFile.tmp", $ProcessFile, "$ProcessFile.previous")
        Remove-Item -LiteralPath "$ProcessFile.previous" -Force
    } else {
        [IO.File]::Move("$ProcessFile.tmp", $ProcessFile)
    }
}

function Read-ProcessList {
    if (!(Test-Path -LiteralPath $ProcessFile)) { return }
    try {
        $saved = Get-Content -LiteralPath $ProcessFile -Raw -Encoding UTF8 | ConvertFrom-Json
        if ($saved -is [pscustomobject]) {
            foreach ($property in $saved.PSObject.Properties) {
                $Services[$property.Name] = $property.Value
            }
        }
    } catch {
        Write-Warning 'Could not read the process list. Checking for this installation''s background services.'
    }
}

function Get-OwnedProcess([string]$Name) {
    if (!$Services.Contains($Name)) { return }
    $item = $Services[$Name]
    $process = Get-Process -Id $item.id -ErrorAction SilentlyContinue
    if ($process -and $process.Path -eq $item.path -and [string]$process.StartTime.ToFileTimeUtc() -eq $item.started) {
        return $process
    }
}

function Start-OwnedProcess([string]$Name, [string]$Exe, [string[]]$Arguments) {
    $stdout = Join-Path $State "$Name.out.log"
    $stderr = Join-Path $State "$Name.err.log"
    $process = Start-Process -FilePath $Exe -ArgumentList (Quote-Arguments $Arguments) -PassThru -WindowStyle Hidden -RedirectStandardOutput $stdout -RedirectStandardError $stderr
    $Services[$Name] = @{
        id = $process.Id
        path = $Exe
        started = [string]$process.StartTime.ToFileTimeUtc()
    }
    Write-ProcessList
}

function Test-LocalPort([int]$Port) {
    $client = New-Object Net.Sockets.TcpClient
    try {
        $attempt = $client.BeginConnect('127.0.0.1', $Port, $null, $null)
        if (!$attempt.AsyncWaitHandle.WaitOne(250)) { return $false }
        $client.EndConnect($attempt)
        return $true
    } catch [Net.Sockets.SocketException] {
        return $false
    } finally {
        $client.Dispose()
    }
}

function Wait-LocalPort([string]$Name) {
    $deadline = [DateTime]::UtcNow.AddSeconds(50)
    do {
        if (!(Get-OwnedProcess $Name)) { throw "$Name stopped. See local-data/$Name.err.log." }
        if (Test-LocalPort $Ports[$Name]) { return }
        Start-Sleep -Milliseconds 350
    } while ([DateTime]::UtcNow -lt $deadline)
    throw "$Name did not open its local port. See local-data/$Name.err.log."
}

# A previous launcher may have been closed before recording its child processes.
function Get-ArgumentPattern([string]$Value) {
    $parts = @(($Value -split '[\\/]') | ForEach-Object { [regex]::Escape($_) })
    $escaped = $parts -join '[\\/]'
    return '(?:^|\s)(?:"' + $escaped + '"|' + $escaped + ')(?=\s|$)'
}

function Find-OwnedServices {
    $php = [IO.Path]::GetFullPath((Get-Executable 'php'))
    $phpCgi = Join-Path (Split-Path -Parent $php) 'php-cgi.exe'
    $phpConfig = (Get-ArgumentPattern '-c') + (Get-ArgumentPattern $PhpIni)
    $profiles = @{
        db = @{ exe = [IO.Path]::GetFullPath((Get-Executable 'mariadb')); args = @((Get-ArgumentPattern "--defaults-file=$State/my.ini")) }
        web = @{ exe = [IO.Path]::GetFullPath((Get-Executable 'caddy')); args = @((Get-ArgumentPattern '--config'), (Get-ArgumentPattern "$State/Caddyfile")) }
        php1 = @{ exe = $phpCgi; args = @($phpConfig, (Get-ArgumentPattern '-b'), (Get-ArgumentPattern "127.0.0.1:$($Ports.php1)")) }
        php2 = @{ exe = $phpCgi; args = @($phpConfig, (Get-ArgumentPattern '-b'), (Get-ArgumentPattern "127.0.0.1:$($Ports.php2)")) }
        cron = @{ exe = $php; args = @($phpConfig, (Get-ArgumentPattern "$Site/admin/cli/cron.php")) }
    }
    $missing = @($profiles.Keys | Where-Object {
        (Test-Path -LiteralPath $profiles[$_].exe -PathType Leaf) -and !(Get-OwnedProcess $_)
    })
    if (!$missing.Count) { return }

    $filter = ($missing | ForEach-Object { "Name='$([IO.Path]::GetFileName($profiles[$_].exe))'" } | Select-Object -Unique) -join ' OR '
    $processes = @(Get-CimInstance -ClassName Win32_Process -Filter $filter -ErrorAction SilentlyContinue)
    foreach ($name in $missing) {
        $profile = $profiles[$name]
        foreach ($candidate in $processes) {
            if ($candidate.ExecutablePath -ne $profile.exe -or !$candidate.CreationDate) { continue }
            if ($profile.args | Where-Object { $candidate.CommandLine -notmatch $_ }) { continue }
            $process = Get-Process -Id $candidate.ProcessId -ErrorAction SilentlyContinue
            if ($process -and $process.Path -eq $profile.exe -and
                [Math]::Abs($process.StartTime.ToFileTimeUtc() - $candidate.CreationDate.ToFileTimeUtc()) -lt [TimeSpan]::TicksPerSecond) {
                $Services[$name] = @{ id = $process.Id; path = $profile.exe; started = [string]$process.StartTime.ToFileTimeUtc() }
                Write-Host "Recovered Seavan Academy service: $name"
                break
            }
        }
    }
}

function Select-ServicePort([int]$Preferred, [int[]]$Alternatives, [int[]]$Assigned, [bool]$AllInterfaces) {
    $address = if ($AllInterfaces) { [Net.IPAddress]::Any } else { [Net.IPAddress]::Loopback }
    foreach ($port in (@($Preferred) + $Alternatives | Select-Object -Unique)) {
        if ($port -in $Assigned) { continue }
        $listener = [Net.Sockets.TcpListener]::new($address, $port)
        try {
            $listener.ExclusiveAddressUse = $true
            $listener.Start()
            return $port
        } catch [Net.Sockets.SocketException] {
            continue
        } finally {
            $listener.Stop()
        }
    }
    throw "No free port available for the local service normally using $Preferred."
}

function Get-WebAddress {
    return "http://127.0.0.1:$($Ports.web)"
}

function Enable-LanFirewall {
    $caddy = [IO.Path]::GetFullPath((Get-Executable 'caddy'))
    $port = $Ports.web
    $stamp = Join-Path $State 'lan-firewall.txt'
    $signature = "$caddy|$port"
    if ((Test-Path -LiteralPath $stamp) -and ([IO.File]::ReadAllText($stamp) -eq $signature)) { return }
    $helper = Join-Path $PSScriptRoot 'network-firewall.ps1'
    $principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
    try {
        if ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
            & $helper -Program $caddy -Port $port
        } elseif (!$NoBrowser) {
            Write-Host 'Approve the Windows prompt to allow Seavan Academy on your local networks.'
            $arguments = Quote-Arguments @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $helper, '-Program', $caddy, '-Port', [string]$port)
            $elevated = Start-Process powershell.exe -Verb RunAs -ArgumentList $arguments -Wait -PassThru
            if ($elevated.ExitCode -ne 0) { throw 'Windows rejected the firewall rule.' }
        } else {
            return
        }
        Write-LocalText $stamp $signature
    } catch {
        Write-Warning 'Windows did not apply the LAN firewall rule. Local access still works. Run START.cmd again to retry.'
    }
}

function Show-NetworkAddresses {
    $connected = @(Get-NetIPInterface -AddressFamily IPv4 -ConnectionState Connected -ErrorAction SilentlyContinue |
        Select-Object -ExpandProperty InterfaceIndex)
    $interfaces = @(Get-NetIPAddress -AddressFamily IPv4 -AddressState Preferred -ErrorAction SilentlyContinue |
        Where-Object { $_.IPAddress -notlike '127.*' -and (!$connected.Count -or $_.InterfaceIndex -in $connected) } |
        Sort-Object -Property InterfaceAlias, IPAddress)
    $lines = @("On this laptop: $(Get-WebAddress)")
    foreach ($interface in $interfaces) {
        $lines += "http://$($interface.IPAddress):$($Ports.web)  [$($interface.InterfaceAlias)]"
    }
    if (!$interfaces.Count) { $lines += 'Connect the laptop to Wi-Fi, Ethernet or a hotspot to get a network address.' }
    $summary = $lines -join [Environment]::NewLine
    $path = Join-Path $State 'NETWORK-ADDRESSES.txt'
    if ($script:NetworkSummary -ne $summary) {
        $script:NetworkSummary = $summary
        Write-LocalText $path ($summary + [Environment]::NewLine)
        Write-Host 'Seavan Academy addresses:'
        $lines | ForEach-Object { Write-Host "  $_" }
        Write-Host "Address list: $path"
    }
}

function Save-Settings($Settings) {
    Write-LocalText "$SettingsFile.tmp" ($Settings | ConvertTo-Json)
    if (Test-Path -LiteralPath $SettingsFile) {
        [IO.File]::Replace("$SettingsFile.tmp", $SettingsFile, "$SettingsFile.previous")
        Remove-Item -LiteralPath "$SettingsFile.previous" -Force
    } else {
        [IO.File]::Move("$SettingsFile.tmp", $SettingsFile)
    }
}

function Stop-Academy {
    Find-OwnedServices
    foreach ($name in @('web', 'cron', 'php1', 'php2', 'db')) {
        $process = Get-OwnedProcess $name
        if (!$process) { continue }
        if ($name -eq 'db' -and (Test-Path -LiteralPath (Join-Path $State 'db-client.ini'))) {
            $admin = Join-Path (Split-Path -Parent (Get-Executable 'mariadb')) 'mariadb-admin.exe'
            $connection = Get-NetTCPConnection -OwningProcess $process.Id -State Listen -ErrorAction SilentlyContinue
            if ((Test-Path -LiteralPath $admin) -and ($connection | Where-Object {
                    $_.LocalAddress -eq '127.0.0.1' -and $_.LocalPort -eq $Ports.db
                })) {
                & $admin "--defaults-file=$State/db-client.ini" "--port=$($Ports.db)" shutdown
                if ($LASTEXITCODE -eq 0 -and $process.WaitForExit(12000)) { continue }
            }
        }
        Stop-Process -InputObject $process -Force -ErrorAction SilentlyContinue
        [void]$process.WaitForExit(5000)
    }
    $Services.Clear()
    Write-ProcessList
}

function Write-Configuration {
    $dbdir = (Split-Path -Parent (Split-Path -Parent (Get-Executable 'mariadb'))).Replace('\', '/')
    $phpdir = (Split-Path -Parent (Get-Executable 'php')).Replace('\', '/')
    $private = $State.Replace('\', '/')
    $webroot = $Site.Replace('\', '/')
    @('data', 'data/lang', 'data/seavan-uploads', 'tmp') | ForEach-Object {
        [void][IO.Directory]::CreateDirectory((Join-Path $State $_))
    }
    $languageSource = Join-Path $PSScriptRoot 'lang/fa'
    $languageDest = Join-Path $State 'data/lang/fa'
    if (!(Test-Path -LiteralPath $languageDest) -and (Test-Path -LiteralPath $languageSource)) {
        Copy-Item -LiteralPath $languageSource -Destination $languageDest -Recurse
    }

    Write-LocalText "$State/my.ini" @"
[mysqld]
basedir="$dbdir"
datadir="$private/db"
bind-address=127.0.0.1
port=$($Ports.db)
skip-name-resolve
performance_schema=OFF
innodb_buffer_pool_size=64M
aria_pagecache_buffer_size=16M
key_buffer_size=8M
max_connections=12
max_allowed_packet=64M
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
"@
    Write-LocalText "$State/db-client.ini" @"
[client]
host=127.0.0.1
port=$($Ports.db)
protocol=tcp
user=root
password=$($Config.rootPassword)
"@
    Write-LocalText $PhpIni @"
extension_dir="$phpdir/ext"
extension=curl
extension=gd
extension=intl
extension=mbstring
extension=mysqli
extension=openssl
extension=soap
extension=sodium
extension=zip
extension=fileinfo
zend_extension=opcache
opcache.enable=1
opcache.memory_consumption=64
opcache.max_accelerated_files=12000
opcache.enable_file_override=0
cgi.force_redirect=0
cgi.fix_pathinfo=1
expose_php=Off
display_errors=Off
log_errors=On
error_log="$private/php.log"
memory_limit=256M
max_input_vars=5000
post_max_size=64M
upload_max_filesize=60M
upload_tmp_dir="$private/tmp"
sys_temp_dir="$private/tmp"
date.timezone=Asia/Tehran
"@
    Write-LocalText "$State/Caddyfile" @"
{
    admin off
    auto_https off
    persist_config off
}
http://:$($Ports.web) {
    bind tcp4/0.0.0.0
    @offnetwork not remote_ip private_ranges 100.64.0.0/10 169.254.0.0/16
    respond @offnetwork 403
    @wronghost expression {http.request.hostport} != {http.request.local}
    respond @wronghost 421
    root * "$webroot"
    @private path_regexp private (?i)(^|/)([.][^/]*|(?:cli|tests|vendor|fixtures|node_modules)(?:/|$)|(?:config[.]php|composer[.](?:json|lock)|phpunit[.]xml[.]dist)(?:/|$))
    respond @private 404
    php_fastcgi 127.0.0.1:$($Ports.php1) 127.0.0.1:$($Ports.php2) {
        env SEAVAN_WEB_LOCAL_IP {http.request.local.host}
        lb_policy least_conn
        lb_try_duration 2s
        read_timeout 5m
    }
    file_server
}
"@
    $entry = Join-Path $Site 'config.php'
    $template = Join-Path $PSScriptRoot 'moodle-entry.php'
    if ((Test-Path -LiteralPath $entry) -and
        ([IO.File]::ReadAllText($entry) -ne [IO.File]::ReadAllText($template))) {
        throw 'An existing Moodle config.php belongs to another installation. Extract the ZIP into a separate folder.'
    }
    Copy-Item -LiteralPath $template -Destination $entry -Force
}

function Test-Web {
    $result = Invoke-WebRequest -Uri "$(Get-WebAddress)/login/index.php" -UseBasicParsing -TimeoutSec 90
    if ($result.StatusCode -ne 200 -or $result.Content -notmatch 'name="logintoken"') {
        throw 'Moodle did not show the login form. See local-data/php.log.'
    }
}

function Start-Academy {
    Find-OwnedServices
    $running = @('db', 'php1', 'php2', 'web') | Where-Object { Get-OwnedProcess $_ }
    if (@($running).Count -eq 4 -and (Test-Path -LiteralPath $Installed)) {
        Enable-LanFirewall
        Test-Web
        return
    }
    Stop-Academy
    Get-Runtimes
    $php = Get-Executable 'php'
    try { Invoke-Checked $php @('-n', '-v') 'Windows PHP' | Out-Null } catch {
        throw 'PHP could not run. Install the Microsoft x64 Visual C++ Redistributable at https://aka.ms/vc14/vc_redist.x64.exe and retry.'
    }
    if (!(Test-Path -LiteralPath $SettingsFile)) {
        $courses = Join-Path $Root 'courses'
        [void][IO.Directory]::CreateDirectory($courses)
        Save-Settings @{
            rootPassword = New-Secret
            databasePassword = New-Secret
            bootstrapPassword = New-Secret
            courseFolder = 'courses'
        }
    }
    $Config = Get-Content -LiteralPath $SettingsFile -Raw -Encoding UTF8 | ConvertFrom-Json
    $assigned = @()
    $settingsChanged = $false
    foreach ($service in $PortSettings.Keys) {
        $previous = $Ports[$service]
        $port = Select-ServicePort $previous $PortOptions[$service] $assigned ($service -eq 'web')
        $Ports[$service] = $port
        $assigned += $port
        if ($port -ne $previous) {
            Write-Host "Port $previous is busy. Seavan Academy will use $port for $service."
        }
        $setting = $PortSettings[$service]
        if ($setting -notin $Config.PSObject.Properties.Name -or $Config.$setting -ne $port) {
            $Config | Add-Member -MemberType NoteProperty -Name $setting -Value $port -Force
            $settingsChanged = $true
        }
    }
    if ($settingsChanged) { Save-Settings $Config }
    Write-Configuration
    $database = Get-Executable 'mariadb'
    $dbdir = Join-Path $State 'db'
    if (!(Test-Path -LiteralPath (Join-Path $dbdir 'mysql') -PathType Container)) {
        Write-Host 'Initializing the local database...'
        $init = Join-Path (Split-Path -Parent $database) 'mariadb-install-db.exe'
        Invoke-Checked $init @("--datadir=$dbdir", "--port=$($Ports.db)", "--password=$($Config.rootPassword)") 'MariaDB initialization'
    }

    try {
        Start-OwnedProcess 'db' $database @("--defaults-file=$State/my.ini", '--console')
        Wait-LocalPort 'db'
        if (!(Test-Path -LiteralPath $Installed)) {
            Write-Host 'Installing Moodle. The first run can take a few minutes...'
            $provision = Join-Path $PSScriptRoot 'database.php'
            Invoke-MoodlePhp @($provision, 'provision') 'Moodle database provisioning'
            $stateOfDb = Invoke-MoodlePhp @($provision, 'status') 'Moodle database check'
            if ($stateOfDb -eq 'empty') {
                $persianName = [string]::Concat([char[]](1570,1705,1575,1583,1605,1740,32,1587,1740,1608,1575,1606))
                Invoke-MoodlePhp @("$Site/admin/cli/install_database.php", '--agree-license', '--lang=en', "--fullname=$persianName", "--shortname=$persianName", '--adminuser=admin', "--adminpass=$($Config.bootstrapPassword)", '--adminemail=admin@example.invalid') 'Moodle install'
            }
            Invoke-MoodlePhp @("$PSScriptRoot/bootstrap-locale.php") 'Persian locale'
            Invoke-MoodlePhp @("$Site/local/seavan/cli/setup_categories.php") 'Course categories'
            foreach ($option in @('theme=seavan', 'guestloginbutton=0', 'defaulthomepage=/my/index.php')) {
                $name, $value = $option.Split('=', 2)
                Invoke-MoodlePhp @("$Site/admin/cli/cfg.php", "--name=$name", "--set=$value") 'Academy configuration'
            }
            $env:SEAVAN_BOOTSTRAP_LOCAL = '1'
            $env:ADMIN_PASSWORD = $Config.bootstrapPassword
            try {
                Invoke-MoodlePhp @("$Site/local/seavan/cli/first_login.php", '--initialize', '--if-needed') 'First administrator login'
            } finally {
                Remove-Item Env:ADMIN_PASSWORD, Env:SEAVAN_BOOTSTRAP_LOCAL -ErrorAction SilentlyContinue
            }
            Write-LocalText $Installed '1'
        }
        if ($Config.PSObject.Properties.Name -contains 'bootstrapPassword') {
            $Config.PSObject.Properties.Remove('bootstrapPassword')
            Save-Settings $Config
        }

        $releaseUpgrade = Join-Path $State 'windows-1.7.8-moodle-upgraded'
        if (!(Test-Path -LiteralPath $releaseUpgrade)) {
            Write-Host 'Updating Moodle calendar, messaging and the theme cache...'
            Invoke-MoodlePhp @("$Site/admin/cli/upgrade.php", '--non-interactive') 'Moodle upgrade'
            $academyDefaults = Join-Path $State 'windows-1.7.5-moodle-upgraded'
            if (!(Test-Path -LiteralPath $academyDefaults)) {
                Invoke-MoodlePhp @("$Site/local/seavan/cli/setup_academy_defaults.php") 'Academy calendar and messaging'
                Write-LocalText $academyDefaults '1'
            }
            Invoke-MoodlePhp @("$Site/admin/cli/purge_caches.php") 'Moodle theme cache refresh'
            Write-LocalText $releaseUpgrade '1'
        }

        Invoke-MoodlePhp @("$PSScriptRoot/refresh-media-links.php") 'Academy media links'
        $phpCgi = Join-Path (Split-Path -Parent $php) 'php-cgi.exe'
        $env:PHP_FCGI_MAX_REQUESTS = '0'
        foreach ($name in @('php1', 'php2')) {
            Start-OwnedProcess $name $phpCgi @('-c', $PhpIni, '-b', "127.0.0.1:$($Ports[$name])")
            Wait-LocalPort $name
        }
        Enable-LanFirewall
        Start-OwnedProcess 'web' (Get-Executable 'caddy') @('run', '--config', "$State/Caddyfile", '--adapter', 'caddyfile')
        Wait-LocalPort 'web'
        Test-Web
        $synced = Join-Path $State 'windows-1.3-library-synced'
        if (!(Test-Path -LiteralPath $synced)) {
            Write-Host 'Synchronizing existing course folders with Moodle...'
            $lines = @(Invoke-MoodlePhp @("$PSScriptRoot/import-courses.php") 'Course import')
            $lines | Write-Host
            $errorPrefix = -join ([char[]](1582,1591,1575))
            if ($lines -match "^$errorPrefix ") {
                Write-Warning 'One or more folders could not be synchronized. Review the import output and use IMPORT-COURSES.cmd to retry.'
            } else {
                Write-LocalText $synced '1'
            }
        }
    } catch {
        Stop-Academy
        throw
    }
}

$script:NetworkSummary = ''
$Dependencies = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'dependencies.json') -Raw | ConvertFrom-Json
if ($Action -in @('Status', 'Stop') -and !(Test-Path -LiteralPath $State)) {
    Write-Host 'Seavan Academy is stopped.'
    exit 0
}
if ($Action -in @('Start', 'Run')) { Protect-LocalState }
$guard = [IO.File]::Open((Join-Path $State 'control.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    Read-ProcessList
    if (Test-Path -LiteralPath $SettingsFile) {
        $startupSettings = Get-Content -LiteralPath $SettingsFile -Raw -Encoding UTF8 | ConvertFrom-Json
        foreach ($service in $PortSettings.Keys) {
            $setting = $PortSettings[$service]
            $port = 0
            if ($setting -in $startupSettings.PSObject.Properties.Name -and
                [int]::TryParse([string]$startupSettings.$setting, [ref]$port) -and
                ($port -eq $Ports[$service] -or $port -in $PortOptions[$service])) {
                $Ports[$service] = $port
            }
        }
    }
    switch ($Action) {
        'Status' {
            if (Get-OwnedProcess 'web') { Show-NetworkAddresses } else { Write-Host 'Seavan Academy is stopped.' }
        }
        'Stop' { Stop-Academy; Write-Host 'Seavan Academy is stopped.' }
        'Sync' {
            if (!(Get-OwnedProcess 'db')) { throw 'Start Seavan Academy before importing the course folders.' }
            Invoke-MoodlePhp @("$PSScriptRoot/import-courses.php") 'Course import'
        }
        default {
            Start-Academy
            Write-Host "Seavan Academy is ready at $(Get-WebAddress)"
            Show-NetworkAddresses
            if (!$NoBrowser) { Start-Process (Get-WebAddress) }
        }
    }
} finally {
    $guard.Dispose()
}

if ($Action -eq 'Run') {
    $nextCron = [DateTime]::UtcNow
    $nextAddressRefresh = [DateTime]::UtcNow.AddSeconds(15)
    Write-Host 'Keep this window open. Use STOP.cmd to shut down.'
    while ((Get-OwnedProcess 'web') -and (Get-OwnedProcess 'db')) {
        if ([DateTime]::UtcNow -ge $nextAddressRefresh) {
            Show-NetworkAddresses
            $nextAddressRefresh = [DateTime]::UtcNow.AddSeconds(15)
        }
        if ([DateTime]::UtcNow -ge $nextCron -and !(Get-OwnedProcess 'cron')) {
            try {
                $guard = [IO.File]::Open((Join-Path $State 'control.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
            } catch [IO.IOException] {
                Start-Sleep -Seconds 2
                continue
            }
            try {
                $Services.Clear()
                Read-ProcessList
                if ((Get-OwnedProcess 'web') -and !(Get-OwnedProcess 'cron')) {
                    Start-OwnedProcess 'cron' (Get-Executable 'php') @('-c', $PhpIni, "$Site/admin/cli/cron.php", '--keep-alive=0')
                }
            } finally {
                $guard.Dispose()
            }
            $nextCron = [DateTime]::UtcNow.AddMinutes(5)
        }
        Start-Sleep -Seconds 3
    }
}
