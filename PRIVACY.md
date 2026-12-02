# Privacy Policy

**Effective date:** 2026-11-30  
**Controller:** The organization operating the VentureX ERP & CRM instance ("Operator"). VentureX software is self-hosted; the publisher does not receive your business data.

## 1. Data we process

VentureX stores the data you or your administrators enter: company profiles, users, customers, leads, inventory, finance records, support tickets, uploaded documents and audit logs. Depending on configuration, the instance may also store session data, API tokens and encrypted AI-provider credentials.

## 2. Why we process it

- To deliver ERP/CRM features requested by the Operator.
- To authenticate users, enforce tenant isolation and keep audit trails.
- To send transactional email when mail is configured by the Operator.
- To call an AI provider **only when an authorized user explicitly requests an AI feature**. Sanitised prompts and the minimum necessary context are transmitted; secrets and PII are redacted by the AI shield.

## 3. Cookies and local storage

Essential cookies maintain sessions and CSRF protection; they cannot be disabled without breaking sign-in. A consent banner is shown by default. Non-essential analytics are not enabled by the application. If an Operator adds third-party analytics, they must obtain consent first and update this policy.

## 4. Retention and deletion

Operators configure retention for their own instance. Users can request export or deletion of their personal data through their administrator. On account deletion, access tokens and sessions are revoked; business records that must be retained for legal/accounting reasons are retained in the tenant only. The administrator can trigger downstream cleanup and purge according to the retention schedule in `docs/RETENTION_AND_PURGE.md` (operator-supplied schedule required before go-live).

## 5. Your choices and rights

Depending on jurisdiction you may request access, correction, export, deletion, restriction or objection. Contact your instance administrator. If the Operator cannot resolve a request, use the repository's `SECURITY.md` contact path for privacy escalations; do not include secrets in the report.

## 6. Processors

Payment processing is performed by Stripe when enabled. AI requests go to the provider selected by the Operator. Email is delivered through the configured mail provider. Each processor's terms and privacy policy govern their independent processing.

## 7. Security

Data is protected by tenant scoping, role-based access control, encrypted provider credentials, HTTPS enforcement, audit logging and regular dependency scanning. Report vulnerabilities privately as described in `SECURITY.md`. Never include real credentials in an issue.

## 8. Changes

Material changes will be versioned in `CHANGELOG.md` and published with the next release.
