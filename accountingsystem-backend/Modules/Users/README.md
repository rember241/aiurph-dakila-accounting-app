# Users in Free Accounting

Sanctum authenticates the APIs below. A user works in one current company, resolved by `CompanyContextService` from ownership or active membership. A company or tenant header can assert that context, never select another company.

## Onboarding and access

- `GET /api/v1/me/onboarding-status` checks whether the account needs its initial company.
- `POST /api/v1/me/onboarding/company-setup` creates the company, owner membership, roles, optional head office and fiscal year with twelve periods in one transaction. Choose `empty` or `generated` for `accounts_setup.mode`. Neither assigns posting defaults.
- `GET /api/v1/company`, `/api/v1/companies` and `/api/v1/companies/{company}` expose the current company. `/api/v1/tenants` and `/api/v1/tenants/{tenant}` are deprecated read-only aliases.
- `GET /api/v1/me/access` returns company identifiers, owner access, effective abilities and disabled modules. Only accounting, journal, period and roles permissions are assignable. Historical grants outside this list do not authorize access.
- `/api/v1/roles` and its detail, status and stats routes require the corresponding `roles.read`, `roles.create`, `roles.write` or `roles.delete` ability. Only the owner may edit the admin role. Existing organization links and membership restrictions remain in effect.

## Company Settings

`GET /api/v1/settings/company` requires `accounting.read`. The `data` object contains `id`, `name`, `display_name`, `email`, `phone`, `address`, `timezone`, `version` and `can_edit`.

Only the current owner can `PATCH` this path. Include `X-Actor-ID`, `X-Company-ID` and `X-Company-Version` from the authenticated context and latest read. Send one or more of `name` (nonblank, up to 160 characters), `display_name` (160), `email` (120), `phone` (40) and `address` (500). Except for `name`, send `null` to clear a value. Omitted fields are unchanged. Unexpected fields fail validation.

A stale version returns `409`; reload before editing again. A context conflict also returns `409` with `X-Session-Changed: 1`; discard the form and reload the workspace. The write locks the owner and company, verifies scope again, and records only changed field names and audit metadata in the same transaction. Existing archived columns are not profile fields.
