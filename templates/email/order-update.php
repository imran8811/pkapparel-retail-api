<?php
/**
 * An order update (shipped, delivered, cancelled, returns…), to the customer or to the shop.
 * Variables: $heading, $paragraphs (plain text, escaped here), $link, $button, $summary (bool: add the order summary),
 * $order (Order::present), $e (escaper).
 */
?>
<h1 style="margin:0 0 12px;font-size:20px;"><?= $e($heading) ?></h1>
<p style="margin:0 0 14px;">Order <strong style="font-family:monospace;"><?= $e($order['order_no']) ?></strong></p>
<?php foreach ($paragraphs as $paragraph): ?>
  <p style="margin:0 0 14px;"><?= $e($paragraph) ?></p>
<?php endforeach; ?>
<?php if (!empty($summary)): ?>
  <?php require __DIR__ . '/partials/order-summary.php'; ?>
<?php endif; ?>
<p style="margin:8px 0 0;">
  <a href="<?= $e($link) ?>" style="display:inline-block;background:#e57a2e;color:#070c1f;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:999px;"><?= $e($button) ?></a>
</p>
