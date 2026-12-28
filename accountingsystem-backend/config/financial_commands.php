<?php

return [
    // Enable once all integrations send stable keys. Browser commands always require one.
    'require_keys' => env('FINANCIAL_COMMANDS_REQUIRE_KEYS', false),
];
