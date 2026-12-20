# API application

The PHP application behind the CMS: Slim 4 routing, Twig templates, PDO repositories and the CLI tools in `bin/`. It is one part of the repository; the project overview, quick start and documentation live at the repository root.

- Root overview: [`../README.md`](../README.md)
- Development and the local stack: [`../docs/getting-started.md`](../docs/getting-started.md) and [`../docs/development.md`](../docs/development.md)
- Configuration: [`../docs/configuration.md`](../docs/configuration.md)
- Deployment: [`../docs/deployment.md`](../docs/deployment.md)

## Layout

- `public/index.php`: the composition root and front controller.
- `src/`: application code, one class per file.
- `templates/` is at the repository root, mounted in the container.
- `bin/`: operator CLIs (migrate, admin, purge, leaderboards, bot seed, erasure).
- `database/`: numbered SQL migrations applied by `bin/migrate.php`.
- `tests/`: PHPUnit suites; database integration tests are gated on `RUN_DB_INTEGRATION=1`.

## Checks

> [!IMPORTANT]
> Run these checks in the app container from this folder, not with PHP on your host.

- `composer test` runs PHPUnit.
- `composer analyse` runs PHPStan at level 8 with strict rules.
- `composer check` runs `composer validate --strict`, then analyse, then test.

`composer.lock` is committed[^coverage].

Licence: EUPL-1.2, see the repository root [`LICENSE`](../LICENSE).

[^coverage]: Coverage needs a driver such as Pcov or Xdebug in the container.
