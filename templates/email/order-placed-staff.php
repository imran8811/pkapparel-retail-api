<?php
/**
 * Sent to the shop (its contact email) when an order is placed.
 * Variables: $order (Order::present), $link (the order in the admin), $e (escaper).
 */

use App\Core\Money;
?>
<h1 style="margin:0 0 12px;font-size:20px;">New order <?= $e($order['order_no']) ?></h1>
<p style="margin:0 0 20px;"><?= (int) $order['item_count'] ?> item(s), <?= $e(Money::format($order['total_paisa'])) ?> cash on delivery, from <?= $e($order['name']) ?> (<?= $e($order['email']) ?>).</p>
<?php require __DIR__ . '/partials/order-summary.php'; ?>
<p style="margin:0;">
  <a href="<?= $e($link) ?>" style="display:inline-block;background:#0b132b;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:999px;">Open the order</a>
</p>
