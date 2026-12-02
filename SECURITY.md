# Security Policy — VentureX ERP & CRM

## Supported versions

| Version | Supported |
|---|---|
| 2.7.x | Yes |
| < 2.7 | No — upgrade before reporting |

## Reporting a vulnerability

Please **do not** open a public issue for a security vulnerability and do not include secrets, customer data, tokens, passwords, or private keys in a report.

Use GitHub's private vulnerability reporting form for this repository:

`https://github.com/SHIVAM73566/VentureX-ERP-CRM/security/advisories/new`

If private reporting is unavailable, email `chaturvedishivam179@gmail.com` with the subject `SECURITY: VentureX ERP & CRM`. Include only:

- affected version and component,
- reproduction steps that do not expose real customer data,
- impact assessment,
- suggested remediation, if known.

## Response expectations

- Acknowledgement: within 72 hours where possible.
- Initial triage: within 7 days where possible.
- Fix or mitigation: prioritized by severity; critical issues are handled first.
- Coordinated disclosure: reporter and maintainer agree on timing before public disclosure.

## Scope

This policy covers the VentureX ERP & CRM Laravel application, its release artifacts, documentation repository, and the separate `venturex-deploy-action` repository.

Out of scope: third-party hosting providers, buyer-managed infrastructure, and commercial marketplace accounts unless explicitly agreed in writing.

## Safe development rules

- Never commit `.env`, private keys, API tokens, database dumps, customer exports, or logs containing personal data.
- Use placeholders only in `*.env.example` files.
- Keep `APP_DEBUG=false` outside a disposable local workstation.
- Rotate any credential that may have been exposed; do not rely on deleting a commit alone.
- Report suspected exposure immediately through the private channel above.
