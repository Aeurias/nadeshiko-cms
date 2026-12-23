# Troubleshooting

Check the app logs first, then the health endpoints, then the setting named below.

```bash
docker compose -f docker-compose.prod.yml logs --tail=100 app
curl https://wow.example.com/healthz
curl https://wow.example.com/ready
```

Use the production command only on a production host. `/healthz` checks liveness only. `/ready` checks the CMS database and core tables.

## Common failures

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| Forms fail CSRF checks or sign-in loops. | `__Host-` cookies require HTTPS at the domain root. A sub-path, HTTP address, proxy `Domain` or changed `APP_KEY` breaks them. | Serve over HTTPS at the root with no `Domain` attribute. Use one stable, strong `APP_KEY`. |
| Turnstile fails with a hostname mismatch. | The expected hostname does not match Cloudflare, or the keys belong to different widgets. | Set `turnstile.expected_hostname` or `TURNSTILE_EXPECTED_HOSTNAME` to the exact host name without scheme or port. Use one widget pair. |
| Turnstile always fails. | A secret is set but the widget cannot load or submit. | Set both site key and secret key. With no secret the CAPTCHA is disabled by design. Recreate the app after environment changes. |
| Logs show `database wiring unavailable`. | The app cannot connect to a database, or required host or user values are missing. | Point `DB_*_HOST` at addresses reachable from the container. Use the service name `db` only in local development. Check grants and recreate the app. |
| `/healthz` returns ok but pages fail. | Liveness does not touch the database. | Check `/ready` and the app logs. Verify database settings and grants. |
| `/ready` returns 503. | The CMS database is unreachable or a core table is missing. | Fix the connection first, then run `php bin/migrate.php --dry-run` and `php bin/migrate.php`. |
| Sign-in fails with the correct password. | Wrong password, website ban, claim restriction, or username or password outside the allowed length. | Check the account in `acore_auth`, the ban list and the claim state. Never log passwords or verifiers. |
| Registration succeeds but no mail arrives. | No transport configured, or SMTP settings are wrong. | Set SMTP in Admin settings or the environment and use test mail. |
| Password reset requests do not send mail. | Same mail causes, or the account has no stored email. | Check the stored email and mailer settings. The request response stays generic by design. |
| `/tools` is missing. | `SOAP_ENDPOINT` is empty, the characters database failed, or `pages.tools_enabled` is off. | Set SOAP settings, check the characters connection and check the Pages tab. |
| A tool answers disabled or cooldown. | The tool toggle is off or the cooldown bucket is active. | Check Player tools settings and wait out the delay. Check `/tools/history` before retrying. |
| A tool fails against the worldserver. | The stub proves wiring only; command behaviour may differ. | Read [SOAP command support](spike-matrix.md) and test with a throwaway character. |
| OAuth buttons do not appear. | Missing credentials, missing `APP_URL`, or stored `oauth.<provider>.enabled` is `0`. | Set provider credentials, `APP_URL` and the enable toggle. |
| OAuth callback fails. | Redirect address mismatch, expired state, or changed `APP_KEY`. | Register `APP_URL` plus `/auth/oauth/<provider>/callback`. Retry within 10 minutes. |
| Passkey routes return 404. | One of the three `WEBAUTHN_*` values is missing. | Set `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME` and `WEBAUTHN_ORIGIN` together and recreate the app. |
| Passkeys fail in one browser. | Relying party or origin mismatch, or browser WebAuthn support. | Match the public host name and HTTPS origin exactly. |
| Armory pages fail for signed-out visitors. | `armory.visibility` is `signed_in` (default) or `allowlist`. | Sign in, or set `armory.visibility` to `public`. |
| Boards are empty. | Snapshots have not been built or the characters database cannot be read. | Run `php bin/build-leaderboards.php` and check grants. |
| Realm status shows down while players are online. | Wrong `REALM_HOST` or probe ports, or stale cache. | Set a reachable host, check probe ports in Admin settings and wait for the cache to expire. |
| Online player names are missing. | The online count toggle is off, the Player bots tab hides bots online, or characters are on the bot list. | Turn on the toggle, check the Player bots tab switches, and check the bot exclusion lists. |
| Rate limits block a player. | Repeated failures keep the bucket active. | Wait for the window to expire. Admins can clear rate-limit buckets through admin actions. Do not disable rate limiting. |
| Encrypted settings broke after a key change. | `APP_KEY` changed. | Restore the old key or re-enter secrets in Admin settings. Keep a copy of `APP_KEY` separate from backups. |
| A settings field has no effect. | `realm.realmlist_host` has no consumer. | Use `REALMLIST_HOST` for the connection guide. See [Configuration](configuration.md#admin-settings). |
| Environment mail or Turnstile values are ignored. | Stored settings win. | Clear or update the matching field in Admin settings. |
| Backup script fails in production. | The scripts target the local `db` service. | Adapt the dump command to your production database host. |
| `APP_DOMAIN` is unset and Compose fails. | Production Compose requires `APP_DOMAIN`. | Export `APP_DOMAIN=<your-public-host-name>` before running production Compose commands. |

## Where to look next

- [Deployment](deployment.md)
- [Operations](operations.md)
- [Configuration](configuration.md)
- [Security](security.md)
