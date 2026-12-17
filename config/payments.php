<?php

declare(strict_types=1);

$rehearsalPrice = (int) env('PAYMENTS_REHEARSAL_PACKAGE_PRICE', 0);

return [
    // Off until prices and refund terms are signed off (plan D1, D4, D6); top-ups cannot be opened while false. Spending an existing balance stays open.
    'checkout_enabled' => (bool) env('PAYMENTS_CHECKOUT_ENABLED', false),
    'window_minutes' => (int) env('PAYMENTS_WINDOW_MINUTES', 30),
    'vip_discount_percent' => (int) env('PAYMENTS_VIP_DISCOUNT_PERCENT', 10),
    'reference_prefix' => env('PAYMENTS_REFERENCE_PREFIX', 'TKC'),
    'max_pending_orders' => (int) env('PAYMENTS_MAX_PENDING_ORDERS', 5),
    // shortcut: fixed amounts live in config, so a change needs a deploy; move to a table if marketing needs self-service.
    'top_up_amounts' => [50000, 100000, 200000, 500000, 1000000],

    'bank' => [
        'name' => env('PAYMENTS_BANK_NAME', 'BIDV'),
        'bin' => env('PAYMENTS_BANK_BIN', '970418'),
        'account_number' => env('PAYMENTS_ACCOUNT_NUMBER'),
        'account_name' => env('PAYMENTS_ACCOUNT_NAME'),
    ],

    'support_contact' => env('PAYMENTS_SUPPORT_CONTACT'),

    'sepay' => [
        'webhook_api_key' => env('SEPAY_WEBHOOK_API_KEY'),
    ],

    // shortcut: package terms live in config, so a price change needs a deploy; move to a table when marketing needs self-service pricing.
    // Orders snapshot these terms, so editing them never changes an existing order.
    'vip_packages' => array_filter([
        'vip_1m' => ['name' => 'VIP 1 tháng', 'price_vnd' => 69000, 'duration_days' => 30],
        'vip_3m' => ['name' => 'VIP 3 tháng', 'price_vnd' => 179000, 'duration_days' => 90],
        'vip_1y' => ['name' => 'VIP 1 năm', 'price_vnd' => 599000, 'duration_days' => 365],
        // Small real-money package for the Day 6 live transfer test; never offered in production.
        'vip_rehearsal' => $rehearsalPrice > 0 && env('APP_ENV') !== 'production'
            ? ['name' => 'VIP thử nghiệm', 'price_vnd' => $rehearsalPrice, 'duration_days' => 1]
            : null,
    ]),
];
