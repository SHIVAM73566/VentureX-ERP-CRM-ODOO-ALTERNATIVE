# Contributing to VentureX ERP & CRM

Thank you for helping improve VentureX ERP & CRM. Please keep changes minimal, reversible, and evidence-backed.

## Development setup

1. Use PHP 8.4, Composer, Node.js 20+ and npm.
2. Copy `.env.example` to `.env`, generate an application key, and run migrations locally.
3. Keep local-only debug settings out of production and never commit `.env`.

## Branching and pull requests

- Do not commit directly to `main`.
- Create a focused branch, for example `fix/tenant-isolation` or `docs/release-notes`.
- Open a pull request against `main` using the provided template.
- Keep each PR focused; separate security fixes, features, and documentation where practical.
- Preserve existing user data and Git history. No force-push or history rewrite without explicit owner approval.

## Required checks before requesting review

Run the checks available in your environment:

```powershell
composer validate
composer audit
vendor/bin/pint --test
php artisan route:list
php artisan migrate:status
php artisan test
npm run build
npm audit --omit=dev --audit-level=high
```

Record any check that could not be run rather than treating it as passed.

## Security

- Report vulnerabilities privately as described in [`SECURITY.md`](SECURITY.md).
- Never include real credentials, customer records, or private keys in issues, PRs, logs, or screenshots.
- Add or update regression tests for security-relevant changes.

## Code style and compatibility

- Follow Laravel conventions and existing project patterns.
- Do not upgrade dependencies across major versions without a documented compatibility review.
- Do not disable security controls or weaken assertions to make tests pass.

## Commit messages

Use concise Conventional Commit-style messages, for example:

- `fix(auth): scope session lookup to active tenant`
- `docs(release): update v2.7 installation guidance`
- `chore(ci): pin workflow action references`
