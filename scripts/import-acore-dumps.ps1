<#
.SYNOPSIS
    Imports AzerothCore dumps into the local test databases.

.DESCRIPTION
    Reads exactly three dump files from the gitignored dumps
    directory at the repository root and imports each one into
    its matching test database in the local `db` service.

    WARNING: dumps contain real salt and verifier password
    hashes. Treat every dump file as sensitive. Never commit
    them. You may delete them after a successful import.

    Use -WhatIf to preview the imports without running them.

.PARAMETER WhatIf
    Shows what would happen, without importing anything.

.EXAMPLE
    .\scripts\import-acore-dumps.ps1 -WhatIf
#>
[CmdletBinding(SupportsShouldProcess = $true, ConfirmImpact = 'High')]
param()

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
$dumpsDir = Join-Path $repoRoot 'dumps'

# Dump file name to local test database name.
$imports = [ordered]@{
    'acore_auth.sql'       = 'acore_auth_test'
    'acore_characters.sql' = 'acore_characters_test'
    'acore_world.sql'      = 'acore_world_test'
}

if (-not (Test-Path -LiteralPath $dumpsDir -PathType Container)) {
    throw "Dumps directory not found: $dumpsDir. Create it and place the three dump files there first."
}

$missing = @()
foreach ($fileName in $imports.Keys) {
    $path = Join-Path $dumpsDir $fileName
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
        $missing += $fileName
    }
}
if ($missing.Count -gt 0) {
    throw "Missing dump file(s) in ${dumpsDir}: $($missing -join ', '). Expected exactly three files: $($imports.Keys -join ', ')."
}

Push-Location $repoRoot
try {
    foreach ($fileName in $imports.Keys) {
        $database = $imports[$fileName]
        if ($PSCmdlet.ShouldProcess("$fileName -> $database", 'Import dump')) {
            # The container root password comes from its own
            # environment. This script holds no credentials.
            # The dumps directory is bind-mounted read-only at
            # /dumps in the db container. Read the dump there so
            # the import stays byte-accurate and fast. Piping the
            # file through PowerShell would re-encode it line by
            # line and could corrupt non-ASCII data.
            $mariadb = 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" ' + $database + ' < /dumps/' + $fileName
            docker compose exec -T db sh -c $mariadb
            if ($LASTEXITCODE -ne 0) {
                throw "Import of $fileName into $database failed with exit code $LASTEXITCODE."
            }
            Write-Host "Imported $fileName into $database."
        }
    }

    if ($PSCmdlet.ShouldProcess('row counts', 'Print accounts and characters counts')) {
        $countSql = @"
SELECT 'accounts', COUNT(*) FROM acore_auth_test.account;
SELECT 'characters', COUNT(*) FROM acore_characters_test.characters;
"@
        $countSql | docker compose exec -T db sh -c 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N'
        if ($LASTEXITCODE -ne 0) {
            throw "Row count query failed with exit code $LASTEXITCODE."
        }
    }
}
finally {
    Pop-Location
}
