# Security policy

## Reporting a vulnerability

Please report suspected vulnerabilities privately. Use either route:

- Email: <security@nadeshiko.cc>
- GitHub private vulnerability reporting: <https://github.com/Aeurias/nadeshiko-cms/security/advisories/new>

Do not open a public issue for a security flaw, and never include passwords, session tokens, database dumps, salts, or verifiers in a report. Describe the affected flow, the suspected cause, and a minimal reproduction using a local test account.

## Scope notes

This software handles game-account credentials (SRP6 verifiers in `acore_auth`), website sessions, and a privileged SOAP connection to the game server. Reports touching authentication, session handling, the SOAP command allowlist, or secret storage are especially welcome.

## Response target

Best effort by a hobby maintainer: acknowledgement within a few days, fix or workaround in a following release where practical.
