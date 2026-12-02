<?php

declare(strict_types=1);

// The API's scheduled work, from cron (cPanel → Cron Jobs) every 15 minutes:
//
//   */15 * * * * php /home/<account>/<api folder>/bin/cron.php
//
// - sends the emails that wait for it: back-in-stock alerts and newsletter batches, within the hourly email budget
//   (Admin → Newsletter);
// - once a day, the clean-ups (old guest carts, expired logins and links, unconfirmed newsletter sign-ups…).
// Running it more often, or twice at once, does no harm beyond sending a batch earlier.

use App\Core\App;
use App\Services\DailyJob;
use App\Services\MailQueue;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = App::create(dirname(__DIR__));
$mail = $app->container->get(MailQueue::class)->run();
echo "Emails sent: {$mail['alerts']} back-in-stock, {$mail['newsletters']} newsletter" . ($mail['failed'] > 0 ? ", {$mail['failed']} failed" : '') . PHP_EOL;

$daily = $app->container->get(DailyJob::class)->runIfDue();
if ($daily !== null) {
    echo 'Daily clean-ups: ' . implode(', ', array_map(static fn (string $what, int $count): string => "{$what} removed: {$count}", array_keys($daily), $daily)) . PHP_EOL;
}
