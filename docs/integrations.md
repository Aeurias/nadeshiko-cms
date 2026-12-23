# Integrations

This page covers external providers, mail, Discord and realm status. Test optional integrations on your own host before announcing them.

## OAuth and OpenID providers

The redirect address for OAuth 2.0 providers is `APP_URL` plus `/auth/oauth/<provider>/callback`. Steam uses its configured return address. A provider appears on the login page only when enabled and configured.

Stored `oauth.<provider>.*` settings override environment values. The admin settings page exposes all eleven providers: Google, GitHub, Discord, Steam, Facebook, X, LinkedIn, GitLab, Bitbucket, Slack and Authentik. Google, GitHub, Discord and Steam have their own icons; the other providers use a generic link icon.

| Provider | Type | Credentials | Notes |
| --- | --- | --- | --- |
| `google` | OAuth 2.0 / OIDC | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | Scopes `openid`, `email`, `profile`. |
| `github` | OAuth 2.0 | `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET` | Email may be empty if the user keeps it private. |
| `discord` | OAuth 2.0 | `DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET` | Sign-in only. |
| `facebook` | OAuth 2.0 | `FACEBOOK_CLIENT_ID`, `FACEBOOK_CLIENT_SECRET` | Uses `id`, `name`, `email`. |
| `x` | OAuth 2.0 | `X_CLIENT_ID`, `X_CLIENT_SECRET` | Uses `twitter.com` and `api.twitter.com`. |
| `linkedin` | OAuth 2.0 / OIDC | `LINKEDIN_CLIENT_ID`, `LINKEDIN_CLIENT_SECRET` | Scopes `openid`, `profile`, `email`. |
| `gitlab` | OAuth 2.0 | `GITLAB_CLIENT_ID`, `GITLAB_CLIENT_SECRET` | Profile from `/api/v4/user`. |
| `bitbucket` | OAuth 2.0 | `BITBUCKET_CLIENT_ID`, `BITBUCKET_CLIENT_SECRET` | Profile from the user endpoint. |
| `slack` | OAuth v2 | `SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET` | Manual form posts; no PKCE. |
| `authentik` | OIDC | `AUTHENTIK_ISSUER_URL`, `AUTHENTIK_CLIENT_ID`, `AUTHENTIK_CLIENT_SECRET` | Discovery from `/.well-known/openid-configuration`. |
| `steam` | OpenID 2.0 | `STEAM_REALM`, `STEAM_RETURN_TO` | No application registration or API key. |

Steam setup: enable Steam in Admin settings under OAuth. Set the realm to the site root URL, for example `https://wow.example.com/`, and the return URL to `https://wow.example.com/auth/oauth/steam/callback`. Steam returns no email, so players link Steam from a password session first.

Linking rules:

- Linking requires a password session.
- No automatic linking by email and no provider tokens are stored.
- Only the provider, user ID, email at link time and timestamps are saved.
- Unlinking refuses to remove the last sign-in factor.

OAuth state is signed with `APP_KEY` and expires after 600 seconds. PKCE is used where the provider supports it.

## Mail

Stored `mail.*` settings override environment values per field.

| `MAIL_TRANSPORT` | Behaviour |
| --- | --- |
| `smtp` | Sends through the configured SMTP server. |
| `sendmail` | Uses `MAIL_SENDMAIL_DSN`, default `sendmail://default`. |
| `log` | Development only. Writes full messages, including token links, to `/app/var/log/mails.jsonl`. Production replaces it with the discarding mailer. |
| Empty or `null` | Discards mail. Tokens are still stored. |
| Any other value | Wiring error. |

The admin settings page exposes the transport, SMTP host, port, encryption, username, write-only password and sender fields. Test mail sends to the signed-in administrator's stored address.

Hosted mail APIs such as Mailgun or Postmark are not implemented. Point SMTP at your provider. For local testing, use Mailpit: `MAIL_TRANSPORT=smtp`, host `mailpit`, port `1025`, encryption `none`.

## Realm status and boards

- `/status.json` probes the auth and world ports (default `3724` and `8085`), counts online characters (minus bot exclusions while the Player bots tab hides them online), caches the result for 60 seconds and never exposes hosts or failure details.
- When the online player count is on, the home and status pages list up to 48 online player names, bot-excluded while the Player bots tab hides them online.
- `/boards` reads `wow_cms.leaderboard_snapshots` only. Rebuild boards with `php bin/build-leaderboards.php`.

## OpenAPI

`api/openapi.yaml` documents the machine endpoints (health, readiness, status, passkey ceremonies). Update it when those endpoints change. See [Architecture](architecture.md).
