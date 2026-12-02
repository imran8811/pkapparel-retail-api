<?php

declare(strict_types=1);

/*
 * Admin panel accounts. Every account can do everything in the admin.
 *
 *   php bin/create-staff.php --name="Your Name" --email=you@example.com
 *   php bin/create-staff.php --reset-password --email=you@example.com
 *   php bin/create-staff.php --deactivate --email=you@example.com   (and --activate)
 *   php bin/create-staff.php --list
 *
 * A new or reset password is generated and printed once. Change it under "My account" after logging in.
 */

use App\Core\App;
use App\Models\StaffUser;
use App\Services\TokenService;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['name:', 'email:', 'reset-password', 'deactivate', 'activate', 'list', 'help']);
$app = App::create(dirname(__DIR__));
$staff = $app->container->get(StaffUser::class);

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

if (isset($options['help']) || $options === []) {
    echo "Usage:\n";
    echo "  php bin/create-staff.php --name=\"Full Name\" --email=you@example.com\n";
    echo "  php bin/create-staff.php --reset-password --email=you@example.com\n";
    echo "  php bin/create-staff.php --deactivate|--activate --email=you@example.com\n";
    echo "  php bin/create-staff.php --list\n";
    exit(isset($options['help']) ? 0 : 1);
}

if (isset($options['list'])) {
    $rows = $staff->all();
    if ($rows === []) {
        echo "No staff accounts yet.\n";
    }
    foreach ($rows as $row) {
        printf(
            "#%-3d %-24s %-32s %-9s last login: %s\n",
            $row['id'],
            $row['name'],
            $row['email'],
            $row['is_active'] ? 'active' : 'off',
            $row['last_login_at'] ?? 'never',
        );
    }
    exit(0);
}

$email = mb_strtolower(trim((string) ($options['email'] ?? '')));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $fail('Give a valid --email.');
}
$existing = $staff->findByEmail($email);

if (isset($options['deactivate']) || isset($options['activate'])) {
    $existing ?? $fail("No account for {$email}.");
    $active = isset($options['activate']);
    $staff->setActive((int) $existing['id'], $active);
    if (!$active) {
        $app->container->get(TokenService::class)->revokeAll('staff', (int) $existing['id']);
    }
    echo $active ? "Switched on {$email}.\n" : "Switched off {$email} and ended its sessions.\n";
    exit(0);
}

$password = StaffUser::generatePassword();

if (isset($options['reset-password'])) {
    $existing ?? $fail("No account for {$email}.");
    $staff->updatePassword((int) $existing['id'], $password);
    $app->container->get(TokenService::class)->revokeAll('staff', (int) $existing['id']);
    echo "New password for {$email}: {$password}\n";
    echo "All sessions of this account were ended.\n";
    exit(0);
}

$name = trim((string) ($options['name'] ?? ''));
if ($name === '') {
    $fail('Give the person\'s --name.');
}
if ($existing !== null) {
    $fail("{$email} already has an account. Use --reset-password to give it a new password.");
}

$id = $staff->create($name, $email, $password);
echo "Created account #{$id} for {$name} <{$email}>\n";
echo "Password: {$password}\n";
echo "Log in at /admin/login and change the password under My account.\n";
