<#
    Copyright (c) 2026 Nadeshiko
    Licensed under the EUPL.
    SPDX-License-Identifier: EUPL-1.2
#>
<#
.SYNOPSIS
    Seeds the local test databases with synthetic zero-dump fixtures.

.DESCRIPTION
    Applies docker/db/init/02-dev-fixtures.sql to the running local
    `db` service. The SQL creates minimal faithful account and
    characters tables when they are missing, then inserts one
    synthetic fixture account and two synthetic fixture characters.

    This works on a fresh clone where no dumps were ever imported.
    It also works on a volume that already holds imported dumps.
    There the CREATE TABLE statements do nothing, and the seed
    inserts add the fixture rows only when they are absent.

    Only row counts are printed. Account rows are never printed.

    Use -WhatIf to preview the run without changing anything.

.PARAMETER WhatIf
    Shows what would happen, without applying the fixtures.

.EXAMPLE
    .\scripts\seed-local-fixtures.ps1 -WhatIf

.EXAMPLE
    .\scripts\seed-local-fixtures.ps1

.NOTES
    Copyright (c) 2026 Nadeshiko
    Licensed under the EUPL.
    SPDX-License-Identifier: EUPL-1.2
#>
[CmdletBinding(SupportsShouldProcess = $true, ConfirmImpact = 'Low')]
param()

$ErrorActionPreference = 'Stop'

$repoRoot = Split-Path -Parent $PSScriptRoot
$fixtureSql = Join-Path $repoRoot 'docker/db/init/02-dev-fixtures.sql'
$containerSqlPath = '/tmp/02-dev-fixtures.sql'

if (-not (Test-Path -LiteralPath $fixtureSql -PathType Leaf)) {
    throw "Fixture SQL not found: $fixtureSql."
}

Push-Location $repoRoot
try {
    if ($PSCmdlet.ShouldProcess("$fixtureSql -> db (acore_auth_test, acore_characters_test)", 'Apply synthetic fixtures')) {
        # Copy the file into the container first. Piping SQL through
        # PowerShell would re-encode it line by line, and a docker cp
        # keeps the apply step byte-accurate in every shell.
        docker compose cp $fixtureSql "db:$containerSqlPath"
        if ($LASTEXITCODE -ne 0) {
            throw "Copying the fixture SQL into the db container failed with exit code $LASTEXITCODE."
        }

        try {
            # The container root password comes from its own
            # environment. This script holds no credentials.
            $mariadb = 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" < ' + $containerSqlPath
            docker compose exec -T db sh -c $mariadb
            if ($LASTEXITCODE -ne 0) {
                throw "Applying the fixture SQL failed with exit code $LASTEXITCODE."
            }
        }
        finally {
            docker compose exec -T db rm -f $containerSqlPath
        }

        Write-Host 'Applied synthetic fixtures.'
    }

    if ($PSCmdlet.ShouldProcess('row counts', 'Print fixture row counts')) {
        $countSql = @"
SELECT COUNT(*) FROM acore_auth_test.account;
SELECT COUNT(*) FROM acore_characters_test.characters;
SELECT COUNT(*) FROM acore_auth_test.account WHERE username = 'fixture_user';
SELECT COUNT(*) FROM acore_characters_test.characters c
JOIN acore_auth_test.account a ON a.id = c.account
WHERE a.username = 'fixture_user';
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