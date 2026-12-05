<?php

/*
|--------------------------------------------------------------------------
| Super admin account
|--------------------------------------------------------------------------
|
| SUPER_ADMIN_EMAIL / _PASSWORD / _PHONE describe the main super admin account.
| Run `php artisan superadmin:sync` to create it (or update its role).
|
| SUPER_ADMIN_EMAILS (comma separated) lists extra accounts that should be
| treated as super admin even if their role says otherwise, e.g. for
| taking any exam as a test candidate.
|
*/

$extra = array_filter(array_map('trim', explode(',', (string) env('SUPER_ADMIN_EMAILS', ''))));
$main = trim((string) env('SUPER_ADMIN_EMAIL', ''));

return [
    'email' => $main !== '' ? $main : null,
    'password' => env('SUPER_ADMIN_PASSWORD'),
    'phone' => env('SUPER_ADMIN_PHONE'),
    'role' => env('SUPER_ADMIN_ROLE', 'super_admin'),
    'emails' => array_values(array_unique(array_filter(array_merge($main !== '' ? [$main] : [], $extra)))),
];
