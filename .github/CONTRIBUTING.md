# Contributing to Nadeshiko's CMS

Thank you for helping with Nadeshiko's CMS. This guide gets you running locally and points to the standards and licence rules every change must follow.

## Before you start

Read the short standards in [AGENTS.md](https://github.com/Aeurias/nadeshiko-cms/blob/main/AGENTS.md) and the full standards in [docs/development.md](https://github.com/Aeurias/nadeshiko-cms/blob/main/docs/development.md).

Run and test the project with Docker Compose, never directly on your host machine.

## Get the project running

1. Clone the repository and move into it.
2. Copy `api/.env.example` to `api/.env` and set `DB_INDEXES_USER=wow_cms_dev` and `DB_INDEXES_PASSWORD=dev-only-change-me`.
3. Export `DB_ROOT_PASSWORD`, then start the stack with Docker Compose.
4. Run the checks in the app container before you open a pull request.

```bash
git clone https://github.com/Aeurias/nadeshiko-cms.git
cd nadeshiko-cms
export DB_ROOT_PASSWORD=localdev-only-change-me
docker compose up -d
docker compose exec app php bin/migrate.php
```

`DB_ROOT_PASSWORD` is required: the local Compose override stops with an error when it is unset. On a fresh database volume, choose a throwaway value and keep using it, because the first value becomes the volume's root password. On an existing volume, export the password it was created with. A root `.env` file holding `DB_ROOT_PASSWORD=...` also works.

Run the tests and static analysis in the container:

```bash
docker compose exec app vendor/bin/phpstan analyse
docker compose exec app vendor/bin/phpunit
```

## Licensing contributions

Contributions use inbound equals outbound terms. Under Article 6 of the European Union Public Licence (EUPL), by submitting a contribution you license it under the same terms as the project: EUPL-1.2. Article 6 also records each contributor's warranty that they own or are licensed to grant the rights in their contribution.

No separate Contributor Licence Agreement is required, and commits need no `Signed-off-by:` trailer. Do not contribute code you have no right to license under the EUPL. If your employer owns work you write, or you copied material from elsewhere, get the permission you need first. Read the [LICENSE](https://github.com/Aeurias/nadeshiko-cms/blob/main/LICENSE) for the binding text.

## Contributions made with AI assistance

AI-assisted contributions are welcome. A person must review the result before you submit it.

You stay responsible for the change. Never put secrets, credentials, tokens, dumps or prompts containing credentials into a commit, issue, pull request or AI tool.

## Pull requests

Complete the checklist in [pull_request_template.md](https://github.com/Aeurias/nadeshiko-cms/blob/main/.github/pull_request_template.md) for every pull request. In short: PHPStan and PHPUnit pass in the container, interface changes are checked in a browser in light and dark mode, docs are updated in the same change, and the diff holds no secrets.
