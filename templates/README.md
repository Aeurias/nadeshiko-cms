# Templates

Twig templates for every page the engine renders. Handlers pass variables in, and the templates document them at the top of each file[^contract].

> [!IMPORTANT]
> A deployment theme in `THEME_DIR` is checked first and wins over the bundled template with the same relative path. Change engine templates here. Put deployment branding in the theme overlay instead. See [Extending](../docs/extending.md).

## Layout

- `layout/`: the base layout and the head metadata partial.
- `auth/`: sign-in, registration, claim, password reset and change, and email change.
- `profile/`: account home, characters, sessions, security activity, sign-in methods and step-up.
- `admin/`: site settings, announcements and the audit log.
- `armory/`: search, character and guild pages.
- `boards/`: the leaderboards page.
- `announcements/`: the public announcement list and detail pages.
- `legal/`: the privacy notice and licence pages.
- `error/`: the 400, 404 and 500 pages.
- `passkey/`: passkey management.
- `tools/`: the player tools page.
- Top-level pages: `home.twig`, `status.twig`, `changelog.twig` and `connection-guide.twig`.

[^contract]: Bundled templates document their variables at the top of the file. Keep that list current when the variables change.
