# SOAP command support

Player tools use fixed AzerothCore SOAP commands. There is no free-text command box. Command forms were checked against the pinned AzerothCore fork (`092e9ba6ff8dc6d861dddd1f31baa9d404381a85`).

The local SOAP stub only logs commands and returns canned replies. Use it to prove wiring, not worldserver behaviour. Verify each tool on a throwaway character before enabling it for players.

| Tool (audit key) | SOAP command | Online | Offline | Notes |
| --- | --- | --- | --- | --- |
| `character.unstuck` | `.unstuck <name>` | Supported with optional location | Unverified | Location-omitted online path needs testing on a live character. |
| `send.items` | `.send items <player> "<subject>" "<text>" <entry>[:<count>]` | Queues mail | Queues mail | Fixed CMS text. No player tool wraps it. |
| `mail.return` | `.mail return <player> <mailId>` | Works | Works | Returns mail to its original sender. |
| `item.restore` | `.item restore <recoveryId> <player>` | Recovery lookup | Recovery lookup | Eligibility follows the recovery row. |
| `character.pdump` | `.pdump write <file> <player>` | Unverified | Typical | Writes a dump on the worldserver. No player download. |
| `character.pdump_load` | `.pdump load <file> <player>` | Unverified | Unverified | Used by admin character transfer. Test on a throwaway character first. |
| `character.rename` | `.character rename <name>` | Sets at-login flag | Sets at-login flag | Rename applies at next login. |
| `character.customise` | `.character customize <name>` | Sets at-login flag | Sets at-login flag | Customise applies at next login. |
| `character.factionchange` | `.character changefaction <name>` | Sets at-login flag | Sets at-login flag | Backs `POST /tools/race-change`. The player picks race and faction at next login. |
| `character.deleted_restore` | `.character deleted list`, then `.character deleted restore <guid>` | By GUID | By GUID | Requires soft-deleted rows. The CMS restores by GUID only. |

## Name quoting

`SoapGateway` validates character names against `/^[A-Za-z]{2,12}$/` before building a command. Names with spaces, quotes or punctuation are refused. Item IDs and counts are integers checked by the gateway. The `.send items` subject and text are fixed constants.

## Armory reads

The armory does not call SOAP. Character detail, guild pages and search read `acore_characters` with PDO prepared statements. Armory visibility is controlled by `armory.visibility`, and bot exclusions come from the operator lists. None of these reads change game state.

## Known limits

- Realm-scale timing depends on your database and indexes.
- Raid-to-achievement mapping depends on the achievement rows in your realm database.
- Leaderboard snapshots are built offline by `bin/build-leaderboards.php`.
