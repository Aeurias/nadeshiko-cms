# Architecture

Nadeshiko's CMS is a server-rendered Slim 4 and Twig application in `api/`. PHP 8.6 handles requests and Twig renders the templates in `templates/`. The browser receives finished HTML.

## Request flow

`api/public/index.php` is the composition root. It builds the database connections, services and handlers, then registers routes through `api/src/App/Routes.php`.

- If database wiring fails, the app logs the exception class and registers fail-closed handlers.
- The characters database is wired separately. Its failure degrades status and character pages without disabling sign-in.
- Player tools are wired only when the characters database connects and `SOAP_ENDPOINT` is set.
- Passkey routes are wired only when all three `WEBAUTHN_*` values are set.
- OAuth providers are built only when enabled and configured.
- Security headers wrap every response.

Machine endpoints are `/healthz`, `/health`, `/ready` and `/status`. `api/openapi.yaml` documents those endpoints. Human pages cover sign-in, profile, armory, tools, announcements, boards, the Live Map, downloads, server features, server commands and legal pages.

## Trust boundaries

- The browser holds cookies and form values only.
- Caddy is the only public entry point in production. It terminates HTTPS and serves static files. PHP runs behind it over FastCGI.
- Application code, templates and secrets stay outside the public web root. Only `public/` assets are served directly.
- Database and SOAP credentials stay on the server.
- Mail carries raw token links; only token hashes are stored.
- The `acore_world` connection (armory only) is built from `DB_ACORE_WORLD_*` and falls back to the characters values. It supplies item data for the armory, and `DB_ACORE_WORLD_NAME` is also used for the optional item-name lookup on the characters connection.

## Databases

The CMS owns `wow_cms`. Migrations in `api/database/` are forward-only and safe to re-run with `php bin/migrate.php`. The schema works on MariaDB 11.8 and MySQL 8.0.

| Database | CMS access | Purpose |
| --- | --- | --- |
| `wow_cms` | Full rights on the CMS schema | Sessions, tokens, rate limits, accounts, security events, OAuth, passkeys, settings, admin grants, announcements, bans, bot lists, tool audit and leaderboard snapshots. |
| `acore_auth` | Narrow column rights on `account` and read on `account_access` | SRP6 salt and verifier, account creation, password rotation and email sync. |
| `acore_characters` | `SELECT` only | Characters, armory, guilds, achievements, online count, mail, recovery items and leaderboard builds. Optional `acore_world.item_template` lookup for mail item names. |

The CMS never writes to `acore_characters`. Game mutations go through SOAP. Cross-database references are plain copied IDs, so export and erasure must search every CMS table.

## Authentication

- Sign-in uses SRP6 verification against `acore_auth.account`.
- Login checks CSRF, Turnstile and rate limits before account lookup.
- Registration creates the game account immediately, stores the CMS email and sends a verification link when mail is configured. A taken username gets the same response as a new account.
- Verification links consume on POST; the GET page only checks the token.
- Existing game accounts use `/auth/claim` to keep their salt and verifier and set a verified email.
- Password reset consumes the token atomically before saving the new verifier and revokes all sessions.
- Password change verifies the current password, rotates the verifier and keeps the current session with a rotated CSRF token.

## Sessions and tokens

Sessions are opaque and server-side. The database stores only hashed tokens.

- Defaults: 30 minutes idle, 2 hours absolute, 1 year absolute with Remember me.
- `session.idle_seconds` and `session.absolute_seconds` settings override the idle and absolute defaults.
- Pre-authentication CSRF uses a signed double-submit cookie.
- Password reset tokens live for 30 minutes; email verification tokens for 24 hours.
- OAuth state lives for 600 seconds; passkey challenges for 300 seconds.

## Pages and features

- Profile pages show characters, sessions, security activity, passkeys, sign-in methods and data export.
- Armory visibility comes from `armory.visibility`: `public`, `signed_in` (default) or `allowlist`.
- `/status` probes auth and world ports, counts online characters (minus bot exclusions while the Player bots tab hides them online) and caches the result for 60 seconds. `/status.json` is count-only.
- `/map` projects online characters onto the Azeroth, Outland and Northrend map sheets from their stored map, zone and position. The page is a small shell; marker data comes from `/map/data.json` as compact tuples with interned race, class and zone names, refreshed in place every 60 seconds while viewed. Our own WebGL2 renderer (`frontend/world-map/`, bundled to `public/assets/js/world-map.js`) draws the Azeroth WebP tile pyramid or the Outland and Northrend sheets and every marker on one canvas, with client-side clustering per zoom level and a lazily built DOM tooltip. It can also appear on `/status` (`map.show_on_status`).
- Leaderboards are offline snapshots built by `bin/build-leaderboards.php` into `wow_cms.leaderboard_snapshots`.
- Announcements and changelog entries live in the CMS.
- Player tools use `SoapGateway` and a fixed command allowlist. Ownership is checked before any command is built.

## Mail

Account mail uses stored `mail.*` settings with environment values as fallback. Supported transports are `smtp`, `sendmail`, `log` (development only) and `null` (discard).

## Deployment shape

- Development: `docker-compose.yml` plus `docker-compose.override.yml` (PHP built-in server, MariaDB, SOAP stub and Mailpit).
- Production: `docker-compose.prod.yml` (php-fpm behind Caddy, read-only app filesystem, tmpfs `/tmp`, named caches and log limits).

See [Deployment](deployment.md) and [Production Compose](production-compose.md).

## Supported baseline

- Game server: AzerothCore for WotLK 3.3.5a, pinned fork commit `092e9ba6ff8dc6d861dddd1f31baa9d404381a85`.
- Client: World of Warcraft 3.3.5a, build 12340.
- PHP dependencies are pinned by `api/composer.lock`.
