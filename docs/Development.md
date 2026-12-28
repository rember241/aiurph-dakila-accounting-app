# Developing and verifying Free Accounting

Use the [local setup](../README.md#local-setup) on a private development machine. The existing app uses Laravel 12, Sanctum 4, Next.js 16 and MUI 7. The accounting update keeps the dependency manifests and lockfiles unchanged. The checks below used installed dependencies, PHP 8.5.2, Node 22.16.0, PostgreSQL 18 and SQLite. A fresh installation with every supported package manager has not been verified.

## Upgrading a Free database

1. Back up the database and application keys securely. Rehearse on an isolated copy before any real upgrade. Record the migration state, row counts and posted balances per company and fund. Verify the existing application login and role assignments.
2. Check for duplicate fund names. This read-only query matches the unique index, including inactive funds and excluding soft-deleted rows:

   ```sql
   SELECT company_id, lower(name), count(*)
   FROM fund_sources
   WHERE company_id IS NOT NULL AND deleted_at IS NULL
   GROUP BY company_id, lower(name)
   HAVING count(*) > 1;
   ```

   Any result needs an accountant's review. The migration stops before creating the index. Preserve journal links; never merge or delete funds to silence an upgrade error.
3. In `accountingsystem-backend`, verify the target connection with `php artisan migrate:status`. Run `php artisan migrate` on the rehearsal copy. Earlier migrations enforce fund names, add nullable journal VAT provenance, create encrypted command receipts and add a manual input VAT designation that defaults to false. The currency and appearance migrations add an empty `ledger_currencies` table and nullable `users.theme_mode`. Never run demo seeders on an existing database.
4. Compare the original records and balances, verify access and run the checks below. Check the stored company mappings, archived source links, journals, journal lines, fund totals and audits before and after. A current Free installation can have no pending migrations. Earlier migration identifiers may remain in the database for removed features. Leave them and the associated data intact. Never run `migrate:fresh`, rollback an older batch or drop tables to match a fresh installation.
5. A repeat migration should have no work. Rollback guards protect used receipts, tax evidence and confirmed currency declarations. For a failed rehearsal, restore the isolated backup before retrying. Preserve declaration and audit evidence together if reverting application code.

## Backend checks

Run in `accountingsystem-backend` with a **disposable testing database**. Check `APP_ENV=testing`, the resolved database, the session and cache stores, any `DB_URL` override, and cached configuration before running PHPUnit. The suite can recreate tables. Never point it at a working company database.

```sh
php artisan route:list --path=api/v1
php vendor/bin/phpunit --filter 'FreeAccountingBoundaryTest|FundSourcesApiTest|FundSourceActivityApiTest|FundOverviewApiTest|CashFlowApiTest'
php -d memory_limit=512M vendor/bin/phpunit --filter 'SettingsApiTest|CurrentTenantAccessApiTest|CompanySetupApiTest|JournalEntriesApiTest'
php -d memory_limit=512M vendor/bin/phpunit
```

Run on SQLite in memory and on a separate disposable PostgreSQL database ending in `_test`. Use the test origins from `.env.example` (including `127.0.0.1:3001`) even if a development server uses another port. Five journal and four currency concurrency checks require PostgreSQL. The fiscal year seeder test skips where `FiscalYearPeriodSeeder` is absent.

Verify that a balanced `100.25` posting remains `100.25` on each side after owner confirmation. Test qualified review, invalid audit evidence, stale versions, simultaneous changes, cross-company isolation and failed audit rollback. Repeat exports and print in both themes. Check two users on one browser, a second browser, OS changes, keyboard retry and a draft journal while saving appearance.

The full suite covers all three Free modules. Exercise both onboarding chart choices. Assert that brand-new databases have no accounting assignments, cheque tables or business workflow tables. On a disposable older schema, verify that saved assignments still prevent deletion or conflicting VAT use, and that an owner profile edit leaves them intact. If totals or links differ, stop and restore the rehearsal backup before investigating.

## Frontend checks

Run from `accountingsystem-frontend`. Set the server's `LARAVEL_API_URL` and the browser's `NEXT_PUBLIC_APP_URL` before building. Use a consistent hostname for session cookies. With the locked dependencies installed:

```sh
npm run build:icons
node --import tsx --test 'src/**/*.test.ts' 'src/**/*.test.tsx' 'tests/**/*.test.ts' 'tests/**/*.test.tsx'
npm run lint
./node_modules/.bin/tsc --noEmit
npm run build
```

Test the production build against a separate synthetic database. Check sign-in, dashboard, a saved and reloaded company name, account-to-ledger navigation, numbered register pages and keyboard actions. Compare [the two-fund example](Architecture.md#reading-and-reconciling-funds) in the screen, CSV and print output. Confirm search and an open detail dialog do not narrow printed totals. Change a fund from a second tab and verify a stale download is rejected. Repeat at phone width with accounting-only and journal-only readers. Check that restricted actions and Paid workflows remain unavailable.

For session recovery see [authentication recovery](AUTHENTICATION_RECOVERY.md). After a network failure, check the journal register before making a new submission. Reuse the same transaction key only for an unchanged retry.
