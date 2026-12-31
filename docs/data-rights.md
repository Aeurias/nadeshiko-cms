# Data export and erasure

This page explains how players export their data and how operators erase website data.

## Self-service export

1. The player signs in.
2. The player completes step-up at `/profile/step-up` (current password required).
3. The player opens `/profile/data-export`.

The download contains the game account ID and username, CMS identity, session metadata, security events, linked OAuth identities, passkey metadata, tool audit rows and character summaries. It never contains passwords, tokens, verifiers or public keys.

Sessions are capped at the 200 most recent rows. The payload sets `sessions_truncated` when capped.

## Operator erasure

Erasure is an operator action on the deployment host, never a web endpoint.

1. Verify the requester's identity out of band. Never erase on the strength of an email alone.
2. Run a dry run to print counts without deleting anything:

   ```bash
   docker compose exec app php bin/erase-account.php YOUR_USERNAME
   ```

3. Review the counts with the requester. The last remaining administrator cannot be erased (`last_admin`); promote a successor first.
4. Confirm the erasure:

   ```bash
   docker compose exec app php bin/erase-account.php YOUR_USERNAME --confirm
   ```

   This deletes sessions, tokens, OAuth identities, passkeys, the CMS identity row, admin grants and website bans inside one CMS transaction. Account-linked rate-limit buckets are removed, announcement authorship is anonymised, bot-list rows are removed or unlinked, ban-operator references are cleared, security events are anonymised and tool audit rows keep the outcome with the actor reset and character name cleared. IP-only rate-limit buckets expire normally.

5. Remove or rebuild `leaderboard_snapshots` rows for the account, then re-run the dry run to verify. Snapshots are derived from the untouched game account and can otherwise restore the character name on the next rebuild.
6. The game account in `acore_auth` is not changed. Deleting the game account is a separate game-master decision.

Backups keep erased data until they rotate out. Tell the requester and record the erasure date in your ticket system, not in the database.

Rerunning `--confirm` is safe.
