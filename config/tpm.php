<?php

$list = fn (?string $value) => array_values(array_filter(array_map(
    fn ($name) => strtolower(trim($name)), explode(',', (string) $value)
)));

return [
    // Active Directory / LDAP (Hume domain)
    'ldap' => [
        'enabled' => filter_var(env('LDAP_ENABLED', true), FILTER_VALIDATE_BOOL),
        'host' => env('LDAP_HOST', 'hume.net'),
        'port' => (int) env('LDAP_PORT', 389),
        'use_ssl' => filter_var(env('LDAP_USE_SSL', false), FILTER_VALIDATE_BOOL),
        'domain' => env('LDAP_DOMAIN', 'hume.net'),
        'base_dn' => env('LDAP_BASE_DN', 'DC=hume,DC=net'),
        // Optional look-up account, only used to list people in Plant Setup.
        'bind_user' => env('LDAP_BIND_USER'),
        'bind_password' => env('LDAP_BIND_PASSWORD'),
    ],

    // Local fallback administrator. No password set = the account is switched off.
    'local_admin' => [
        'user' => env('LOCAL_ADMIN_USER', 'admin'),
        'password' => env('LOCAL_ADMIN_PASSWORD'),
    ],

    // AD usernames that always get administrator access (comma-separated).
    'admin_users' => $list(env('ADMIN_USERS')),

    // Job-title words that give supervisor access.
    'supervisor_title_words' => ['supervisor', 'engineer', 'executive', 'manager', 'head', 'superintendent', 'foreman', 'lead'],

    // The Python system's MySQL database, read once by "php artisan tpm:import --mysql".
    'old_db' => [
        'host' => env('OLD_DB_HOST', '127.0.0.1'),
        'port' => env('OLD_DB_PORT', '3306'),
        'database' => env('OLD_DB_DATABASE', 'tpm_matrix'),
        'username' => env('OLD_DB_USERNAME', 'root'),
        'password' => env('OLD_DB_PASSWORD', ''),
    ],
];
