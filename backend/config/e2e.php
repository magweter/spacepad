<?php

/*
 * End-to-end release tests (scripts/e2e.sh). Only ever active on a local stage with a secret set;
 * see App\Http\Middleware\E2ESecret. Ids and the secret live in the developer's local env file,
 * never in this repository.
 */
return [
    'secret' => (string) env('E2E_SECRET', ''),
    'displays' => array_values(array_filter(array_map('trim', explode(',', (string) env('E2E_DISPLAYS', ''))))),
    'token_backup' => env('E2E_TOKEN_BACKUP', storage_path('app/e2e-token-backup.json')),
];
