# Development

This page covers the container workflow, tests and coding standards for Nadeshiko's CMS. Start with [Get started](getting-started.md).

## Containers

Run all code in containers. Do not install PHP, MariaDB or the web server on your host.

`docker-compose.yml` defines the app. `docker-compose.override.yml` adds the local database, SOAP stub and Mailpit for development.

- `api/`: Slim 4 application, migrations and CLI scripts.
- `templates/`: Twig templates. Keep templates to presentation only.
- `public/`: web root and assets.
- `docs/`: documentation.
- `spikes/`: experiments and reference material, not production code.

## Secrets

- Never commit real secrets, passwords or tokens.
- Keep local configuration in `api/.env`; it is gitignored.
- Keep `.env.example` filled with safe placeholders.
- Database users should have the least privilege they need. See [Deployment](deployment.md#create-database-users).

## Before you commit

- Read [.github/CONTRIBUTING.md](../.github/CONTRIBUTING.md). Contributions are accepted under EUPL-1.2.
- Record new copied material or dependencies in `NOTICE`.
- Check that no `.env` file, log file or database dump is staged.
- Do not add a `Signed-off-by:` trailer to commits.

## Tests and quality gates

CI runs on GitHub-hosted runners:

- `lint.yml` runs EUPL header checks, line counts, markdownlint, OpenAPI validation and link checks.
- `tests.yml` runs PHPStan, Deptrac, PHP-CS-Fixer, PHPUnit with MariaDB integration tests, Infection, `composer audit` and betterleaks.
- `security-audit.yml` runs betterleaks and zizmor weekly, on `main` and on pull requests.
- `release.yml` builds and publishes the production image on `v*.*.*` tags.

Run the checks locally in the app container:

```bash
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/phpunit
docker compose exec app vendor/bin/deptrac analyse --no-cache --no-progress
docker compose exec app vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php --dry-run --diff --using-cache=no --show-progress=none
```

Database integration tests are skipped unless `RUN_DB_INTEGRATION=1` is set. The local synthetic fixtures are enough for a fresh clone. See [Database README](../docker/db/README.md).

### Mutation testing

Infection runs on `api/src/Auth` and `api/src/Session`:

```bash
docker compose exec -T app vendor/bin/infection --threads=4 --no-progress
```

Pass a source path to scope a run, for example `vendor/bin/infection src/Auth/PasswordPolicy.php`.

## Coding standards

- PHP 8.6 with `declare(strict_types=1);` and full type declarations. Code must also run on PHP 8.5 (the Composer platform and CI version), so do not use 8.6-only syntax.
- One class per file; PSR-4 `App\` namespaces under `api/src/`.
- Small single-purpose functions. Split or extract a helper instead of suppressing a warning.
- Services depend on interfaces; PDO adapters implement them.
- Use PDO prepared statements only.
- Comments explain why, not what.
- Keep files under the line limits enforced by CI.

## Database and performance

- Use prepared statements and check query plans before adding a new query shape.
- Avoid N+1 queries. Add indexes before leaderboard-style queries.
- Keep OPcache enabled in production.
- Use single aggregate queries for counts and checks.
- The CMS owns `wow_cms`; never write to `acore_characters`.
- The armory's 3D viewer needs world data in `acore_world_test`; see [Armory 3D viewer](armory-3d.md) for the import command.

## Documentation standards

- Use British English and sentence case headings.
- Keep sentences short and front-load the answer.
- Update docs in the same change as code.
- Use runbooks with prerequisites, numbered steps and a verification command.
- Do not duplicate licence terms; link to `LICENSE` and `NOTICE`.
