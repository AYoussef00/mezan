<?php

return [

    /*
    |--------------------------------------------------------------------------
    | HR module master switch
    |--------------------------------------------------------------------------
    |
    | When false, the fail-soft gateway always returns the fallback and never
    | enters HR domain code. Per-company opt-in still uses features_hr.
    |
    */
    'enabled' => (bool) env('HR_MODULE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Fail soft
    |--------------------------------------------------------------------------
    |
    | Exceptions thrown inside the HR gateway are reported and swallowed so
    | core sales / accounting requests are not aborted by an HR failure.
    |
    */
    'fail_soft' => (bool) env('HR_FAIL_SOFT', true),

];
