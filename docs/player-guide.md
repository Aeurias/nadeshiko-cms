# Player guide

This guide covers what a signed-in player can do on the site.

## Register, verify and claim

- Create a game account at `/auth/register`. Usernames are 1 to 17 code points. New passwords are 12 to 16 code points with no `:` or control characters. Breached passwords are refused when screening is available.
- Registration sends a verification link when mail is configured. A taken username gets the same response as a new account. Several game accounts can verify the same email address.
- Open the email link and confirm on the verification page. The link is valid for 24 hours.
- Existing game accounts sign in first, then claim the account at `/auth/claim`. Claiming keeps the game salt and verifier and sets a verified email before profile pages and tools unlock.
- Forgotten passwords start at `/auth/password/forgot`. Reset links are valid for 30 minutes and can be used once. A successful reset signs out all sessions.

## Sign in and linked accounts

- Password sign-in is at `/auth/login`. Sessions expire after 30 minutes idle and 2 hours absolute. Tick 'Remember me' for a 1-year absolute session; idle expiry still applies.
- Manage passkeys at `/profile/passkeys`: add, rename and revoke behind step-up. Passkey routes require HTTPS and WebAuthn configuration.
- OAuth buttons appear only for enabled and configured providers. Link a provider from your signed-in profile with a password session. Linking never happens automatically by email. Unlinking refuses to remove your last sign-in factor. Steam returns no email, so link Steam from a password session first.

## Profile

- `/profile/characters`: your characters with name, level, class and race.
- `/profile/security-activity`: sign-in history and security events.
- `/profile/sessions`: active sessions. Revoke one or all others after step-up.
- `/profile/passkeys`: manage passkeys.
- `/profile/sign-in-methods`: linked OAuth and Steam identities.
- `/auth/password/change`: change your password. This rotates the game verifier and signs out other sessions.
- `/profile/email`: change your verified email. This syncs `acore_auth.email` and notifies both addresses when mail is configured.
- `/profile/data-export`: download your data after step-up. See [Data export and erasure](data-rights.md).

## Armory, boards and status

- `/armory/search` searches characters and guilds. Search has a minimum length, excludes listed bots while the Player bots tab hides them on armory pages and is rate limited. Visibility comes from `armory.visibility`: `public`, `signed_in` (default) or `allowlist`.
- `/armory/character/{guid}` shows level, class, race, guild and achievements.
- `/armory/guild/{guildId}` shows the roster with rank, level and class.
- `/boards` shows offline leaderboard snapshots: level, achievements, raid progression and guild depth, top 100 per board, with guild names resolved.
- `/status` shows realm status. `/status.json` returns `auth_up`, `world_up`, `online_count` and `checked_at` without character names. When the online player count is on, the home and status pages also list up to 48 online player names with race, class and zone, excluding listed bots while the Player bots tab hides them online.
- `/map` shows online players on the Azeroth, Outland and Northrend map sheets by their in-game position, refreshed every 60 seconds while open. Hover a dot for name, level, race, class and zone. Rest the pointer on a grouped dot, or click it, to open its player list and pick a character. Zoom smoothly with the buttons or mouse wheel from 100% to 600%, and drag to pan. Drag a rectangle with the right mouse button to zoom straight to that area, and middle-click the map to reset the zoom. Keyboard users can pan and zoom with the arrow keys and `+` and `-` while the map is focused, and every player is reachable through the Players on this map list.
- `/connect` shows the `set realmlist` line, client build (12340) and connection steps.
- `/downloads` shares the client archive details, download sources, notes and recommended addons.
- `/features` describes the server features, from player bots and the auction house to per-character conveniences.
- `/commands` lists player bot commands, character toggles, Dungeon Clear, travel, world chat and Questie Bridge commands.
- `/announcements` and `/announcements/{slug}` list published announcements. `/changelog` lists changelog entries.

## Player tools

Open `/tools` when the operator has configured SOAP. Pick a character you own and use one tool. Cooldowns and toggles apply. See [Tools and SOAP](tools.md) for commands, cooldowns and limits.

- Rename, race change and deleted-character restore are off by default.
- Customise is on by default.
- `/tools/history` shows your most recent 50 tool runs.

## Public pages

- `/privacy`: the deployment privacy notice.
- `/licence`: licence and source information.
- `/sitemap.xml`: public sitemap when `APP_URL` is set.
