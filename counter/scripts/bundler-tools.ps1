# Puts the NSIS tools that Tauri's bundler (tauri-cli 2.13.1) builds the
# installer with where it looks for them, from the same official addresses,
# checked by SHA-256 (docs/c0/crates.md §9, approved by Nitin, 25 Dec 2026).
#
# The bundler would download them itself, but its HTTP client times out on
# some networks while other clients fetch the same files in seconds. With
# them in place it downloads nothing. Change these pins only with the CLI,
# and record the new files and hashes in crates.md.
#
#   powershell -ExecutionPolicy Bypass -File counter\scripts\bundler-tools.ps1
#
# Writes only under -Tools (default %LOCALAPPDATA%\tauri); skips what is
# already there and checks it.

param(
    [string] $Tools = (Join-Path $env:LOCALAPPDATA 'tauri')
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$downloads = @(
    @{
        Name   = 'NSIS 3.13'
        Url    = 'https://github.com/tauri-apps/binary-releases/releases/download/nsis-3.13/nsis-3.13.zip'
        Sha256 = 'BA63DFFC4410EE89193E1CB5A41989991BD77C61068DA17E3156D136B7B0B3D8'
        Into   = 'NSIS-3.13'
        Inner  = 'nsis-3.13'
    },
    @{
        Name   = 'nsis_tauri_utils 0.6.1'
        Url    = 'https://github.com/tauri-apps/nsis-tauri-utils/releases/download/nsis_tauri_utils-v0.6.1/nsis_tauri_utils.zip'
        Sha256 = '83AEDE92017AC290A7F2BD606B01950CAB2C0E88093D5F2DC9D2AE83BD94DB96'
        Into   = 'NSIS-plugins\nsis_tauri_utils-0.6.1'
        Inner  = $null
    }
)

# Files the bundler checks, with the hashes it holds.
$expected = @{
    'NSIS-3.13\makensis.exe'                                                 = $null
    'NSIS-plugins\nsis_tauri_utils-0.6.1\Plugins\x86-unicode\nsis_tauri_utils.dll'   = 'FC918620B9B0CF5166BF2D341E961C60A10B27161F668225E6BFF41E5371A8B9'
    'NSIS-plugins\nsis_tauri_utils-0.6.1\Plugins\amd64-unicode\nsis_tauri_utils.dll' = '5DC24F5CEB783D7E90BFBE62548CFBB059B1CB9AD7618CBDBFA28FA5D3B992D6'
}

New-Item -ItemType Directory -Force $Tools | Out-Null

foreach ($item in $downloads) {
    $target = Join-Path $Tools $item.Into
    if (Test-Path $target) {
        Write-Host "$($item.Name): already in $target"
        continue
    }

    $work = Join-Path ([IO.Path]::GetTempPath()) ("bundler-tools-" + [Guid]::NewGuid())
    New-Item -ItemType Directory $work | Out-Null
    try {
        $zip = Join-Path $work 'download.zip'
        Invoke-WebRequest -Uri $item.Url -OutFile $zip -UseBasicParsing -TimeoutSec 300
        $hash = (Get-FileHash $zip -Algorithm SHA256).Hash
        if ($hash -ne $item.Sha256) {
            throw "$($item.Name): SHA-256 $hash, expected $($item.Sha256). Nothing was unpacked."
        }

        $unpacked = Join-Path $work 'unpacked'
        Expand-Archive $zip -DestinationPath $unpacked
        $from = if ($item.Inner) { Join-Path $unpacked $item.Inner } else { $unpacked }
        New-Item -ItemType Directory -Force (Split-Path $target) | Out-Null
        Move-Item $from $target
        Write-Host "$($item.Name): unpacked into $target (SHA-256 $hash)"
    }
    finally {
        Remove-Item $work -Recurse -Force -ErrorAction SilentlyContinue
    }
}

foreach ($file in $expected.Keys) {
    $path = Join-Path $Tools $file
    if (-not (Test-Path $path)) {
        throw "Missing $path"
    }
    $want = $expected[$file]
    if ($want) {
        $hash = (Get-FileHash $path -Algorithm SHA256).Hash
        if ($hash -ne $want) {
            throw "$path has SHA-256 $hash, expected $want"
        }
    }
}
Write-Host "The bundler's NSIS tools are in place in $Tools"
