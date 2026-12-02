## Summary

Describe the change and why it is needed.

## Evidence

- [ ] `php artisan test` result recorded
- [ ] `vendor/bin/pint --test` passed
- [ ] `npm run build` passed
- [ ] `npm audit --omit=dev --audit-level=high` passed or findings documented
- [ ] `composer validate` / `composer audit` run where available
- [ ] Migration status reviewed; no destructive production migration included
- [ ] Security implications reviewed

## Scope

- [ ] No `.env`, secret, private key, database dump, or customer data included
- [ ] No unrelated generated artifacts included
- [ ] Backwards compatibility preserved or documented
- [ ] Documentation updated where behavior changed

## Risk

Describe residual risk or any check that is BLOCKED in the local environment.
