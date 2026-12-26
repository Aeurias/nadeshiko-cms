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

<img src="docs/screenshots/home.webp" alt="Home page">

<table>
  <tr>
    <th>Sign in page</th>
    <th>Live Map page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/login.webp" alt="Sign in page"></td>
    <td><img width="640" src="docs/screenshots/live-map.webp" alt="Live Map page"></td>
  </tr>
  <tr>
    <th>Character page</th>
    <th>Talents page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/armory-character.png" alt="Character page"></td>
    <td><img width="640" src="docs/screenshots/armory-talents.png" alt="Talents page"></td>
  </tr>
</table>

<details>
<summary>More pages</summary>

<table>
  <tr>
    <th>Status page</th>
    <th>Changelog page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/status.webp" alt="Status page"></td>
    <td><img width="640" src="docs/screenshots/changelog.webp" alt="Changelog page"></td>
  </tr>
  <tr>
    <th>Connect page</th>
    <th>Privacy notice</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/connect.webp" alt="Connect page"></td>
    <td><img width="640" src="docs/screenshots/privacy.webp" alt="Privacy notice"></td>
  </tr>
  <tr>
    <th>Achievements page</th>
    <th>Guild roster</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/armory-achievements.png" alt="Achievements page"></td>
    <td><img width="640" src="docs/screenshots/armory-guild.png" alt="Guild roster"></td>
  </tr>
  <tr>
    <th>Downloads page</th>
    <th>Server features page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/downloads.webp" alt="Downloads page"></td>
    <td><img width="640" src="docs/screenshots/features.webp" alt="Server features page"></td>
  </tr>
  <tr>
    <th colspan="2">Server commands page</th>
  </tr>
  <tr>
    <td colspan="2"><img width="640" src="docs/screenshots/commands.webp" alt="Server commands page"></td>
  </tr>
</table>

</details>

<details>
<summary>Player area</summary>

<table>
  <tr>
    <th>Profile page</th>
    <th>Sign-in methods page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/profile.webp" alt="Profile page"></td>
    <td><img width="640" src="docs/screenshots/profile-sign-in-methods.webp" alt="Sign-in methods page"></td>
  </tr>
  <tr>
    <th>Characters page</th>
    <th>Player tools page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/profile-characters.webp" alt="Characters page"></td>
    <td rowspan="3"><img width="640" src="docs/screenshots/tools.webp" alt="Player tools page"></td>
  </tr>
  <tr>
    <th>Leaderboards page</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/boards.webp" alt="Leaderboards page"></td>
  </tr>
</table>

</details>

<details>
<summary>Admin area</summary>

<table>
  <tr>
    <th>Site settings, General</th>
    <th>Site settings, Pages</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/admin-settings-general.webp" alt="Site settings, General tab"></td>
    <td><img width="640" src="docs/screenshots/admin-settings-pages.webp" alt="Site settings, Pages tab"></td>
  </tr>
  <tr>
    <th>Site settings, Player bots</th>
    <th>Site settings, Design</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/admin-settings-bots.webp" alt="Site settings, Player bots tab"></td>
    <td><img width="640" src="docs/screenshots/admin-settings-design.webp" alt="Site settings, Design tab"></td>
  </tr>
  <tr>
    <th>Site settings, Captcha</th>
    <th>Site settings, Mail</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/admin-settings-captcha.webp" alt="Site settings, Captcha tab"></td>
    <td><img width="640" src="docs/screenshots/admin-settings-mail.webp" alt="Site settings, Mail tab"></td>
  </tr>
  <tr>
    <th>Site settings, Branding</th>
    <th>Site settings, Misc</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/admin-settings-branding.webp" alt="Site settings, Branding tab"></td>
    <td><img width="640" src="docs/screenshots/admin-settings-misc.webp" alt="Site settings, Misc tab"></td>
  </tr>
  <tr>
    <th>Site settings, OAuth</th>
    <th>Patch notes</th>
  </tr>
  <tr>
    <td><img width="640" src="docs/screenshots/admin-settings-oauth.webp" alt="Site settings, OAuth tab"></td>
    <td><img width="640" src="docs/screenshots/admin-announcements.webp" alt="Patch notes page"></td>
  </tr>
</table>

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
