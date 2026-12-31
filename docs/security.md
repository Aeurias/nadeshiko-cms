# Security model

Nadeshiko's CMS handles game credentials, website sessions and a server-side SOAP connection. This page explains the main controls and their limits.

Test each optional flow on your own deployment before relying on it.

## Game password verification (SRP6)

The CMS never stores a player's game password. Sign-in recomputes the SRP6 verifier from the submitted password and compares it with the salt and verifier in `acore_auth.account`.

- `Srp6Verifier` owns the verifier maths.
- Usernames and passwords are uppercased ASCII byte by byte.
- Salt and verifier are 32-byte binary values handled with PDO prepared statements.
- Unknown usernames use a fixed dummy salt and verifier. Unknown user and wrong password return the same generic `invalid_credentials` error.

New password policy (registration, reset and password change):

- 12 to 16 code points. The 16-point ceiling matches AzerothCore. Login still accepts legacy shorter passwords.
- No `:` or control characters.
- Breached-password screening through the Have I Been Pwned range API. Only the first 5 characters of the SHA-1 hash leave the server. The check fails open on transport errors.

## Sessions

Sessions are opaque and server-side.

- The browser holds one `__Host-wow-session` cookie: `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, no `Domain`.
- The database stores only the SHA-256 hashes of the session token and CSRF token.
- Defaults: 30 minutes idle, 2 hours absolute, 1 year absolute with Remember me. Idle expiry always wins.
- Password reset revokes every session. Password change revokes other sessions and keeps the current one with a rotated CSRF token.
- A website ban ends live sessions.
- Fresh step-up is required within 300 seconds for session revocation, passkey changes and data export.

## Security notifications

The CMS mails the stored address on security events. Messages never contain passwords or tokens.

- Password change and password reset send a notice.
- A verified email change notifies the old and new address.
- A sign-in from an address not seen in earlier successful sign-ins sends a notice. The first successful sign-in sends nothing.

## CSRF

Every POST handler checks CSRF before Turnstile or repository work.

- Signed-in forms use the session CSRF token; only its hash is stored.
- Logged-out forms use a signed double-submit cookie (`__Host-wow-csrf`) with an HMAC using `APP_KEY`.
- Production requires `APP_KEY`. Local development with an empty key uses a temporary per-process key.

## Turnstile

With a configured secret, Cloudflare Turnstile verification fails closed on missing tokens, transport errors, bad responses, hostname mismatches or action mismatches. With no effective secret, the CAPTCHA check is disabled and no widget renders.

Stored `turnstile.*` settings override the matching environment values.

## Rate limiting

Rate limiting uses progressive delay, not a hard lockout.

- Login and OAuth callbacks allow nine free failures before delays start; other auth scopes allow two free attempts.
- Delays rise from 2 seconds through 5, 15 and 30 seconds to a 60-second cap.
- OAuth IP buckets count failed callbacks only and clear on success.
- Counters live in `wow_cms` with hashed keys.
- Production treats `RATE_LIMIT_ENABLED=0` as a wiring error.

## Single-use tokens

`TokenService` issues 32 random bytes and stores only the SHA-256 hash.

| Purpose | Lifetime | Notes |
| --- | --- | --- |
| `password_reset` | 30 minutes | A new token supersedes older ones. Consumption is atomic. A successful reset revokes all sessions. |
| `email_verification` | 24 hours | Bound to the email snapshot. Opening the page does not consume the token; the POST does. |

## OAuth and Steam

- Linking requires a password session. No automatic linking by email.
- No provider tokens are stored.
- Unlinking refuses to remove the last sign-in factor.
- OAuth state is signed with `APP_KEY` and expires after 600 seconds. Steam uses OpenID 2.0 and verifies the assertion server to server.

## Passkeys

- Set `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME` and `WEBAUTHN_ORIGIN` together or routes are not wired.
- User verification is required.
- Challenges are random, last 300 seconds and are deleted when used.
- Only credential IDs, public keys, transports, sign counts and names are stored. Nothing stored can sign an assertion.
- Rename and revoke require step-up.

## Headers and cookies

Every dynamic application response sets:

- `X-Content-Type-Options: nosniff`
- `Referrer-Policy: no-referrer`
- `X-Frame-Options: DENY`
- `Strict-Transport-Security: max-age=31536000; includeSubDomains`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- A restrictive `Content-Security-Policy`
- `Cache-Control: no-store` on `/auth` and `/profile` paths

Static files served directly by Caddy or the development server carry cache and MIME headers only; the middleware does not wrap those responses.

## Trusted proxies and client IP

Client IP resolution uses the direct peer unless the peer matches `TRUSTED_PROXIES`.

- `TRUSTED_PROXIES` accepts comma-separated proxy IPs or IPv4 CIDR ranges.
- Empty trusts no proxy.
- List every proxy hop in the chain, and only your own proxy addresses.
- Proxies must append to `X-Forwarded-For` rather than replace it.

## Logging and SOAP

- Handlers do not log passwords, salts, verifiers, tokens, secrets or SOAP credentials.
- Treat logs as sensitive. Never paste environment values, passwords or tokens into tickets.
- SOAP credentials stay on the server. Player tool commands come from a fixed allowlist; there is no free-text command box.
- Production Caddy skips access logging for reset, verify-email and OAuth callback paths.
