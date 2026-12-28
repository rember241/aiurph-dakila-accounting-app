## Dakila Free Accounting

- Preserve the `free_accounting` profile, existing login, company scoping and stored journal history. Accounting owns funds. Keep business modules, posting assignments, expanded administration and financial pilots out of the Free source tree. Keep read-only protections for archived references and test with and without legacy columns.
- Company Settings is limited to identity and contact details. Require `accounting.read` to view and verified current-company ownership to edit. Never serialize the entire company row or include contact values in audit events.
- Accounting owns the single PHP declaration and its audit evidence. Keep legacy books unconfirmed until owner review. Never infer currency from a user, relabel missing evidence, or convert journal amounts. Keep appearance personal and assert the original actor on saves and onboarding declarations.
- Check [Architecture](docs/Architecture.md) before changing a posting, report or access rule. Use [Development](docs/Development.md) for isolated tests. Use synthetic records and disposable databases; financial tests can reset the selected database.
- Match the [existing UI](.stitch/DESIGN.md). Test role boundaries, keyboard operation, narrow screens, exact amounts and print/export scope. Treat unavailable figures separately from zero.
- Keep local environments, generated files, database dumps and secrets out of Git. Preserve `LICENSE` and `NOTICE.md`. Publication and deployment require separate approval.

## Graphify

Use the local knowledge graph at `graphify-out/graph.json` to navigate the Laravel backend and Next.js frontend.

- For codebase questions, start with `graphify query "<question>"` when the graph exists. Use `graphify explain "<symbol>"` for a symbol or `graphify path "<A>" "<B>"` to trace a relationship. Verify details against the source.
- Build the local index with `graphify extract . --code-only` and refresh it after code changes with `graphify update .`.
