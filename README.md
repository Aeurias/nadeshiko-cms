<div align='center'>
    <br/>
    <h3>Nadeshiko's CMS</h3>
    <p>Player website and account portal for AzerothCore realms (World of Warcraft 3.3.5a / WotLK)</p>
    <p>PHP 8.6, Slim 4 and Twig, self-hosted</p>
    <br/>
    <br/>
</div>

Players sign in with their game account and get profile pages, an armory, realm tools and leaderboards. Administrators manage settings, bans, announcements and audit logs. The CMS owns its own database and reads the game databases with least-privilege accounts.

## Screenshots

See it live at [wow.nadeshiko.cc](https://wow.nadeshiko.cc).

<img src="docs/screenshots/home.webp" alt="Home page">

| Sign in page | Live Map page |
| --- | --- |
| <img width="640" src="docs/screenshots/login.webp" alt="Sign in page"> | <img width="640" src="docs/screenshots/live-map.png" alt="Live Map page"> |

| Character page | Talents page |
| --- | --- |
| <img width="640" src="docs/screenshots/armory-character.png" alt="Character page"> | <img width="640" src="docs/screenshots/armory-talents.png" alt="Talents page"> |

<details>
<summary>More pages</summary>

| Status page | Changelog page |
| --- | --- |
| <img width="640" src="docs/screenshots/status.webp" alt="Status page"> | <img width="640" src="docs/screenshots/changelog.webp" alt="Changelog page"> |

| Connect page | Privacy notice |
| --- | --- |
| <img width="640" src="docs/screenshots/connect.webp" alt="Connect page"> | <img width="640" src="docs/screenshots/privacy.webp" alt="Privacy notice"> |

| Achievements page | Guild roster |
| --- | --- |
| <img width="640" src="docs/screenshots/armory-achievements.png" alt="Achievements page"> | <img width="640" src="docs/screenshots/armory-guild.png" alt="Guild roster"> |

</details>

| Live Map page | Admin settings |
| --- | --- |
| ![Live Map page](docs/screenshots/live-map.png) | ![Admin settings](docs/screenshots/admin-settings.webp) |

<details>
<summary>Player area</summary>

| Profile page | Sign-in methods page |
| --- | --- |
| <img width="640" src="docs/screenshots/profile.webp" alt="Profile page"> | <img width="640" src="docs/screenshots/profile-sign-in-methods.webp" alt="Sign-in methods page"> |

| Characters page | Player tools page |
| --- | --- |
| <img width="640" src="docs/screenshots/profile-characters.webp" alt="Characters page"> | <img width="640" src="docs/screenshots/tools.webp" alt="Player tools page"> |

| Leaderboards page |
| --- |
| <img src="docs/screenshots/boards.webp" alt="Leaderboards page"> |

</details>

<details>
<summary>Admin area</summary>

| Site settings, General | Site settings, Pages |
| --- | --- |
| ![Site settings, General tab](docs/screenshots/admin-settings-general.webp) | ![Site settings, Pages tab](docs/screenshots/admin-settings-pages.webp) |

| Site settings, Design | Site settings, Captcha |
| --- | --- |
| ![Site settings, Design tab](docs/screenshots/admin-settings-design.webp) | ![Site settings, Captcha tab](docs/screenshots/admin-settings-captcha.webp) |

| Site settings, Mail | Site settings, OAuth |
| --- | --- |
| ![Site settings, Mail tab](docs/screenshots/admin-settings-mail.webp) | ![Site settings, OAuth tab](docs/screenshots/admin-settings-oauth.webp) |

| Site settings, Misc | Site settings, Branding |
| --- | --- |
| ![Site settings, Misc tab](docs/screenshots/admin-settings-misc.webp) | ![Site settings, Branding tab](docs/screenshots/admin-settings-branding.webp) |

| Patch notes |
| --- |
| ![Patch notes page](docs/screenshots/admin-announcements.webp) |

</details>

## Requirements

- Docker Engine or Docker Desktop with Docker Compose v2.
- An AzerothCore realm with `acore_auth`, `acore_characters` and optionally `acore_world`.
- MariaDB 11.8 or MySQL 8.0 for the CMS database.
- For production: a Linux host, a domain name and ports 80 and 443.

## Quick start

Run everything in containers. Do not run PHP, the database or the web server on your host.

1. Copy `api/.env.example` to `api/.env`.
2. Set `DB_INDEXES_USER=wow_cms_dev` and `DB_INDEXES_PASSWORD=dev-only-change-me` in `api/.env` (the local development user created by `docker/db/init`).
3. Set a local database root password in your shell. `docker-compose.override.yml` requires `DB_ROOT_PASSWORD` and has no default.
4. Start the stack, apply migrations and check the health endpoint.

```bash
export DB_ROOT_PASSWORD=localdev-only-change-me
docker compose up -d
docker compose ps
docker compose exec app php bin/migrate.php
curl http://127.0.0.1:8910/healthz
```

On PowerShell, set `$env:DB_ROOT_PASSWORD = 'localdev-only-change-me'` instead of the `export` line.

The local stack uses synthetic fixtures and needs no game database dumps. See [Get started](docs/getting-started.md) for the next steps and local accounts.

> [!CAUTION]
> For production, read [Deployment](docs/deployment.md) and [Production Compose](docs/production-compose.md). Never load the development override there.

## Documentation

- [Get started](docs/getting-started.md): run the local stack.
- [Configuration](docs/configuration.md): environment variables and admin settings.
- [Deployment](docs/deployment.md) and [Production Compose](docs/production-compose.md): install on a server.
- [Operations](docs/operations.md): upgrades, backups, restores, retention and secret rotation.
- [Administrator guide](docs/admin-guide.md) and [Player guide](docs/player-guide.md): what each side can do.
- [Architecture](docs/architecture.md), [Security](docs/security.md), [Tools and SOAP](docs/tools.md) and [Integrations](docs/integrations.md): how it works.
- [Armory 3D viewer](docs/armory-3d.md): client data extraction, the model data server and the viewer bundle.
- [Development](docs/development.md), [Extending](docs/extending.md) and [Licensing](docs/licensing.md): contributing, themes, modules and licence terms.
- [Troubleshooting](docs/troubleshooting.md), [FAQ](docs/faq.md) and [Planned features](docs/planned.md): help and scope.

## Repository layout

- `api/`: application code, entry point, migrations and operator CLIs.
- [`templates/`](templates/README.md): Twig templates.
- `public/assets/`: stylesheets, fonts and images.
- `docker/`, `scripts/`: local stack, production Caddy configuration and helper scripts.
- `docs/`: project documentation.

## Contributing

Read [.github/CONTRIBUTING.md](.github/CONTRIBUTING.md) before opening a pull request. Run checks in containers. Contributions are accepted under EUPL-1.2; no CLA or sign-off trailer is required.

## Licence

Licensed under the European Union Public Licence (EUPL) version 1.2. Read [LICENSE](LICENSE) for the full terms and [NOTICE](NOTICE) for copyright and third-party notices. Bundled fonts keep their own licence[^fonts].

[^fonts]: Bundled fonts are under the SIL Open Font License 1.1. See `public/assets/fonts/LICENSES.md`.
