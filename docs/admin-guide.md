# Administrator guide

Administrators manage the CMS, not the game server. Game bans, game account deletion and worldserver settings stay with the game operator.

Bootstrap the first administrator from the host shell:

```bash
docker compose exec app php bin/admin.php promote YOUR_USERNAME --by=your-name
docker compose exec app php bin/admin.php list
docker compose exec app php bin/admin.php demote YOUR_USERNAME
```

Promotion requires a verified CMS email. The last remaining administrator cannot be demoted.

## Settings at `/admin/settings`

Plain settings save directly. Secret fields are write-only: an empty field keeps the stored secret, a non-empty field replaces it, and saved secrets are never shown again. One form saves every tab. Invalid values reject the whole save and write nothing.

Tabs:

- **General:** registration, realm, home changelog, pages and header links.
- **Design:** appearance theme and design tokens.
- **Captcha:** Cloudflare Turnstile site key, secret key and expected hostname.
- **Mail:** transport (`smtp`, `sendmail`, `log` or none), SMTP settings, sender details and test mail.
- **OAuth:** enable toggles and credentials for all eleven providers.
- **Misc:** sessions, retention, player tools and cooldowns.
- **Branding:** wordmark font, wordmark image, favicon, wordmark text and alignment.

Notes:

- `realm.realmlist_host` is stored but `/connect` reads `REALMLIST_HOST` from the environment.
- The online player count toggle also shows or hides the bot-excluded online player names list (up to 48 names, with race, class and zone) on the home and status pages.
- Page toggles hide `connect`, `downloads`, `features`, `commands`, `announcements`, `changelog`, `armory`, `boards`, `tools` and `map` with a 404. The status page always stays on. Header links are toggled separately under Header links, where dragging a row reorders them.
- Sign-in switches decide who can open the Armory, the Guild roster and the Live Map: off means anyone, on means a signed-in visitor only.
- `map.show_on_status` embeds the Live Map under the online list on the realm status page. The map is only embedded there while the Live Map itself is public.
- `home.changelog_display` controls the home page changelog: `full` shows date, type, title and description, `title` shows only titles and `hidden` removes the section.
- `session.idle_seconds` and `session.absolute_seconds` override the defaults (1800 and 7200 seconds). Remember me uses a fixed 31536000-second absolute cap.
- `retention.security_event_days` sets the purge CLI default (180 days when unset).
- Player tool toggles and cooldowns are described in [Tools and SOAP](tools.md#cooldowns-and-toggles).

## Test mail

`POST /admin/settings/test-mail` sends a test message to the signed-in administrator's stored email address. Missing mail configuration returns `503 {"error":"mail_unavailable"}`.

## Player search, bans and resets

Use the admin search first, then act on the returned account ID.

- **Website ban:** `POST /admin/bans` with account ID, reason and optional expiry. Banning ends live sessions. This does not ban the game account.
- **Unban:** `POST /admin/bans/unban`.
- **Force password reset:** `POST /admin/users/force-reset` mails a reset token to the stored address.
- **Terminate sessions:** `POST /admin/users/terminate-sessions` ends live sessions and clears rate-limit buckets.
- **Character transfer:** `POST /admin/character-transfer` uses the pdump load tool. It needs target confirmation and an offline target character. Test it on a throwaway character first.

## Announcements

- Admin list and editor: `/admin/announcements`.
- The entry list shows who created each entry, and hovering a date shows the exact UTC time.
- Filter the list by patch notes or announcements; entries page at 20 per page.
- Save and delete redirect back to the list with a notice.
- Public pages: `/announcements`, `/announcements/{slug}` and `/changelog`.
- Body text is escaped first, so raw HTML is never rendered. Inline markers are then applied: `**bold**`, `*italic*` or `_italic_`, `__underline__`, `~~strikethrough~~` and `` `code` ``, with `\` escaping a marker and line breaks kept. An entry may also carry an optional footer line, shown under the body. Types are `announcement` and `changelog`. A row is public only when `published_at` is set and not in the future.

## Audit viewer

`/admin/audit` shows security events and tool audit rows. It never shows passwords, salts, verifiers, tokens or SOAP credentials.

## Boards, bots and online players

Rebuild the public boards offline:

```bash
docker compose exec app php bin/build-leaderboards.php
```

Seed operator-confirmed bot exclusions before launch:

```bash
docker compose exec app php bin/seed-bot-exclusions.php --dry-run
docker compose exec app php bin/seed-bot-exclusions.php --confirm
```

Bot exclusions come from `wow_cms.bot_excluded_accounts` and `wow_cms.bot_excluded_characters`. There is no query-time heuristic. They exclude bots from the online count, online player names, armory search and leaderboard builders. Staff accounts (`account_access.gmlevel > 0`) are excluded from leaderboards but still counted online, and the exclusion seed skips staff accounts and their characters entirely. `llm_bot_identities` mixes real players with bots, so its characters are only excluded when their account has never signed in, and account-level rows from it are always retired; `--no-llm-identities` skips it entirely. Review the initial playerbot list before seeding.

The Player bots tab in site settings controls where the lists apply: one master switch for the whole feature (off on a server that runs no player bots), plus a switch per surface for the online count and player list, the Live Map, the leaderboards, guild rosters, armory pages and search, and a signed-in account's own character list. Every switch defaults to on except the guild roster, which lists everyone by default because the bot lists have wrongly marked real players before. On the Live Map, markers made up only of bots render fainter, and bot players are marked in tooltips while the armory gate allows identities; gated maps withhold bot status too. Leaderboard changes apply at the next snapshot rebuild.

## Data export and erasure

- Players export their own data at `/profile/data-export` after step-up.
- Erasure is a host CLI, never a web endpoint: `php bin/erase-account.php <username>` for a dry run, then add `--confirm`. See [Data export and erasure](data-rights.md).
