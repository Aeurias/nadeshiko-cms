# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2

<#
.SYNOPSIS
    Generates all client-derived CMS data from a World of Warcraft 3.3.5a client.

.DESCRIPTION
    One command for a new deployment: extracts the client once, exports the
    armory DBC tables and icons, generates the class and race icons, builds the
    C# map rasteriser, renders the Azeroth, Northrend and Outland world map
    pyramids and builds their WebP fallbacks.

    The CMS repository does not bundle game art. Everything this script writes
    is client-derived, stays outside Git and belongs to the operator's own
    deployment.

    Requirements: Node.js 22 or newer, Python with Pillow, NumPy and SciPy,
    and the .NET 8 SDK.

.PARAMETER Client
    The World of Warcraft installation folder (the one holding Data/).

.PARAMETER ExtractedDir
    Where the extracted client tree lives. Reused when it already exists.

.PARAMETER MapWork
    Working folder for the map renderer. Defaults to the system temporary
    folder under wow-map-work.

.PARAMETER Workers
    Worker count passed to the map renderer.

.PARAMETER BandRows
    Tile rows per render band passed to the map renderer.

.PARAMETER Maps
    Map ids to render: az, northrend and outland. Defaults to all three.

.PARAMETER SkipArmory
    Skip the armory DBC export, item icons and class and race icons.

.PARAMETER SkipMaps
    Skip building the map rasteriser and rendering the maps.

.PARAMETER Force
    Re-extract the client even when ExtractedDir already holds a client tree.

.EXAMPLE
    .\scripts\setup-client-data.ps1 -Client "C:\World of Warcraft"
#>
[CmdletBinding()]
param(
    [string] $Client = 'C:\World of Warcraft',
    [string] $ExtractedDir = (Join-Path $env:TEMP 'wow-client'),
    [string] $MapWork = (Join-Path $env:TEMP 'wow-map-work'),
    [int] $Workers = 12,
    [int] $BandRows = 8,
    [string[]] $Maps = @('az', 'northrend', 'outland'),
    [switch] $SkipArmory,
    [switch] $SkipMaps,
    [switch] $Force
)

$ErrorActionPreference = 'Stop'
$Client = $Client.TrimEnd('\', '/')
$ExtractedDir = $ExtractedDir.TrimEnd('\', '/')
$MapWork = $MapWork.TrimEnd('\', '/')
$root = Split-Path $PSScriptRoot -Parent
$mapsDir = Join-Path $root 'public\assets\img\maps'
$mapInfo = @{
    az = @{ Folder = 'azeroth-hd_files'; Level = 17 }
    northrend = @{ Folder = 'northrend-hd_files'; Level = 16 }
    outland = @{ Folder = 'outland-hd_files'; Level = 16 }
}

function Assert-Command([string] $name, [string] $hint) {
    if (-not (Get-Command $name -ErrorAction SilentlyContinue)) {
        throw "$name was not found on PATH. $hint"
    }
}

function Invoke-Step([string] $label, [scriptblock] $action) {
    Write-Host "==> $label"
    & $action
    if ($LASTEXITCODE -ne 0) {
        throw "$label failed with exit code $LASTEXITCODE"
    }
}

foreach ($mapId in $Maps) {
    if (-not $mapInfo.ContainsKey($mapId)) {
        throw "Unknown map id '$mapId'. Use az, northrend or outland."
    }
}

if (-not $SkipArmory) {
    Assert-Command 'node' 'Install Node.js 22 or newer.'
    Assert-Command 'python' 'Install Python 3.11 or newer with Pillow.'
}

if (-not $SkipMaps) {
    Assert-Command 'dotnet' 'Install the .NET 8 SDK.'
    Assert-Command 'python' 'Install Python 3.11 or newer with Pillow, NumPy and SciPy.'
}

$needExtract = $false
if (-not $SkipArmory -and -not (Test-Path (Join-Path $ExtractedDir 'enUS\DBFilesClient'))) {
    $needExtract = $true
}
if (-not $SkipMaps -and -not (Test-Path (Join-Path $ExtractedDir 'World\Maps'))) {
    $needExtract = $true
}
if ($Force -and (-not $SkipArmory -or -not $SkipMaps)) {
    $needExtract = $true
}
if (-not $needExtract) {
    Write-Host "==> Reusing the extracted client at $ExtractedDir"
} else {
    Assert-Command 'node' 'Install Node.js 22 or newer to extract the client.'
    Invoke-Step 'Extracting the client (about 18 GB)' {
        npx --yes --package '@roboto_/wotlk-viewer-server@1.1.2' wotlk-viewer-extract --client $Client --out $ExtractedDir --clean
    }
}

if (-not $SkipArmory) {
    & (Join-Path $PSScriptRoot 'setup-armory-data.ps1') -Client $Client -ExtractedDir $ExtractedDir
    if ($LASTEXITCODE -ne 0) {
        throw "Armory data setup failed with exit code $LASTEXITCODE"
    }
}

if (-not $SkipMaps) {
    $env:WOW_CLIENT_DIR = $ExtractedDir
    $env:WOW_MAP_WORK = $MapWork
    $rendererDir = Join-Path $root 'scripts\map-render'

    Invoke-Step 'Building the map rasteriser' {
        dotnet build (Join-Path $rendererDir 'cs\wmo_render.csproj') -c Release
    }
    Invoke-Step 'Collecting map placements' {
        python (Join-Path $rendererDir 'wmo_prep.py') placements
    }
    Invoke-Step 'Decoding map textures' {
        python (Join-Path $rendererDir 'wmo_prep.py') textures
    }

    New-Item -ItemType Directory -Force -Path $mapsDir | Out-Null
    foreach ($mapId in $Maps) {
        $level = $mapInfo[$mapId].Level
        $out = Join-Path $MapWork "pyramids\$mapId"
        Invoke-Step "Rendering the $mapId map at level $level" {
            python (Join-Path $rendererDir 'gen_map.py') $mapId $out $Workers $BandRows ' ' $level
        }
        $target = Join-Path $mapsDir $mapInfo[$mapId].Folder
        Write-Host "==> Installing $mapId tiles into $target"
        New-Item -ItemType Directory -Force -Path $target | Out-Null
        Copy-Item -Path (Join-Path $out '*') -Destination $target -Recurse -Force
    }

    $fallbackMaps = foreach ($mapId in $Maps) {
        if ($mapId -eq 'az') { 'azeroth' } else { $mapId }
    }
    Invoke-Step 'Building the no-WebGL map fallbacks' {
        python (Join-Path $rendererDir 'build-fallbacks.py') $mapsDir $fallbackMaps
    }
}

Write-Host @"

Client data setup finished.
  DBC exports : $root\api\resources\armory\dbc
  Icons       : $root\public\assets\armory\icons
  Player icons: $root\public\assets\img\wow\class and race
  Maps        : $mapsDir (azeroth-hd_files, northrend-hd_files, outland-hd_files and fallbacks)

Check the Client data tab on /admin/settings to confirm every item is ready.
For the armory 3D viewer, start the model data server against $ExtractedDir
and set ARMORY_MODEL_BASE (see docs/armory-3d.md).
"@
