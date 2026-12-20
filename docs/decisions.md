# Design decisions

This page records the main design choices in the project. It is kept short so contributors can see the reasoning without reading a full decision log.

| Area | Decision |
| --- | --- |
| Rendering | Server-rendered Slim 4 and Twig. No client-side framework for core pages. |
| Realm scope | One realm per deployment in version 1. Realm details are settings. |
| Databases | The CMS owns `wow_cms` only. It writes narrowly to `acore_auth` and reads `acore_characters` only. |
| Game credentials | SRP6 verifier checks against `acore_auth`. The CMS never stores game passwords. |
| Sessions | 30-minute idle timeout, 2-hour absolute lifetime, 1-year absolute lifetime with Remember me. Idle expiry always wins. |
| Passwords | New web passwords are 12 to 16 code points. Breach screening runs on registration, reset and password change and fails open on transport errors. |
| Login protection | Progressive delay plus Turnstile. No lockout and no attempt ceiling. |
| Armory | Signed-in by default, with a public option. Online player names are controlled by the online count toggle. |
| Bots and staff | Bots are excluded through operator-maintained lists. Staff are excluded from leaderboards but counted online. |
| Announcements | Announcements and the realm changelog live in the CMS. `/changelog` shows plain-text titles. |
| Sign-in providers | OAuth linking requires a password session. Steam uses OpenID 2.0 and needs no client secret. Passkeys use WebAuthn. |
| Mail | SMTP and sendmail are supported. The log mailer is development-only. |
| Licence | EUPL-1.2 only. Contributions are accepted under EUPL-1.2; no CLA or sign-off trailer is required. |
| Language | English (GB) only in version 1. |
| Repository | Issues and pull requests only. No GitHub Discussions and no accessibility statement page. |
