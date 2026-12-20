# Local database and SOAP stub

Run these commands from the repository root.

```bash
docker compose up -d db soap-stub
docker compose ps
```

The database listens on `127.0.0.1:8936` and the SOAP stub on `127.0.0.1:17878`. Both stay on your machine.

## Local credentials

`docker-compose.override.yml` requires `DB_ROOT_PASSWORD`; it has no default. Set it in your shell or an uncommitted `.env` file.

The `wow_cms_dev` user in `docker/db/init/01-create-test-databases.sql` uses the local placeholder `dev-only-change-me`. Change it before shared use.

> [!CAUTION]
> The init SQL runs only when the data volume is empty. To rerun it, remove the volume with `docker compose down -v`. That deletes local test data.

## Synthetic fixtures

A fresh clone uses synthetic fixtures instead of game database dumps. The fixtures create a minimal schema, one synthetic account and two synthetic characters[^characters].

```powershell
.\scripts\seed-local-fixtures.ps1 -WhatIf
.\scripts\seed-local-fixtures.ps1
```

The fixture account is `fixture_user` with password `FixturePass1`. Use it only in the local test databases.

Run the fixture integration test when the app container is up:

```powershell
docker compose exec -e RUN_DB_INTEGRATION=1 app vendor/bin/phpunit tests/Integration/ZeroDumpFixturesTest.php
```

## Optional dump import

You can import full AzerothCore dumps for integration testing. Put these files in the gitignored `dumps/` directory:

- `acore_auth.sql`
- `acore_characters.sql`
- `acore_world.sql`

Preview, then run the importer:

```powershell
.\scripts\import-acore-dumps.ps1 -WhatIf
.\scripts\import-acore-dumps.ps1
```

> [!WARNING]
> The script imports into `acore_auth_test`, `acore_characters_test` and `acore_world_test`. Dumps can contain real password hashes, so never commit them. Local credentials must never point at live databases.

## SOAP stub log

```powershell
docker compose exec soap-stub cat /var/log/soap-stub/commands.log
```

[^characters]: The fixture `characters` table uses `guid` as its primary key and has no `id` or `guildid` column.
