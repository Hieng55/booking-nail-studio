<?php
return [
    'admin_password'=>'test-admin-only',
    'telegram_bot_token'=>'',
    'telegram_chat_id'=>'',
    'timezone'=>'America/New_York',
    'session_idle_timeout'=>1800,
    'session_absolute_timeout'=>28800,
    'login_max_attempts'=>5,
    'login_lockout_seconds'=>900,
    'booking_max_submissions'=>5,
    'booking_rate_window'=>600,
    'booking_storage'=>'mysql',
    'database'=>['host'=>'127.0.0.1','port'=>33078,'name'=>'nail_test','user'=>'nail_test_user','password'=>'test-app-only','charset'=>'utf8mb4'],
    'booking_json_soft_limit_mb'=>20,
    'database_soft_limit_mb'=>1600,
];
