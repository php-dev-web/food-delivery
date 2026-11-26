<?php

$orderPersonalDataRetentionDays = filter_var(
    env('ORDER_PERSONAL_DATA_RETENTION_DAYS'),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 3650]],
);
$mobileBuildArtifactRetentionDays = filter_var(
    env('MOBILE_BUILD_ARTIFACT_RETENTION_DAYS', 90),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 3650]],
);

return [
    'photon' => [
        'url' => env('PHOTON_GEOCODER_URL', 'https://photon.komoot.io'),
        'proxy' => env('PHOTON_GEOCODER_PROXY'),
    ],
    'platform' => [
        'frontend_url' => env('PLATFORM_FRONTEND_URL', env('APP_URL')),
        'trial_days' => (int) env('PLATFORM_TRIAL_DAYS', 14),
        'trial_limits' => [
            'products' => (int) env('PLATFORM_TRIAL_MAX_PRODUCTS', 50),
            'branches' => (int) env('PLATFORM_TRIAL_MAX_BRANCHES', 1),
            'domains' => (int) env('PLATFORM_TRIAL_MAX_DOMAINS', 1),
        ],
    ],
    'mobile' => [
        'api_base' => env('MOBILE_PUBLIC_API_BASE'),
        'build_disk' => env('MOBILE_BUILD_DISK', 'local'),
        'artifact_retention_days' => $mobileBuildArtifactRetentionDays === false
            ? null
            : $mobileBuildArtifactRetentionDays,
        'android_signing' => [
            'keystore_path' => env('MOBILE_ANDROID_KEYSTORE_PATH'),
            'keystore_password' => env('MOBILE_ANDROID_KEYSTORE_PASSWORD'),
            'key_alias' => env('MOBILE_ANDROID_KEY_ALIAS'),
            'key_password' => env('MOBILE_ANDROID_KEY_PASSWORD'),
        ],
        'ios_signing' => [
            'enabled' => (bool) env('MOBILE_IOS_BUILD_ENABLED', false),
            'team_id' => env('MOBILE_IOS_TEAM_ID'),
            'provisioning_profile_template' => env('MOBILE_IOS_PROVISIONING_PROFILE_TEMPLATE'),
            'signing_identity' => env('MOBILE_IOS_SIGNING_IDENTITY'),
            'export_method' => env('MOBILE_IOS_EXPORT_METHOD', 'app-store-connect'),
        ],
    ],
    'billing' => [
        'provider' => env('BILLING_PROVIDER', 'yookassa'),
        'return_url' => env('BILLING_RETURN_URL', env('APP_URL')),
        'recurring' => [
            'enabled' => env('BILLING_RECURRING_ENABLED', false),
        ],
        'yookassa' => [
            'shop_id' => env('YOOKASSA_SHOP_ID'),
            'secret_key' => env('YOOKASSA_SECRET_KEY'),
            'api_url' => env('YOOKASSA_API_URL', 'https://api.yookassa.ru'),
        ],
    ],
    'iiko' => [
        'base_url' => env('IIKO_BASE_URL', 'https://api-ru.iiko.services'),
        'app_id' => env('IIKO_APP_ID'),
        'client_secret' => env('IIKO_CLIENT_SECRET'),
        'webhook_url' => env('IIKO_WEBHOOK_URL'),
    ],
    'platform_domain_target' => env('PLATFORM_DOMAIN_TARGET'),
    'platform_admin_email' => env('PLATFORM_ADMIN_EMAIL'),
    'platform_admin_password' => env('PLATFORM_ADMIN_PASSWORD'),
    'demo' => [
        'owner_email' => env('DEMO_OWNER_EMAIL'),
        'owner_password' => env('DEMO_OWNER_PASSWORD'),
    ],
    'orders' => [
        'personal_data_retention_days' => $orderPersonalDataRetentionDays === false
            ? null
            : $orderPersonalDataRetentionDays,
    ],
];
