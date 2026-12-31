# Agent instructions

Standards for anyone, human or AI, working in this repository. Read this before changing code or documentation.

## Language and writing

- Use British English everywhere: `licence` (noun), `organise`, `behaviour`, `colour`, `centre`, `customise`.
- Use single quotes first, logical punctuation, full month dates in prose and a space in units (`500 ms`).
- Keep sentences short and direct. Front-load the answer. One idea per heading.
- Documentation is for users and contributors. Do not mention a private deployment, personal host or internal working notes.

## Code standards

- PHP 8.6, `declare(strict_types=1);` in every file and full type declarations. Code must also run on PHP 8.5 (the Composer platform and CI version), so do not use 8.6-only syntax.
- Every source file starts with the EUPL header: `Copyright (c) 2026 Nadeshiko`, `Licensed under the EUPL.`, `SPDX-License-Identifier: EUPL-1.2`.
- One class per file. PSR-4 `App\` namespaces live under `api/src/`.
- Keep functions small and focused. Split or extract a helper instead of suppressing a complexity warning.
- Dependencies point inward: services depend on interfaces, PDO adapters implement them.
- Use PDO prepared statements only. Never build SQL with values.
- Comments are minimal. One to three lines is the default, not a hard cap: plain English, ASCII only (no arrows/symbols). Say why, what breaks, or a trap. No essays or docblock novels: when a comment needs more, fix the names or link the doc. Exact limits and security contracts may take extra lines. Tags (`@param`, `@return`) stay where the checker needs them.

## Quality gates

- Run checks in the container: `docker compose exec app vendor/bin/phpstan analyse`, `docker compose exec app vendor/bin/phpunit` and `docker compose exec app vendor/bin/deptrac analyse --no-cache --no-progress`.
- Verify UI changes in a browser in light and dark mode.
- All workflows run on GitHub-hosted runners. Do not add a self-hosted runner to this public repository.

## Git and workflow rules

- Branch names use `<type>/<short-kebab-slug>`, for example `feat/login-history`.
- Commits use Conventional Commit format: `<type>(<scope>): <lowercase summary>`.
- Do not push directly to `main`, do not force-push and do not rewrite pushed history.
- Update a pull request with a new commit and push.
- Pull request titles use plain English imperative sentences without a conventional prefix. Follow `.github/pull_request_template.md`.
- Squash merge with an explicit Conventional Commit subject, for example `gh pr merge 123 --squash --subject "feat(auth): record login history (#123)" --delete-branch`.

## Safety rules

- Never print, commit or paste secrets, passwords, tokens, salts or verifiers. Secrets belong in gitignored `.env` files.
- Local test databases are copies only (`*_test`). Never point development credentials at a live database.
- Do not commit database dumps. `dumps/` is gitignored and can contain password-hash material.
- Do not paste binary content, base64 blobs, font files or images into tool output.
