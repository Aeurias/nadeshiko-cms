# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2

<#
.SYNOPSIS
    Prepares the armory data from a World of Warcraft 3.3.5a client.

.DESCRIPTION
    One command for the whole pipeline: extracts the client once, exports
    the DBC tables, decodes the icon BLPs, converts the referenced armory
    icons to WebP and generates the class and race icons from the
    character-create icon sheets. The output is Blizzard data and stays
    gitignored - never commit it.

    Requirements: Node.js 22 or newer and Python with Pillow.

.PARAMETER Client
    The World of Warcraft installation folder (the one holding Data/).

.PARAMETER ExtractedDir
    Where the extracted client tree lives. Reused when it already exists.

.PARAMETER Force
    Re-extract even when ExtractedDir already has a client tree.

.EXAMPLE
    .\scripts\setup-armory-data.ps1 -Client "C:\World of Warcraft"
#>
[CmdletBinding()]
param(
    [string] $Client = 'C:\World of Warcraft',
    [string] $ExtractedDir = (Join-Path $env:TEMP 'wow-client'),
    [switch] $Force
)

$ErrorActionPreference = 'Stop'
$Client = $Client.TrimEnd('\', '/')
$ExtractedDir = $ExtractedDir.TrimEnd('\', '/')
$root = Split-Path $PSScriptRoot -Parent
$viewer = Join-Path $root 'frontend\wotlk-armory'
$dbcOut = Join-Path $root 'api\resources\armory\dbc'
$iconDump = Join-Path $env:TEMP 'icon-dump'
$playerIconDump = Join-Path $env:TEMP 'player-icon-dump'

function Invoke-Step([string] $label, [scriptblock] $action) {
    Write-Host "==> $label"
    & $action
    if ($LASTEXITCODE -ne 0) {
        throw "$label failed with exit code $LASTEXITCODE"
    }
}

if (-not (Test-Path (Join-Path $ExtractedDir 'enUS\DBFilesClient')) -or $Force) {
    Invoke-Step 'Extracting the client (about 18 GB)' {
        npx --yes --package '@roboto_/wotlk-viewer-server@1.1.2' wotlk-viewer-extract --client $Client --out $ExtractedDir --clean
    }
} else {
    Write-Host "==> Reusing the extracted client at $ExtractedDir"
}

Invoke-Step 'Exporting the DBC tables' {
    node (Join-Path $viewer 'scripts\export-dbc.mjs') $ExtractedDir $dbcOut
}

Invoke-Step 'Decoding the icon BLPs' {
    node (Join-Path $viewer 'scripts\dump-icons.mjs') (Join-Path $ExtractedDir 'enUS\Interface\ICONS') $iconDump
}

Invoke-Step 'Converting the referenced icons to WebP' {
    python (Join-Path $root 'scripts\convert-armory-icons.py') $iconDump
}

Invoke-Step 'Decoding the character-create icon sheets' {
    node (Join-Path $viewer 'scripts\dump-player-icons.mjs') (Join-Path $ExtractedDir 'enUS\Interface\GLUES\CHARACTERCREATE') $playerIconDump
}

Invoke-Step 'Converting the class and race icons to WebP' {
    python (Join-Path $root 'scripts\convert-player-icons.py') $playerIconDump
}

Write-Host @"

Armory data is ready.
  DBC exports : $dbcOut (gitignored)
  Icons       : $root\public\assets\armory\icons (gitignored)
  Player icons: $root\public\assets\img\wow\class and race (gitignored)

Next: start the model data server and set ARMORY_MODEL_BASE.
  `$env:WOW_CLIENT_DIR = '$ExtractedDir'
  `$env:PORT = '8090'
  npx --yes --package '@roboto_/wotlk-viewer-server@1.1.2' wotlk-viewer-server

See docs/armory-3d.md for the production sidecar and pruning.
"@
