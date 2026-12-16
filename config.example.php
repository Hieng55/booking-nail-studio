<?php
// Copy this file to config.php on cPanel and replace every placeholder.
return [
    'admin_password' => 'REPLACE_WITH_A_LONG_UNIQUE_PASSWORD',
    'telegram_bot_token' => 'REPLACE_WITH_BOTFATHER_TOKEN',
    'telegram_chat_id' => 'REPLACE_WITH_CHAT_OR_GROUP_ID',
    'timezone' => 'America/New_York',
    'session_idle_timeout' => 1800,
    'session_absolute_timeout' => 28800,
    'login_max_attempts' => 5,
    'login_lockout_seconds' => 900,
    'booking_max_submissions' => 5,
    'booking_rate_window' => 600,
    // Use "mysql" in production after creating a database and user in cPanel.
    // Keep "json" only for local development or rollback.
    'booking_storage' => 'json',
    'database' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'CPANEL_USER_DATABASE_NAME',
        'user' => 'CPANEL_USER_DATABASE_USER',
        'password' => 'REPLACE_WITH_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    // Safe-capacity indicators shown in Admin. These do not change the cPanel quota.
    'booking_json_soft_limit_mb' => 20,
    'database_soft_limit_mb' => 1600,
];
