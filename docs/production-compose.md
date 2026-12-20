# Production Compose stack

Production runs two containers: php-fpm (`api/Dockerfile.prod`) behind Caddy for HTTPS. The app runs as non-root `www-data` with production Composer dependencies only and OPcache enabled. Caddy is pinned by digest. The app filesystem is read-only, with tmpfs for `/tmp` and named volumes for the status and Twig caches.

## Run it

Fill `api/.env` with production values, set `APP_DOMAIN` to your public host name and point DNS at the host.

```bash
APP_DOMAIN=wow.example.com docker compose -f docker-compose.prod.yml up -d --build
curl https://wow.example.com/healthz
curl https://wow.example.com/ready
```

`/healthz` and `/health` answer liveness. `/ready` answers only when the CMS database and core tables exist. Apply migrations before first use; see [Deployment](deployment.md#apply-migrations).

## Notes

- HTTPS at the domain root is required because session and CSRF cookies use the `__Host-` prefix.
- Caddy serves static files and sends PHP requests to php-fpm on the internal network. Port `9000` is not published.
- `caddy_data` holds certificates and keys. Back it up with the host or accept re-issuance.
- Caddy skips access logging for password reset, verify-email and OAuth callback paths.
- Both containers drop capabilities, forbid privilege escalation and limit logs to 10 MB × 3 files.
- Update by backing up, building the new image, running migrations and recreating. Roll back by restoring the previous image and backup.
- Local development uses `docker-compose.yml` plus `docker-compose.override.yml`. Never load the override in production.
