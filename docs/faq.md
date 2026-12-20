# Frequently asked questions

## Do players use their game password on the website?

Yes for password sign-in. The CMS recomputes the SRP6 verifier and compares it with `acore_auth`. It never stores the password.

## Can a player sign in only with OAuth or a passkey?

Yes, once linked from a signed-in password session. A player cannot unlink their last sign-in factor.

## Why does registration not send mail?

Empty `MAIL_TRANSPORT` and an empty stored `mail.transport` discard mail. Set SMTP or sendmail in Admin settings or the environment. Use `log` only in local development.

## Do admin settings change mail and Turnstile?

Yes. Stored mail, Turnstile, session, retention and realm settings override matching environment values. `realm.realmlist_host` currently has no consumer. See [Configuration](configuration.md#admin-settings).

## What is the difference between `/healthz`, `/health` and `/ready`?

`/healthz` and `/health` are liveness checks and do not touch the database. `/ready` checks the CMS database and core tables and returns 503 when not ready.

## Which database does the CMS own?

Only `wow_cms`. It has narrow access to `acore_auth` and read-only access to `acore_characters`. Game changes go through SOAP.

## Is there a faction-change tool?

There is no separate `/tools/faction-change` route. `POST /tools/race-change` sets the at-login faction-change flag; the player chooses race and faction at next login.

## Can players download a character dump?

No. `POST /tools/dump` writes a dump on the worldserver. There is no player download in version 1.

## How do I erase a player's website data?

The player can export their data first. An operator runs `php bin/erase-account.php <username>` as a dry run, then with `--confirm` after review. The game account is not touched. See [Data export and erasure](data-rights.md).

## How are boards kept fast?

Boards read snapshots in `wow_cms`, rebuilt offline by `php bin/build-leaderboards.php`.

## Is the site translated?

Version 1 is English (GB) only.
