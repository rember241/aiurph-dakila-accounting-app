# Roles UI Module

This module is the tenant-aware frontend role management interface under the Users domain.
It is connected to the Laravel backend through Next.js API proxy routes.

## Included

- Search and filters (status/access/department)
- Sortable role table
- Create/Edit role drawer
- Delete confirmation modal for custom roles
- Dynamic permission matrix by role key
- Permission scope controls (global or department, preserving existing own scope). Scope never expands the selected grants.
- System vs custom role indicators
- Single and bulk actions (enable/disable, read/write)
- Confirmation dialogs
- Loading, empty, and no-results states

Existing organization assignments are shown and filtered from the role records. Editing a role does not change its organization or membership.
