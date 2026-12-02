# GitHub Repository Compliance

- Timestamp: `2026-12-01 17:25 UTC` (updated `2026-12-02`)

## Repository facts

- Public repository: `SHIVAM73566/VentureX-ERP-CRM`.
- Default branch: `main`.
- Local branch at audit time: `main`, with substantial pre-existing uncommitted work preserved.
- Remote: `https://github.com/SHIVAM73566/VentureX-ERP-CRM.git`.
- 116 commits reachable in local history; no history rewrite was performed.
- Pages enabled; `docs/index.html` and `docs/.nojekyll` exist.

## Workflow validation

| Workflow | Local YAML parse | Action refs | Remote last-push run |
|---|---|---|---|
| `.github/workflows/ci.yml` | OK | checkout@v5, setup-php@v2, setup-node@v5, cache@v5 all resolve | CI success |
| `.github/workflows/security.yml` | OK | checkout@v5, setup-php@v2 resolve | Security Audit success |
| `.github/workflows/pages.yml` | OK | configure-pages@v6, upload-pages-artifact@v5, deploy-pages@v5 resolve | Deploy GitHub Pages success |
| `.github/dependabot.yml` | OK | new weekly Composer/npm/Actions updates | Not pushed yet |

Workflow permissions are minimal: CI and Security use `contents: read`; Pages uses `contents: read`, `pages: write`, `id-token: write`.
CI now runs `composer validate`, `composer audit`, Pint, PHP lint, route compilation, `npm audit --omit=dev --audit-level=high`, the full test suite, and the frontend build.
Local validator `AUDIT/validate_github.py`: 1,147 checks for YAML/JSON syntax, workflow permissions, issue-template schema, Marketplace action metadata, governance files, secret exclusions, relative links and debug defaults — 0 errors, 0 warnings.

## Public GitHub evidence

Unauthenticated API and page evidence is captured in `AUDIT/evidence/github_public_api.txt`: both repositories are public; `main` is the default branch; the primary repo has Discussions disabled and Issues/Pages enabled; the Action repo is MIT licensed; tags are `v1.3.0`, `v1.0.2`, `v1.0.1`, `v1.0.0`; the latest release is published from `v1.3.0`; the latest CI run on that tag completed successfully; and the Marketplace page returns HTTP 200 showing `v1.3.0`.

Two locally fixable public defects were corrected: the primary issue-template config no longer links to disabled Discussions, and the Action README no longer references the non-existent `@v1` tag or Ubuntu 20.04+. The stale remote `v1.3.0` release title/body remains an authenticated edit; corrected notes are prepared locally in `release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md`.

## Repository metadata

| Item | Status |
|---|---|
| README.md | Present |
| LICENSE | Present |
| CHANGELOG.md | Present and updated for 2.7.0 |
| SECURITY.md | Added |
| CONTRIBUTING.md | Added |
| PR template | Added |
| Issue templates | Added |
| CODEOWNERS | Added |
| Dependabot | Added |
| `.gitignore` | Excludes `.env`, `.env.*` except `.env.example`, keys, DB files, vendor, node_modules, caches, and ZIPs |
| Tracked `.env*` | Only `.env.example`, `docker/.env.docker`, `license-server/.env.example`, `release/shopify-connector/.env.example` (placeholder examples) |

## Secret handling

- Current tracked-file scan: 0 active secret-pattern hits and 0 debug-true defaults.
- History scan: 23 hits, all the same removed placeholder private-key example; no active credential found.
- Application Secrets were never read or printed; the environment-variable-only rule was preserved.

## BLOCKED remote checks

`gh auth status` returned exit 1: not logged in. Therefore the following could not be verified or changed:

- branch protection on `main`,
- required status checks and required reviews,
- repository secret names/settings,
- private vulnerability reporting enablement,
- PR creation, tag creation, and publication.

These are explicit release blockers for a GitHub publication decision, not code errors.
