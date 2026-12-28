# Dakila Free Accounting

A focused accounting application built with Laravel, Next.js, PostgreSQL, and the existing Sneat/MUI template.

## Included

- Accounting dashboard with revenue, expenses, net income, assets, liabilities, and equity.
- Chart of accounts, taxes and transaction numbering. Choose accounts directly in manual journals.
- Fund Sources, posted activity by account, Fund Overview, journal drill-downs, CSV and printing.
- Journal entries, general ledger, trial balance, income statement, balance sheet, and cash flow.
- Fiscal years and accounting periods.
- **Account menu → Profile settings → Appearance** saves Light, Dark or System for your account across browsers. System follows your device. The toolbar shortcut changes the same preference.
- Company-scoped roles and permissions. Under **Administration → Company Settings**, accounting readers can view the current company. Its owner can edit the name, display name, email, phone and address. The time zone is read-only.

Free ships IdentityAccess, Users and Accounting. Sales, Customers, Expenses, Inventory, expanded administration, Accounting Defaults and cheque processing are outside this edition. Existing books retain their archived references. See [upgrade checks](docs/Development.md#upgrading-a-free-database) before upgrading.

### Ledger currency

New company setup preselects Philippine peso (PHP). Confirm it on the review step or choose **Leave unconfirmed**. Existing companies start in ledger units. To resolve the notice, the current owner can open **Accounting Setup → Ledger currency** and review the company, dates and activity. Confirm only when all balances and periods are PHP. Books with entries also require a qualified accountant's review. Leave mixed, uncertain or non-PHP books unconfirmed.

Confirmation applies to the whole ledger and does not convert or change any amounts. Reports and exports identify PHP after confirmation. Regenerate earlier reports before downloading. A mistaken declaration needs separate review; there is no currency switch or reset.

### Working with funds

1. In **Accounting Setup → Fund Sources**, create a fund for each purpose or restriction. Select an active fund when entering a journal. Deactivate a used fund to preserve its history.
2. Open the activity action beside the fund to review posted debits and credits by account. Use **Financial Reports → Fund Overview** to compare opening position, operations, other changes and closing position. Select an amount to see its accounts and journal lines.
3. Compare closing position (assets less liabilities) to equity and unclosed earnings. Review unassigned entries and discrepancies before relying on the totals. Direct equity entries can include transfers; verify both entries separately.
4. Before closing the final period or switching fiscal years, have an accountant post any necessary closing journals so each fund has zero net earnings for that year. No automatic transfer is made.

Voiding an eligible posted manual journal changes historical reports that include its date.

## Requirements

- PHP 8.3+ and Composer 2, with the extensions required by Composer (including BCMath and PostgreSQL PDO).
- Node.js 20.9+ and pnpm for the setup below.
- PostgreSQL and a database created for the application.

## Local setup

Run these commands from the repository root in two separate terminals.

### Backend

```bash
cd accountingsystem-backend
composer install
cp .env.example .env
php artisan key:generate
```

Set `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`. Then initialize a **new local database**:

```bash
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

For an existing database, follow the [upgrade checks](docs/Development.md#upgrading-a-free-database) before `php artisan migrate`. Never reseed or reset it. `database/seeders/DatabaseSeeder.php` defines a local demo login; keep seeded environments private.

### Frontend

```bash
cd accountingsystem-frontend
pnpm install --node-linker hoisted --frozen-lockfile
cp .env.example .env.local
npm run dev
```

Open [http://127.0.0.1:3001](http://127.0.0.1:3001). The example environment points both browser and server API requests to `http://127.0.0.1:8000`. Keep the hostname consistent across the browser, frontend, and backend.

## Development and checks

The checked versions include Laravel 12.57.0, Laravel Modules 12.0.5, Next.js 16.1.6, React 19.2.3, TypeScript 5.9.3 and Tailwind CSS 4.1.17. See [Development](docs/Development.md) for isolated database checks, frontend tests, lint and build commands. See [Architecture](docs/Architecture.md) for the permission and reporting contracts and [Design](.stitch/DESIGN.md) for the accounting UI.

## Repository contents

| Path | Purpose |
| --- | --- |
| `accountingsystem-backend/` | Laravel API, modules, migrations, and tests |
| `accountingsystem-frontend/` | Next.js app, template components, and frontend tests |
| `docs/` | Developer reference and authentication recovery behavior |
| `LICENSE` | Repository license |

See the [developer guide](docs/PROJECT_DOCUMENTATION.md) for architecture, checks, deployment, and troubleshooting, and [authentication recovery](docs/AUTHENTICATION_RECOVERY.md) for session behavior.

## License and credits

The repository uses the [GNU Affero General Public License v3.0](LICENSE). See [NOTICE.md](NOTICE.md) for the incorporated MIT-licensed accounting components. The commercial Sneat template, Satoshi fonts, logo and artwork have their own terms. Confirm redistribution rights before publishing a build or its source.

Original contributors: [@talismantimpac](https://github.com/talismanjt) and @marcabanilla.
