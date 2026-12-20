# Planned and deferred features

This page lists features intended for later work, features deferred past version 1 and features deliberately excluded. It does not promise dates.

## Planned

- Website-only TOTP two-factor authentication with encrypted secrets and recovery codes, after passkeys. Nothing is implemented yet.
- More than one realm per deployment. Version 1 serves one realm.

## Deferred past version 1

- Player character dump download.
- Guild rename for guild masters.
- A fuller faction-change tool with an eligibility checklist. The current `/tools/race-change` sets the at-login faction-change flag only.
- Self-service delayed account deletion. Erasure stays an operator CLI.
- Full item tooltips and icons on armory and tool pages.
- Additional interface languages. Version 1 is English (GB) only.
- A player-facing `send.items` tool.

## Not planned

- Accessibility statement page.
- GitHub Discussions.
- Comments, forums, private messages, polls, voting, shop, donations, PvP features, teleport or level-up tools, admin impersonation and any free-text SOAP box.
- A separate public names list. Online names follow the online count toggle; `/status.json` stays count-only.
- Hosted mail API drivers such as Mailgun, Mandrill or Postmark. SMTP and sendmail cover mail delivery.
