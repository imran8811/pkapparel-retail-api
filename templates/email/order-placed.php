<?php
/**
 * Sent to the customer when their order is placed.
 * Variables: $order (Order::present), $link (the order's page), $e (escaper).
 */

use App\Core\Money;
?>
<h1 style="margin:0 0 12px;font-size:20px;">Thank you for your order, <?= $e($order['name']) ?>.</h1>
<p style="margin:0 0 6px;">Order number: <strong style="font-family:monospace;font-size:16px;"><?= $e($order['order_no']) ?></strong></p>
<p style="margin:0 0 20px;">We will pack it and send it to the address below. Please pay <strong><?= $e(Money::format($order['total_paisa'])) ?></strong> in cash when it arrives.</p>
<?php require __DIR__ . '/partials/order-summary.php'; ?>
<p style="margin:0;">
  <a href="<?= $e($link) ?>" style="display:inline-block;background:#e57a2e;color:#070c1f;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:999px;">View your order</a>
</p>
