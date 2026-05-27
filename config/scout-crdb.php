<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Fuzzy Similarity Threshold
    |--------------------------------------------------------------------------
    |
    | The default threshold used by the #[SearchUsingFuzzy] attribute when no
    | threshold is explicitly provided. Values range from 0.0 (very permissive,
    | accepts many typos) to 1.0 (requires exact match).
    |
    | Recommended starting value: 0.3
    |
    */

    'default_fuzzy_threshold' => env('SCOUT_CRDB_FUZZY_THRESHOLD', 0.3),

    /*
    |--------------------------------------------------------------------------
    | Database Connection
    |--------------------------------------------------------------------------
    |
    | The database connection name that the CrdbEngine should use when building
    | search queries. Set to null to use the application's default connection.
    |
    */

    'connection' => env('SCOUT_CRDB_CONNECTION', null),

];
