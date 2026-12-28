# Free accounting architecture

The Next.js app sends browser requests through `/api/laravel` to the Laravel API. Sanctum verifies the session. The backend resolves the user's current company and checks effective abilities before reading or changing its records. PostgreSQL is the primary store; SQLite supports isolated regression checks.

## Ownership and access

| Area | Entry points | Responsibility |
| --- | --- | --- |
| IdentityAccess | `/api/login`, `/api/logout`, `/api/me` | Existing sign-in and session recovery |
| Users | `/api/v1/me/access`, onboarding, `/users/roles` | Current company, membership and role infrastructure |
| Accounting | `/home`, `/accounting/setup/*` | Dashboard, chart, defaults, funds, taxes, series and period management |
| Accounting | `/accounting/transactions/journal-entries`, `/accounting/books/ledger` | Drafts, posting, voids, account activity and history |
| Accounting | `/accounting/reports/*` | Trial balance, income statement, balance sheet, cash flow and Fund Overview |

`modules_statuses.json` loads three modules. `config/module_availability.php` keeps the `free_accounting` profile and restricts permissions to identity, accounting, journals, periods and roles. Historical references to disabled modules protect linked journals. They do not grant access to those workflows. Free reports use posted accounting records alone.

`Modules/Accounting/routes/api.php` is the API contract. Dashboard, General Ledger, Fund Overview and statements require `accounting.read`. Journal readers can also access setup options and individual fund activity. Opening the original journal requires `journal.read`. Updating defaults requires both `accounting.read` and `accounting.write` because the response includes all five assignments. Account choices and audit records belong to the active company.

## Posting and concurrency

- `AccountingBoundary` binds the authenticated actor and company before requests run. Browser requests assert that context with `X-Browser-Session`, `X-Actor-ID` and `X-Company-ID`. A mismatch blocks the workspace until reload. The server derives authority from the authenticated session and current membership.
- Browser journal commands send an `Idempotency-Key` for each intent. Unchanged retries use the same key. `FinancialCommandService` binds the result to the company, actor, operation and payload and stores an encrypted receipt within the write transaction. Keep receipts and the keys needed to decrypt them. A replay still requires access. Edited or transitioned journals also carry the reviewed `X-Journal-Version`.
- Journals require a valid date, an eligible period, active company fund and series, supported posting accounts, valid amounts and balanced sides. A generated input VAT debit is counted once. Legacy lines with unknown provenance remain unknown. Edits are restricted to eligible drafts.
- A void changes the status of an eligible manual entry in place. This affects reports for the original posting date. The warning precedes confirmation. A source-linked entry cannot be voided as a manual journal. No linked reversal is generated.
- The last final period closure and rollover check posted net revenue less expenses separately for each fund in the outgoing year. Opposite balances across funds cannot offset each other. The guard checks net earnings; it does not prove each temporary account has a zero balance. If historical earnings lack a valid fund, stop and request accounting review. Do not reassign old entries automatically.

## Reading and reconciling funds

`GET /api/v1/fund-sources/{fundSource}/activity` shows the selected fund's posted activity by account and paginated journal lines. The account CSV covers the entire applied period. Inactive funds retain history. Used funds can be deactivated; deletion is restricted to unused records.

`GET /api/v1/fund-overview?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD` returns company and per-fund positions. Dates are inclusive calendar days. Opening uses posted activity before the first day. Closing is assets less liabilities through the last day. Operating result excludes closing journals. Other changes include direct equity movements. The reconciliation difference compares closing position with equity and cumulative unclosed earnings. Position alone says nothing about available cash or spending authority.

Missing, null and foreign fund references appear under **Unassigned** without disclosing foreign identifiers. Review exceptions even if the company difference is zero. Invalid amounts or dates can block a report. Overlapping or missing fiscal years leave prior earnings unknown; the balance sheet retains cumulative earnings. Ambiguous cash allocations are shown for classification review.

Each versioned download or drill-down uses the original dates and `X-Report-Version`. Regenerate after a conflict. Fund Overview search filters visible rows only; company totals, the positions CSV and printing retain all funds. CSV contains fund rows without an extra company row. Add each column once. No currency is inferred or converted.

For example, A opens at 100,000 and earns 40,000 less 15,000. Recording a 20,000 equity movement out of A and into B yields A 105,000, B 20,000 and combined 125,000. The entries commit independently. Check both journals: the ledger has no transfer identifier to prove pairing or detect a missing side.
