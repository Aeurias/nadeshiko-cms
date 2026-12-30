# Production Compose stack

Production runs php-fpm (`api/Dockerfile.prod`) behind Caddy for HTTPS, with one-shot `assets` and `minify` services on each start. The `assets` service copies the static files from the current image into a named volume, and `minify` minifies the engine CSS in that volume before Caddy starts. The app runs as non-root `www-data` with production Composer dependencies only and OPcache enabled. Caddy is pinned by digest. The app filesystem is read-only, with tmpfs for `/tmp` and named volumes for the status and Twig caches.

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
- Caddy serves static files from the refreshed `public_files` volume and sends PHP requests to php-fpm on the internal network. Port `9000` is not published.
- Minification runs at deployment, not in the image build, so the repository keeps readable CSS source. Set `ASSET_VERSION` in `api/.env` when a deployment changes the served files without changing the image version.
- Caddy compresses `application/octet-stream` as well as text, fonts and JSON, covering the armory model data server files.
- The `assets` service refreshes the served volume from the image's `public/` folder. Generate client art (class and race icons, armory icons, DBC exports and map tiles) in the checkout on the build host before the image build, because the gitignored output is copied into the image from `public/`; see [Deployment](deployment.md#generate-client-art).
- `caddy_data` holds certificates and keys. Back it up with the host or accept re-issuance.
- Caddy skips access logging for password reset, verify-email and OAuth callback paths.
- Both containers drop capabilities, forbid privilege escalation and limit logs to 10 MB × 3 files.
- Update by backing up, building the new image, running migrations and recreating. Roll back by restoring the previous image and backup.
- Local development uses `docker-compose.yml` plus `docker-compose.override.yml`. Never load the override in production.
