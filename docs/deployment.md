# Deployment

Deploy Nadeshiko's CMS on a Linux host you control. Put Caddy in front of the php-fpm application, serve HTTPS at your public host name, and connect to MariaDB or MySQL with least-privilege users.

Production uses `docker-compose.prod.yml`. Development uses `docker-compose.yml` plus `docker-compose.override.yml`. Never load the development override in production.

## Requirements

- A Linux host with Docker Engine and Docker Compose v2.
- `git`.
- DNS records for your public host name pointing to the host.
- Ports `80` and `443` open for Caddy.
- A MariaDB or MySQL server holding `wow_cms`, `acore_auth` and `acore_characters`.
- A Cloudflare Turnstile site key and secret key pair.
- `APP_DOMAIN` set to your public host name (no scheme, no port).

## Prepare the environment file

```bash
cp api/.env.example api/.env
chmod 600 api/.env
```

Fill in at least these values:

| Variable | Production value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_KEY` | At least 32 random bytes, for example `openssl rand -hex 32`. Back it up separately from database backups. |
| `APP_URL` | `https://<your-public-host-name>` |
| `TURNSTILE_EXPECTED_HOSTNAME` | `<your-public-host-name>` |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | One Cloudflare widget pair. |
| `MAIL_TRANSPORT`, `MAIL_SMTP_HOST`, `MAIL_FROM_ADDRESS` | A working delivery path. Registration verification and first-admin promotion require real mail. |
| `MAIL_SMTP_USERNAME`, `MAIL_SMTP_PASSWORD` | SMTP credentials when your relay requires authentication. |
| `DB_CMS_HOST`, `DB_CMS_USER`, `DB_CMS_PASS` | CMS database connection. |
| `DB_ACORE_AUTH_HOST`, `DB_ACORE_AUTH_USER`, `DB_ACORE_AUTH_PASS` | Auth database connection. |
| `DB_ACORE_CHARACTERS_HOST`, `DB_ACORE_CHARACTERS_USER`, `DB_ACORE_CHARACTERS_PASS` | Characters database connection. |
| `RATE_LIMIT_ENABLED` | `1`. |
| `TRUSTED_PROXIES` | Only the Caddy peer addresses in your network. |

Optional values include SOAP, OAuth, Steam, WebAuthn, `REALMLIST_HOST`, `REALM_HOST`, `THEME_DIR`, `MODULES_DIR` and `BRANDING_DIR`. Stored admin settings override matching environment values. Mail is not optional for a deployment that needs email verification, password reset or the first administrator.

Production wiring fails closed when database hosts or users are missing, when auth or characters passwords are missing, when `APP_URL` or `TURNSTILE_EXPECTED_HOSTNAME` is empty, or when `APP_KEY` is shorter than 32 characters. See [Configuration](configuration.md).

## Create database users

Create three separate users. Replace every placeholder before running the SQL. Never put real passwords in tickets, issues or commits.

```sql
CREATE DATABASE IF NOT EXISTS wow_cms
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER '<cms-db-user>'@'<db-client-host>'
  IDENTIFIED BY '<strong-unique-password>';
GRANT ALL PRIVILEGES ON wow_cms.* TO '<cms-db-user>'@'<db-client-host>';

CREATE USER '<auth-db-user>'@'<db-client-host>'
  IDENTIFIED BY '<strong-unique-password>';
GRANT SELECT (id, username, salt, verifier, email, reg_mail, last_login)
  ON acore_auth.account TO '<auth-db-user>'@'<db-client-host>';
GRANT INSERT (username, salt, verifier)
  ON acore_auth.account TO '<auth-db-user>'@'<db-client-host>';
GRANT UPDATE (salt, verifier)
  ON acore_auth.account TO '<auth-db-user>'@'<db-client-host>';
GRANT UPDATE (email)
  ON acore_auth.account TO '<auth-db-user>'@'<db-client-host>';
GRANT SELECT (id, gmlevel, RealmID) ON acore_auth.account_access
  TO '<auth-db-user>'@'<db-client-host>';

CREATE USER '<characters-db-user>'@'<db-client-host>'
  IDENTIFIED BY '<strong-unique-password>';
GRANT SELECT ON acore_characters.characters TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.guild_member TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.guild TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.character_achievement TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.mail TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.mail_items TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.recovery_item TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_world.item_template TO '<characters-db-user>'@'<db-client-host>';
-- The armory reads these too (equipment, talents, glyphs, stats).
GRANT SELECT ON acore_characters.character_inventory TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.item_instance TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.character_talent TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.character_glyphs TO '<characters-db-user>'@'<db-client-host>';
GRANT SELECT ON acore_characters.character_stats TO '<characters-db-user>'@'<db-client-host>';
-- The armory reads staff account ids through the auth connection to
-- hide game master characters. The default auth user already holds
-- this grant (see above); a dedicated armory user needs it too.
GRANT SELECT (id, gmlevel, RealmID) ON acore_auth.account_access
  TO '<auth-db-user>'@'<db-client-host>';
```

Pin `<db-client-host>` to the container source address where your database server allows it. Never expose the database port to the internet.

The CMS has no `DELETE` grant on `acore_auth` and no write grant on `acore_characters`. The optional bot bootstrap reads `llm_bot_identities` and `_ahbot_accts` from `acore_characters`, plus `account.last_login` from `acore_auth` to avoid excluding characters on accounts people have signed in to. Adjust the optional `acore_world.item_template` grant to your schema.

## First deploy

```bash
git clone YOUR_REPOSITORY_URL realm-cms
cd realm-cms
```

Fill `api/.env`, then start the production stack:

```bash
export APP_DOMAIN=wow.example.com
docker compose -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.prod.yml ps
```

Always name `docker-compose.prod.yml`; never use a bare `docker compose up` in production.

## Generate client art

The repository does not ship game art. Generate your own player icons, armory data and world maps from your World of Warcraft 3.3.5a client and keep the output out of Git:

- Player class and race icons, armory icons, DBC exports and world map tile pyramids: run `scripts/setup-client-data.ps1 -Client "C:\World of Warcraft"` from Windows PowerShell on a host with the client, Node.js 22 or newer, Python with Pillow, NumPy and SciPy, and .NET 8. The wrapper requires Windows PowerShell and the Windows client paths. It extracts the client once, runs the armory export and the map renderer, and writes `public/assets/armory/icons`, `public/assets/img/wow/class`, `public/assets/img/wow/race`, `api/resources/armory/dbc` and `public/assets/img/maps/`; all of them are gitignored. Use `-SkipArmory` or `-SkipMaps` to run one side, and `-Maps az,northrend` to render a subset of maps. See [Armory 3D viewer](armory-3d.md) and [World map rendering](map-rendering.md) for the individual steps and cross-platform renderer options.

The production stack builds its image from the checkout and its `assets` service copies `public/` into the served volume, so generate the art in the checkout on the build host before `docker compose -f docker-compose.prod.yml up -d --build`. The gitignored output folders are still included in the Docker build context. Repeat the generation on a fresh clone or provide the folders from a persistent volume; otherwise icons are missing and the map has no fallback image. Never commit generated client art. Keep the client archives on storage independent of the realm and website hosting accounts.

## Apply migrations

```bash
docker compose -f docker-compose.prod.yml exec app php bin/migrate.php --dry-run
docker compose -f docker-compose.prod.yml exec app php bin/migrate.php
```

Migrations are forward-only and safe to re-run. `schema_migrations` records each applied file and its SHA-256 checksum. Take a backup before migrating an existing deployment. See [Operations](operations.md#backup).

## Verify the deployment

```bash
curl https://wow.example.com/healthz
curl https://wow.example.com/health
curl https://wow.example.com/ready
curl https://wow.example.com/status
docker compose -f docker-compose.prod.yml logs --tail=100 app
```

- `/healthz` and `/health` return `200 {"status":"ok"}`.
- `/ready` returns `200 {"status":"ready"}` when the CMS database and core tables exist.
- `/status` returns the status payload even when degraded.
- Logs must not show `database wiring unavailable`.

Open one signed-in page in a browser, for example `/profile/security-activity`.

## Create the first administrator

Register an account at `/auth/register`, verify its email, then promote it:

```bash
docker compose -f docker-compose.prod.yml exec app php bin/admin.php promote YOUR_USERNAME --by=your-name
docker compose -f docker-compose.prod.yml exec app php bin/admin.php list
```

Promotion requires a verified CMS email, so configure working SMTP before registering and use the verification link. A deployment with `MAIL_TRANSPORT` empty or set to `log` cannot complete this step. The last remaining administrator cannot be demoted. Do not promote accounts with ad-hoc SQL.

## Caddy and cookies

`docker/caddy/Caddyfile.prod` serves static files, sends PHP requests to `app:9000` and skips access logging for token-bearing reset, verify-email and OAuth callback paths.

HTTPS at the domain root is required. Session and CSRF cookies use the `__Host-` prefix, which requires `Secure`, `Path=/` and no `Domain` attribute. Do not mount the site under a sub-path.

## Update and roll back

1. Take a backup.
2. Pull the new code and check `api/database/` for new migrations.
3. Rebuild and recreate:

   ```bash
   APP_DOMAIN=$APP_DOMAIN docker compose -f docker-compose.prod.yml up -d --build
   ```

4. Apply migrations with `php bin/migrate.php`.
5. Verify `/ready` and a signed-in page.

Migrations have no down steps. Roll back by restoring the pre-upgrade backup together with the previous code.

## Backups in production

`scripts/backup-cms.sh` and `scripts/restore-cms.sh` target the local `db` service. On a production host, adapt the dump and restore commands to your MariaDB server.

- Back up `wow_cms`; back up the game databases with your realm backup process.
- Keep a SHA-256 manifest with every backup.
- Encrypt backups with `age` before they leave the host.
- Test restore on a scratch database first.
- Back up `APP_KEY` separately from the dump.

## Optional checks before launch

Prove the optional flows on your own host: Turnstile, passkeys, OAuth and Steam sign-in and linking, SMTP delivery and each player tool. See [Security](security.md), [Integrations](integrations.md) and [SOAP command support](spike-matrix.md).
