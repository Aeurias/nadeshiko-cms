# Tools and SOAP

Player tools run fixed AzerothCore SOAP commands from the server. There is no free-text command box. A browser submits a tool name, a character name and integer IDs only.

Tools are available only when the characters database connects, `SOAP_ENDPOINT` is set and `pages.tools_enabled` is on. Test each command on a throwaway character before enabling it for players. See [SOAP command support](spike-matrix.md) for per-command notes.

## How a tool run works

1. The signed-in session and CSRF token are checked. Claim-restricted and banned sessions cannot use tools.
2. The CMS checks ownership against `acore_characters` before building a command. It uses the stored character name, not the submitted spelling.
3. The cooldown bucket is checked. Completed attempts count against the bucket; validation failures do not.
4. `SoapGateway` builds one allowlisted command and writes a row to `wow_cms.tool_audit`.
5. The SOAP reply is not shown in the browser. Check `/tools/history` before retrying.

Character names must match 2 to 12 plain letters. Names with spaces, apostrophes or punctuation are refused.

## Routes and commands

| Route | Tool | SOAP command | Notes |
| --- | --- | --- | --- |
| `POST /tools/unstuck` | Unstuck | `.unstuck <name>` | Optional location arguments from the gateway. Test online behaviour on your realm. |
| `POST /tools/mail-return` | Mail return | `.mail return <player> <mailId>` | `mail_id` is a positive integer from game mail. |
| `POST /tools/item-restore` | Item restoration | `.item restore <recoveryId> <player>` | `restore_id` is the recovery row ID. |
| `POST /tools/dump` | Character dump | `.pdump write <file> <player>` | Writes a dump file on the worldserver. No player download. |
| `POST /tools/rename` | Rename | `.character rename <name>` | Sets the at-login rename flag. Default off. |
| `POST /tools/customise` | Customise | `.character customize <name>` | Sets the at-login customise flag. Default on. |
| `POST /tools/race-change` | Race change | `.character changefaction <name>` | Sets the at-login faction-change flag. The player picks race and faction at next login. Default off. |
| `POST /tools/deleted-restore` | Deleted-character restore | `.character deleted list`, then `.character deleted restore <guid>` | Restores by GUID only. Requires soft-deleted rows. Default off. |
| `GET /tools/history` | Tool history | None | Your most recent 50 tool runs. |

Gateway-only commands with no player route:

- `send.items` (`.send items ...`) uses fixed CMS text.
- `character.pdump_load` (`.pdump load ...`) has no player or admin route; ownership transfer needs a deliberate core-supported migration process.

## Cooldowns and toggles

Cooldowns are stored in `wow_cms.site_settings`. Defaults come from `ProgressiveDelayPolicy`:

| Tool | Setting key | Default |
| --- | --- | --- |
| Unstuck | `tool.unstuck.cooldown_seconds` | 60 seconds |
| Mail return | `tool.mail_return.cooldown_seconds` | 300 seconds |
| Item restore | `tool.item_restore.cooldown_seconds` | 3600 seconds |
| Character dump | `tool.dump.cooldown_seconds` | 86400 seconds |
| Rename | `tool.rename.cooldown_seconds` | 2592000 seconds |
| Customise | `tool.customise.cooldown_seconds` | 2592000 seconds |
| Race change | `tool.racechange.cooldown_seconds` | 2592000 seconds |
| Deleted restore | `tool.deletedrestore.cooldown_seconds` | 86400 seconds |

The windows use the same progressive-delay ladder as login rate limits: early attempts are free, then delays rise to a 60-second cap.

Enable toggles:

- `tool.rename.enabled`: default off.
- `tool.customise.enabled`: default on.
- `tool.racechange.enabled`: default off.
- `tool.deletedrestore.enabled`: default off.

A disabled tool answers `403` before any SOAP call. The four toggles and eight cooldowns are under Player tools in Admin settings. To disable unstuck, mail return, item restore or dump, leave `SOAP_ENDPOINT` empty or turn off the tools page.

## Local SOAP stub

The development stack runs `docker/soap-stub` on container port `7878`, published to loopback port `17878`. It logs commands to `/var/log/soap-stub/commands.log` and returns canned replies.

Set `SOAP_ENDPOINT=http://soap-stub:7878/` in `api/.env`. The stub proves wiring only, not worldserver behaviour. Never publish port `7878` on a live worldserver.
