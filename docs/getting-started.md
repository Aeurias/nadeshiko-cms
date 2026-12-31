# Get started locally

Run the development stack in containers. There is no host-native workflow for PHP, MariaDB or the web server.

The local stack uses synthetic test databases and needs no game database dumps.

## Prerequisites

- Docker Desktop or Docker Engine with Docker Compose v2.
- A shell with `DB_ROOT_PASSWORD` set for the local database.

## Start the stack

From the repository root:

```bash
cp api/.env.example api/.env
```

In `api/.env`, set the local development database user:

```dotenv
DB_INDEXES_USER=wow_cms_dev
DB_INDEXES_PASSWORD=dev-only-change-me
```

Local Compose uses the synthetic `acore_auth_test`, `acore_characters_test` and `acore_world_test` databases by default, and supplies a fixed development-only `APP_KEY`. Do not reuse either value in production.

Then start the containers:

```bash
export DB_ROOT_PASSWORD=localdev-only-change-me   # PowerShell: $env:DB_ROOT_PASSWORD='localdev-only-change-me'
docker compose up -d
docker compose ps
```

The local services are:

| Service | Address | Purpose |
| --- | --- | --- |
| `app` | `http://127.0.0.1:8910` | PHP application and web server. |
| `db` | `127.0.0.1:8936` | MariaDB 13.1 with synthetic fixtures. |
| `soap-stub` | `http://127.0.0.1:17878` | Logs SOAP commands and returns canned replies. |
| `mailpit` | `http://127.0.0.1:8025` | Captures outgoing mail. SMTP listens on port `1025`. |

All ports bind to loopback only.

## Migrate and check health

Apply the CMS migrations:

```bash
docker compose exec app php bin/migrate.php --dry-run
docker compose exec app php bin/migrate.php
```

Check the site:

```bash
curl http://127.0.0.1:8910/healthz
curl http://127.0.0.1:8910/ready
```

- `/healthz` and `/health` return `200 {"status":"ok"}`.
- `/ready` returns `200 {"status":"ready"}` when the CMS database and core tables are available.

If the database volume already exists, fixture SQL does not run again. Apply it on demand with `.\scripts\seed-local-fixtures.ps1` (PowerShell).

## Create the first administrator

Open `http://127.0.0.1:8910/auth/register` and register an account. With no Turnstile keys, the CAPTCHA check is disabled for local use.

Verify the email, then promote the account:

```bash
docker compose exec app php bin/admin.php promote YOUR_USERNAME --by=your-name
docker compose exec app php bin/admin.php list
```

Promotion requires a verified CMS email. After the first administrator exists, promote another with `--force`. The last remaining administrator cannot be demoted.

## Optional local features

Set values in `api/.env` and recreate the app container with `docker compose up -d app`. Stored admin settings override environment values.

- Mail: use `MAIL_TRANSPORT=smtp`, `MAIL_SMTP_HOST=mailpit`, port `1025` and encryption `none`. Or use `MAIL_TRANSPORT=log` outside production to write mail to `/app/var/log/mails.jsonl`; this file contains live token links and must be treated as secret.
- Player tools: set `SOAP_ENDPOINT=http://soap-stub:7878/` with empty credentials.
- Passkeys: set `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME` and `WEBAUTHN_ORIGIN` together. The origin must match the browser address.
- Turnstile: set a test key pair in `api/.env` or in Admin settings.

## Run the quality checks

Run these in the app container:

```bash
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/phpunit
docker compose exec app vendor/bin/deptrac analyse --no-cache --no-progress
```

See [Development](development.md) for the full quality gate list and standards.

## Stop the stack

```bash
docker compose down
```

Add `-v` only when you want to delete the local database and stub volumes.
