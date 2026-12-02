# GitHub & Marketplace Report — VentureX v2.7

**Report date:** 2026-12-02
**Evidence:** `AUDIT/evidence/github_public_api_v2.txt`, `AUDIT/evidence/github_validation.txt`
**Method:** unauthenticated GitHub REST API, public raw files, public Marketplace page, and local static validation. No authenticated mutation, push, tag, release edit or publication was performed.

---

## 1. Products and repositories

| Product | Repository | Type | Marketplace-applicable? |
|---|---|---|---|
| VentureX ERP & CRM (SaaS app) | `SHIVAM73566/VentureX-ERP-CRM` | Laravel web application | **No** — it is not an Action or GitHub App |
| Deploy Action | `SHIVAM73566/venturex-deploy-action` | Composite GitHub Action | **Yes** |
| ODOO-alternative mirror | `SHIVAM73566/VentureX-ERP-CRM-ODOO-ALTERNATIVE` | Laravel app snapshot | **No** |

The primary SaaS repository has no root `action.yml` and no GitHub App manifest, so Action/App Marketplace requirements do not apply to it. The separate `venturex-deploy-action` repository is the Marketplace product.

---

## 2. Live repository facts (captured 2026-12-02T01:18+05:30)

| Field | Primary SaaS | Deploy Action | ODOO-ALTERNATIVE |
|---|---|---|---|
| Visibility | public | public | public |
| Default branch | `main` | `main` | `main` |
| License (GitHub SPDX) | `NOASSERTION` | `MIT` | `NOASSERTION` |
| Size | 172,060 KB | 37 KB | 172,060 KB |
| Issues | enabled | enabled | enabled |
| Pages | enabled | enabled | enabled |
| Discussions | disabled | disabled | disabled |
| Community health | — | — | **42%** |

### License note

The primary and ODOO repositories report `NOASSERTION` because `LICENSE` is a **draft custom commercial licence** marked “DRAFT — LEGAL REVIEW REQUIRED”. This is a deliberate commercial-licensing state, not a broken file. Changing it to a standard SPDX licence is an owner/legal decision and was not made here.

---

## 3. Deploy Action Marketplace status

| Requirement | Evidence | Result |
|---|---|---|
| Public repository | GitHub API | **PASS** |
| `action.yml` with name/description/author | public raw file | **PASS** |
| Composite runtime + entrypoint | `action.yml` | **PASS** |
| Branding (`icon: package`, `color: blue`) | `action.yml` | **PASS** |
| README usage examples | public README | **PASS** |
| `LICENSE` = MIT | GitHub API | **PASS** |
| Release tags | `v1.3.0`, `v1.0.2`, `v1.0.1`, `v1.0.0` | **PASS** |
| Latest release published | `v1.3.0`, draft=false, prerelease=false | **PASS** |
| CI run on `v1.3.0` | run `45608678238`, completed/**success** | **PASS** |
| Live Marketplace page | HTTP **200**, shows `v1.3.0` | **PASS** |
| GitHub certification | third-party / not certified (normal disclaimer) | **NOT APPLICABLE** |
| Live Action run against a real Ubuntu host | needs owner server + secrets | **BLOCKED** |

**Marketplace page:** https://github.com/marketplace/actions/venturex-erp-crm-deploy

### Known stale metadata (authenticated fix required)

The latest release **tag** is correct (`v1.3.0`), but its **title** still reads:

```text
v1.0.0 - VentureX ERP & CRM Production Deploy (Ubuntu + Nginx + PHP 8.4 + MySQL
```

Corrected notes are prepared locally at
`release/venturex-deploy-action/RELEASE_NOTES_v1.3.0_CORRECTED.md`.
The fix requires authentication and was **not** executed. Exact command in §6.

---

## 4. ODOO-ALTERNATIVE repository

### Current workflow runs

All current runs that matter are green:

| Workflow | Latest run | Result |
|---|---|---|
| `pages build and deployment` | `46725817214` | **success** |
| `Security Audit` | `46488398518` (schedule) | **success** |
| `CI` | `45610053155` | **success** |
| `Deploy GitHub Pages` | `45610053146` | **success** |
| `Security Audit` | `45610053063` | **success** |

### Historical failures (diagnosed, already superseded)

| Run | Workflow | Failed step | Commit | Cause |
|---|---|---|---|---|
| `45431931659` | CI | Check code style (Pint) | `354c2f6` | style fix applied in a later commit |
| `45609281335` | Deploy GitHub Pages | Deploy to GitHub Pages | `0a9d304` | deploy transient; next Pages run succeeded |

These are **historical**, not current errors. Both were superseded by successful runs on `main` (`45610053155`, `45610053146`, `46725817214`).

### Community profile gap

GitHub reports ODOO-ALTERNATIVE community health at **42%**; the API lists only `license` and `readme` as recognised community files on the remote. The local project already contains:

- `SECURITY.md`
- `CONTRIBUTING.md`
- `CODE_OF_CONDUCT.md`
- `.github/PULL_REQUEST_TEMPLATE.md`
- `.github/ISSUE_TEMPLATE/bug_report.yml`
- `.github/ISSUE_TEMPLATE/feature_request.yml`
- `.github/ISSUE_TEMPLATE/config.yml`

They exist locally but are **not on the ODOO-ALTERNATIVE remote** because the local `origin` still points at `SHIVAM73566/VentureX-ERP-CRM.git` and `gh` is unauthenticated. Pushing them would raise community health. This is **BLOCKED**.

### Workflow observations

- `.github/workflows/ci.yml`, `pages.yml`, `security.yml` are structurally sound and use current action versions.
- Remote CI sets `APP_DEBUG: "true"`; the local workflow uses `"false"`. Recommended to align the remote to `"false"` (testing-only difference; not a secret leak).

---

## 5. Local static validation

`python AUDIT/validate_github.py`:

```text
Checks executed: 1147
Errors: 0
Warnings: 0
```

It validates YAML/JSON syntax, workflow permissions, issue-template schema, Action metadata, governance files, secret exclusions, relative links and debug defaults.

Secret scan (`python AUDIT/scan_secrets.py`): **0 active secret-pattern hits**, **0** `APP_DEBUG=true` defaults.

---

## 6. Errors fixed locally vs work blocked by authentication

### Fixed locally (not yet pushed)

| Item | Change |
|---|---|
| Dead Discussions link | Issue-template config no longer links to disabled Discussions |
| Non-existent `@v1` Action reference | README uses a real tag |
| Incorrect Ubuntu 20.04+ claim | Corrected |
| Release-script portability | All `release/*.bat` / `*.ps1` now derive the project root instead of hardcoding `C:\MY_ERP` |
| Benchmark metadata honesty | `--mode=bench` now reports measured rows/companies |
| Action README test claim | Replaced the stale “484 tests (1,607 assertions)” line with the verified product-suite result (690 tests / 24,842 assertions) and an explicit statement that a live server deployment was not executed |

### BLOCKED — requires `gh auth login`

`gh auth status` is not logged in, so none of the following were executed:

- push of local fixes;
- correction of the stale `v1.3.0` release title/body;
- branch protection / required checks / required reviews;
- repository secret configuration;
- private vulnerability reporting;
- PR creation, new tags, publication;
- pushing community-health files to ODOO-ALTERNATIVE.

### Exact commands to run after authentication (do not run until authorised)

```powershell
# 1. Correct the stale release metadata
gh release edit v1.3.0 `
  --repo SHIVAM73566/venturex-deploy-action `
  --title "v1.3.0 - VentureX ERP & CRM Deploy" `
  --notes-file RELEASE_NOTES_v1.3.0_CORRECTED.md

# 2. Verify, then push local fixes on an explicitly reviewed file set
git -C C:\MY_ERP status --short
git -C C:\MY_ERP add <explicit files>
git -C C:\MY_ERP commit -m "<reviewed message>"
git -C C:\MY_ERP push origin main

# 3. Add ODOO-ALTERNATIVE community files (after setting the correct remote)
git -C C:\MY_ERP remote -v
```

No commit, push, tag, PR, release edit or publication has been performed.

---

## 7. Verdict

- The **Marketplace listing is live and valid** (`v1.3.0`, CI success, HTTP 200). The third-party/not-certified notice is normal.
- **No current workflow failure** exists on any repository. The two historical failures are diagnosed and superseded.
- The **remaining GitHub work is authentication-gated**, not code-gated: stale release title, remote community-health files, branch protection and a live Action execution.
- The Action README’s stale “484 tests (1,607 assertions)” claim has been replaced with the verified product-suite result (**690 tests / 24,842 assertions**) and an explicit note that no live server deployment was executed.
