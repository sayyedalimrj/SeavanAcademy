param(
    [Parameter(Mandatory)][string]$Program,
    [Parameter(Mandatory)][ValidateRange(1, 65535)][int]$Port
)

$ErrorActionPreference = 'Stop'
if (!(Test-Path -LiteralPath $Program -PathType Leaf) -or [IO.Path]::GetFileName($Program) -ne 'caddy.exe') {
    throw 'The Seavan Academy web server executable could not be found.'
}

$hash = [Security.Cryptography.SHA256]::Create()
try {
    $id = [BitConverter]::ToString($hash.ComputeHash([Text.Encoding]::UTF8.GetBytes($Program.ToLowerInvariant()))) -replace '-', ''
} finally {
    $hash.Dispose()
}
$rule = "SeavanAcademy-LAN-$id"
Get-NetFirewallRule -Name $rule -ErrorAction SilentlyContinue | Remove-NetFirewallRule
New-NetFirewallRule -Name $rule -DisplayName 'Seavan Academy - local networks' -Direction Inbound -Action Allow `
    -Program $Program -Protocol TCP -LocalPort $Port -RemoteAddress LocalSubnet4 -Profile Any -EdgeTraversalPolicy Block |
    Out-Null
