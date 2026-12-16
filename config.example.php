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
    // Warning capacity for bookings.json. JSON is decoded into PHP memory, so keep this well below the hosting disk quota.
    'booking_json_soft_limit_mb' => 20,
];
