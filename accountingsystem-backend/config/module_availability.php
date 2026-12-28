<?php

return [
    'profile' => 'free_accounting',

    // Users and IdentityAccess still load as infrastructure for company sessions.
    'enabled' => [
        'identityaccess',
        'accounting',
        'journal',
        'period',
        'roles',
    ],

    // Deny historical grants even for an owner with full access.
    'disabled' => [
        'customers',
        'sales',
        'expenses',
        'inventory',
        'users',
        'dashboard_reports',
        'org_units',
        'settings',
    ],
];
