<?php
/**
 * Copy this file to config/local.php and change what you need.
 * config/local.php is ignored by git. Environment variables with the
 * same names take priority over the values here.
 */
return [
    'DB_HOST' => 'localhost',
    'DB_NAME' => 'procurement_platform',
    'DB_USER' => 'root',
    'DB_PASS' => '',

    'APP_URL' => 'http://localhost/procurement',
    'APP_TIMEZONE' => 'Africa/Lusaka',
    'APP_DEBUG' => '0',               // 1 shows PHP errors on screen; never use in production

    'BUDGET_ENFORCEMENT' => 'warn',   // off, warn or block
    'ENABLE_AUTO_APPROVE' => '0',     // 1 honours {"auto_approve": true} in approval rules

    'MAIL_TRANSPORT' => 'off',        // off, mail (PHP mail()) or log (write to MAIL_LOG)
    'MAIL_FROM' => 'procurement@example.com',
    'MAIL_LOG' => '',
];
