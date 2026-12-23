<?php

return [
    /*
    |--------------------------------------------------------------------------
    | RevenueCat Webhook Authorization Secret
    |--------------------------------------------------------------------------
    |
    | Expected value of the Authorization header sent by RevenueCat webhooks.
    |
    */
    'webhook_auth' => env('REVENUECAT_WEBHOOK_AUTH'),

    /*
    |--------------------------------------------------------------------------
    | Accept Sandbox Events
    |--------------------------------------------------------------------------
    |
    | Whether events with environment "SANDBOX" should update family plans.
    | Disabled by default; set REVENUECAT_ACCEPT_SANDBOX=true to enable.
    |
    */
    'accept_sandbox' => (bool) env('REVENUECAT_ACCEPT_SANDBOX', false),

    /*
    |--------------------------------------------------------------------------
    | Plan Limits
    |--------------------------------------------------------------------------
    |
    | Null limits indicate unlimited access for that plan tier.
    |
    */
    'plans' => [
        'free' => [
            'member_limit' => 2,
            'recurring_limit' => 1,
            'owned_families_limit' => 2,
            'history_days' => 90,
        ],
        'pro' => [
            'member_limit' => 5,
            'recurring_limit' => null,
            'owned_families_limit' => 5,
            'history_days' => 365,
        ],
        'max' => [
            'member_limit' => null,
            'recurring_limit' => null,
            'owned_families_limit' => null,
            'history_days' => 1825,
        ],
    ],
];
