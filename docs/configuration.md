# Configuration

The example file `api/.env.example` lists the available environment variables. Production Compose requires a filled `api/.env`. Local Compose reads `api/.env.example` first, then `api/.env` when present.

Stored admin settings override matching environment values once saved.

## Application

| Variable | Purpose |
| --- | --- |
| `APP_ENV` | `local` or `dev` shows detailed errors. `production` enables fail-closed checks. Other values hide errors but do not enable production checks. |
| `APP_KEY` | Signs CSRF cookies, OAuth state and encrypted settings. Production requires at least 32 random bytes. Keep a copy separate from backups. |
| `APP_URL` | Public site address, for example `https://wow.example.com`. Required in production. |
| `ASSET_VERSION` | Optional override for the `?v=` asset URL version. Empty uses the newest bundled asset modification time; set this when deployment post-processes the served files after the image build. |
| `REALMLIST_HOST` | Host shown on `/connect`. Empty falls back to the example. |
| `REALM_HOST` | Host probed for realm status. Defaults to `127.0.0.1` in the container. |
| `DOWNLOAD_URL` | Optional client download link on the home page. When the downloads page is enabled, set it to `/downloads` to link there. |
| `SOURCE_REPO_URL` | Source address shown on `/licence`. Defaults to the project repository. |
| `STATUS_CACHE_DIR` | Status cache directory. Defaults to `/app/var/log/status-cache`. |
| `TWIG_CACHE_DIR` | Twig cache directory. Production sets `/app/var/log/twig`. |
| `THEME_DIR` | Optional template overlay directory. See [Extending](extending.md). |
| `MODULES_DIR` | Optional module overlay directory. See [Extending](extending.md). |
| `BRANDING_DIR` | Writable directory for uploaded branding files. |
| `HOME_HERO_IMAGE`, `HOME_INFO_IMAGE`, `HOME_SERVER_INFO` | Home page images and server facts. |
| `APP_DOMAIN` | Public host name used by production Compose and Caddy. Not read by PHP. |

## Databases

Use a separate least-privilege user for each database in production.

| Variable | Purpose |
| --- | --- |
| `DB_CMS_HOST`, `DB_CMS_PORT`, `DB_CMS_NAME`, `DB_CMS_USER`, `DB_CMS_PASS` | Connection for `wow_cms`. Production requires an explicit host and user; set the password for your database user. |
| `DB_PERSISTENT` | Set to `1` to reuse database connections across requests instead of paying a handshake on every page. Off by default: a reused connection keeps request state, so a leftover transaction is rolled back when it is handed out again. Enable it only when your PHP-FPM workers are long-lived. |
| `DB_ACORE_AUTH_HOST`, `DB_ACORE_AUTH_PORT`, `DB_ACORE_AUTH_NAME`, `DB_ACORE_AUTH_USER`, `DB_ACORE_AUTH_PASS` | Connection for `acore_auth`. Production requires explicit host, user and password. |
| `DB_ACORE_CHARACTERS_HOST`, `DB_ACORE_CHARACTERS_PORT`, `DB_ACORE_CHARACTERS_NAME`, `DB_ACORE_CHARACTERS_USER`, `DB_ACORE_CHARACTERS_PASS` | Connection for `acore_characters`. Production requires explicit host, user and password. |
| `DB_ACORE_WORLD_NAME` | World database name for the armory's item lookups. `DB_ACORE_WORLD_HOST`, `DB_ACORE_WORLD_PORT`, `DB_ACORE_WORLD_USER` and `DB_ACORE_WORLD_PASS` split it onto its own credentials; unset, they fall back to the characters connection values. |
| `ARMORY_DBC_CACHE_DIR` | Directory for the armory DBC cache. Defaults to a private folder under the system temp directory; point it at a persistent volume in production. The cache is only used when the directory is owned by the PHP user and private to it; on Windows the permission check always fails, so local runs re-parse the files on every request. |
| `ARMORY_MODEL_BASE` | Origin of the armory 3D model data server. Defaults to `http://127.0.0.1:8090` in `local`/`dev` only; set it in production. It also feeds the content security policy. |
| `ARMORY_REALM_NAME`, `ARMORY_REALM_ID` | Realm label and id shown on the armory pages. The id also selects which `account_access` rows hide game master characters, so it must match the realm's id. |
| `DB_INDEXES_HOST`, `DB_INDEXES_PORT`, `DB_INDEXES_USER`, `DB_INDEXES_PASSWORD` | Shared fallback values for local development. Do not use shared credentials in production. |

The `*_PASSWORD` names are accepted as fallbacks by `ConnectionFactory`.

## Sessions

Session lifetimes are set by `SessionService` constants and can be overridden by admin settings:

- Idle timeout: `1800` seconds (30 minutes), sliding on activity.
- Absolute timeout: `7200` seconds (2 hours).
- Remember me: `31536000` seconds (1 year) absolute.

Idle expiry always wins. The `SESSION_*` environment variables in `.env.example` are reserved and have no effect.

## Turnstile and rate limits

| Variable | Purpose |
| --- | --- |
| `TURNSTILE_SITE_KEY` | Public site key for the widget. Stored `turnstile.site_key` wins when set. |
| `TURNSTILE_SECRET_KEY` | Server secret for Cloudflare verification. Stored `turnstile.secret_key` wins when set. An empty secret disables the CAPTCHA check. |
| `TURNSTILE_EXPECTED_HOSTNAME` | Host name required in the Cloudflare response. Stored `turnstile.expected_hostname` wins when set. Required in production. |
| `RATE_LIMIT_ENABLED` | Must be `1` in production. `0` is a wiring error there. |
| `TRUSTED_PROXIES` | Comma-separated proxy IPs or IPv4 CIDR ranges allowed to set the client IP through `X-Forwarded-For`. Empty trusts no proxy. |

## Mail

Stored `mail.*` settings override these values per field.

| Variable | Purpose |
| --- | --- |
| `MAIL_TRANSPORT` | `smtp`, `sendmail`, `log` (development only), or empty/`null` for the discarding mailer. Unknown values throw a wiring error. |
| `MAIL_SMTP_HOST`, `MAIL_SMTP_PORT`, `MAIL_SMTP_ENCRYPTION`, `MAIL_SMTP_USERNAME`, `MAIL_SMTP_PASSWORD` | SMTP connection. Port defaults are `587` for `tls`, `465` for `ssl` and `25` for `none`. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Sender address and display name. |
| `MAIL_SENDMAIL_DSN` | DSN for `sendmail`. Defaults to `sendmail://default`. |
| `MAIL_ASSET_BASE`, `MAIL_AVATAR_URL` | Base URL and avatar for themed mail. |
| `MAIL_*_COLOR`, `MAIL_BRAND_FONT_STACK`, `MAIL_BRAND_FONT_URL` | Themed mail colours and font. |

Hosted mail APIs such as Mailgun or Postmark are not implemented. Use SMTP.

## SOAP player tools

| Variable | Purpose |
| --- | --- |
| `SOAP_ENDPOINT` | Worldserver SOAP address. Empty disables player tool routes. |
| `SOAP_USERNAME`, `SOAP_PASSWORD` | SOAP credentials. |

## OAuth and Steam

A provider is enabled only when its required values are present, `APP_URL` is set for OAuth 2.0 providers, and the stored `oauth.<provider>.enabled` value is not `0`. Stored settings win over environment values.

| Provider | Variables |
| --- | --- |
| Google | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` |
| GitHub | `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET` |
| Discord | `DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET` |
| Facebook | `FACEBOOK_CLIENT_ID`, `FACEBOOK_CLIENT_SECRET` |
| X | `X_CLIENT_ID`, `X_CLIENT_SECRET` |
| LinkedIn | `LINKEDIN_CLIENT_ID`, `LINKEDIN_CLIENT_SECRET` |
| GitLab | `GITLAB_CLIENT_ID`, `GITLAB_CLIENT_SECRET` |
| Bitbucket | `BITBUCKET_CLIENT_ID`, `BITBUCKET_CLIENT_SECRET` |
| Slack | `SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET` |
| Authentik | `AUTHENTIK_ISSUER_URL`, `AUTHENTIK_CLIENT_ID`, `AUTHENTIK_CLIENT_SECRET` |
| Steam | `STEAM_REALM`, `STEAM_RETURN_TO` |

OAuth redirect address: `APP_URL` plus `/auth/oauth/<provider>/callback`. Steam uses `STEAM_RETURN_TO` and needs no client secret.

## Passkeys

Set all three values or passkey routes are not wired:

- `WEBAUTHN_RP_ID`: public host name.
- `WEBAUTHN_RP_NAME`: display name.
- `WEBAUTHN_ORIGIN`: expected origin, for example `https://wow.example.com`.

## Local scripts

- `DB_ROOT_PASSWORD`: required by `docker-compose.override.yml` and the local backup and restore scripts.
- `AGE_RECIPIENT`: age public key used by `scripts/backup-cms.sh`.
- `AGE_IDENTITY_FILE`: age identity file used by `scripts/restore-cms.sh`.

## Admin settings

Administrators manage settings at `/admin/settings`. Plain values are stored in `site_settings`. Secret values are encrypted with `APP_KEY` and shown only as configured or not configured. One form saves every tab; invalid values reject the whole save.

Settings that change live behaviour:

- General: `registration_enabled` closes registration.
- Home changelog: `home.changelog_display` controls the home page changelog: `full` shows date, type, title and description, `title` shows only titles and `hidden` removes the section.
- Realm: `realm.name`, `realm.display_name`, `realm.game_version`, `home.tagline`, probe ports, status cache lifetime and `realm.show_online_count`.
- Pages: `pages.connect_enabled`, `pages.downloads_enabled`, `pages.features_enabled`, `pages.commands_enabled`, `pages.announcements_enabled`, `pages.changelog_enabled`, `pages.armory_enabled`, `pages.boards_enabled`, `pages.tools_enabled` and `pages.map_enabled`.
- Header links: `nav.connect_link`, `nav.downloads_link`, `nav.features_link`, `nav.commands_link`, `nav.armory_link`, `nav.boards_link`, `nav.changelog_link` and `nav.map_link`, plus `nav.order` for the link order (drag the rows in the admin form).
- Map: `map.show_on_status` embeds the Live Map on the realm status page, and `map.visibility` (`signed_in` by default; set `public` to open it) decides who may open it.
- Captcha: `turnstile.site_key`, `turnstile.secret_key` and `turnstile.expected_hostname`.
- Mail: `mail.transport`, SMTP fields, sender fields and the test-mail action.
- OAuth: `oauth.<provider>.*` for all eleven providers.
- Sessions and retention: `session.idle_seconds`, `session.absolute_seconds` and `retention.security_event_days`.
- Player tools: enable toggles and cooldowns in [Tools and SOAP](tools.md#cooldowns-and-toggles).
- Appearance, design tokens and branding: theme, colours, wordmark text, alignment and uploaded files.
- Armory: `armory.visibility` for the character pages, and `armory.guild_visibility` for the guild roster (it falls back to `armory.visibility` when unset). Each is `public` or `signed_in`. A legacy `allowlist` value is treated as `signed_in`.
- Game master hiding: the armory character page hides accounts with `account_access.gmlevel > 0` for the realm in `ARMORY_REALM_ID` (plus realm `-1`). Guild rosters and online lists do not filter staff, by design: a staff account in a guild is still a playable account.
- Player bots: `bots.enabled` is the master switch for bot filtering (off on a server that runs no player bots, so no bot filtering runs anywhere). `bots.hide_online`, `bots.hide_map`, `bots.hide_leaderboards`, `bots.hide_guild`, `bots.hide_armory` and `bots.hide_profile` each decide whether bots are hidden on that surface. Every switch defaults to on except the guild roster, which lists everyone by default because the bot lists have wrongly marked real players before. On the Live Map, markers made up only of bots render fainter, and bot players are marked in tooltips while the armory gate allows identities; gated maps withhold bot status too. Leaderboard changes apply at the next snapshot rebuild.

Stored settings with no current consumer:

- `realm.realmlist_host`: `/connect` reads `REALMLIST_HOST` from the environment.
