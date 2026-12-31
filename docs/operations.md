# Operations

How to upgrade, back up, restore, purge data and rotate secrets for a running instance. First-time setup lives in [Deployment](deployment.md).

Use `docker-compose.prod.yml` explicitly on production. Replace it with the development files only on a development host.

## Upgrade

1. Take a backup first.
2. Update the code on the host.
3. Build the new image:

   ```bash
   docker compose -f docker-compose.prod.yml build app
   ```

4. Apply migrations from the new image:

   ```bash
   docker compose -f docker-compose.prod.yml run --rm app php bin/migrate.php --dry-run
   docker compose -f docker-compose.prod.yml run --rm app php bin/migrate.php
   ```

   `--dry-run` lists new or changed migrations. `schema_migrations` records each applied file with its SHA-256 checksum. Migrations are forward-only and safe to re-run.

5. Recreate the app:

   ```bash
   APP_DOMAIN=$APP_DOMAIN docker compose -f docker-compose.prod.yml up -d --no-build
   ```

6. Check `/healthz`, `/health` and `/ready`, then open a signed-in page in a browser.

Existing databases start with an empty `schema_migrations` table. The first tracked migration run replays every migration once; later runs apply only new or changed files.

## Backup

The scripts write to `backups/` and require `DB_ROOT_PASSWORD`:

```bash
scripts/backup-cms.sh
```

This creates `backups/wow_cms-YYYYMMDD-HHMMSS.sql` and a `.sha256` manifest. Set `AGE_RECIPIENT` to encrypt backups with age. Verify a manifest with `sha256sum -c backups/wow_cms-YYYYMMDD-HHMMSS.sql.sha256`.

The scripts use `docker compose exec -T db`, which exists only in the local development stack. On production, adapt the dump command to your MariaDB host while keeping the manifest, encryption and restore-test rules.

Backups cover `wow_cms` only. Back up the game databases separately. Keep a copy of `APP_KEY` outside the backup; without it, encrypted settings cannot be read.

## Restore test

Test a restore on a scratch database before you need it:

```bash
scripts/restore-cms.sh backups/wow_cms-20260101-120000.sql wow_cms_restore_check
docker compose exec db mariadb -uroot -p"$DB_ROOT_PASSWORD" -e "SELECT COUNT(*) FROM wow_cms_restore_check.sessions;"
```

Encrypted backups need `AGE_IDENTITY_FILE`. Restoring over `wow_cms` requires the explicit `--confirm-production` flag. Compare counts with production, then drop the scratch database.

## Retention purge

Run the purge daily from your host scheduler:

```cron
30 3 * * * cd /srv/nadeshiko-cms && mkdir -p backups && APP_DOMAIN=cms.example.com docker compose -f docker-compose.prod.yml exec -T app php bin/purge-expired.php >> backups/purge.log 2>&1
```

The purge deletes expired tokens, sessions, rate-limit buckets and passkey challenges, plus security events, tool audit rows and expired website bans older than the cutoff. The cutoff is `--event-retention-days=<days>`, otherwise `retention.security_event_days`, otherwise 180 days. A period below one day is rejected.

Announcements and leaderboard snapshots are not purged. Rebuild snapshots with `bin/build-leaderboards.php`.

## Leaderboards and bot lists

Rebuild leaderboards after content changes and after bot-list changes:

```bash
docker compose -f docker-compose.prod.yml exec app php bin/build-leaderboards.php
```

Seed operator-confirmed bot exclusions before launch:

```bash
docker compose -f docker-compose.prod.yml exec app php bin/seed-bot-exclusions.php --dry-run
docker compose -f docker-compose.prod.yml exec app php bin/seed-bot-exclusions.php --confirm
```

Review the preview before confirming. Bot exclusions feed the online count, online player names, armory search and leaderboard builders. Which surfaces hide bots is set per surface in the Player bots settings tab; guild rosters list everyone by default.

`llm_bot_identities` is a game-mod table that mixes real players with bots, so its characters are only excluded when their account has never signed in (playerbot accounts are logged in by the world server and keep a NULL `last_login`). Account-level rows seeded from it are always retired on each run, and `--no-llm-identities` skips the source entirely. The command prints counts as JSON (`llm_characters`, `removed_llm_accounts`, `removed_llm_characters`, `removed_staff_rows`, `ahbot_accounts`, `operator_playerbots`). Server staff accounts are never excluded from any source.

## Secret rotation

- `APP_KEY`: rotating it makes stored encrypted settings unreadable. Re-enter OAuth, Turnstile and SMTP secrets in Admin settings. OAuth state and pre-auth CSRF cookies also expire. Sessions survive. Keep the old key in escrow until the change is verified.
- Database passwords: change them on the database server, update `api/.env`, recreate the app and check `/ready`.
- Turnstile secret: change it in Admin settings under Captcha, or set `TURNSTILE_SECRET_KEY` when no stored value exists.
- SMTP password: change it in Admin settings under Mail, or set `MAIL_SMTP_PASSWORD` when no stored value exists.
- OAuth secrets: change them in Admin settings for each provider, or set the environment values when no stored value exists.
- SOAP password: replace `SOAP_PASSWORD`, recreate the app and test a tool on a throwaway character.

## Logs and mail

- Application logs: `docker compose -f docker-compose.prod.yml logs app`.
- Wiring failures log only the exception class, never credentials or request bodies.
- Production Caddy skips access logging for reset, verify-email and OAuth callback paths.
- The development log mailer writes full mail bodies to `/app/var/log/mails.jsonl`. It contains live token links; never enable it in production.
- Container logs are capped at 10 MB × 3 files in production.
