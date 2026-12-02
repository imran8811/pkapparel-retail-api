<?php
/**
 * An order's items, totals and delivery address, included by the order emails.
 * Variables: $order (Order::present), $e (escaper).
 */

use App\Core\Money;

$cell = 'padding:8px 0;border-bottom:1px solid #eee8dc;font-size:14px;vertical-align:top;';
$num = $cell . 'text-align:right;white-space:nowrap;';
$address = $order['address'];
?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;border-collapse:collapse;">
  <?php foreach ($order['items'] as $item): ?>
    <tr>
      <td style="<?= $cell ?>">
        <strong><?= $e($item['product']['name']) ?></strong><br>
        <span style="color:#5c6170;font-size:13px;"><?= $e($item['color']) ?> · Size <?= $e($item['size']) ?></span>
      </td>
      <td style="<?= $num ?>"><?= (int) $item['quantity'] ?> × <?= $e(Money::format($item['price_paisa'])) ?></td>
      <td style="<?= $num ?>padding-left:12px;"><?= $e(Money::format($item['line_paisa'])) ?></td>
    </tr>
  <?php endforeach; ?>
  <tr>
    <td style="<?= $cell ?>" colspan="2">Subtotal</td>
    <td style="<?= $num ?>"><?= $e(Money::format($order['subtotal_paisa'])) ?></td>
  </tr>
  <?php if (!empty($order['discount_paisa'])): ?>
    <tr>
      <td style="<?= $cell ?>" colspan="2">Discount (<?= $e($order['discount_code']) ?>)</td>
      <td style="<?= $num ?>">-<?= $e(Money::format($order['discount_paisa'])) ?></td>
    </tr>
  <?php endif; ?>
  <tr>
    <td style="<?= $cell ?>" colspan="2">Delivery</td>
    <td style="<?= $num ?>"><?= $e(Money::format($order['delivery_paisa'])) ?></td>
  </tr>
  <tr>
    <td style="padding:10px 0 4px;font-size:15px;" colspan="2"><strong>Total, cash on delivery</strong></td>
    <td style="padding:10px 0 4px;font-size:15px;text-align:right;white-space:nowrap;"><strong><?= $e(Money::format($order['total_paisa'])) ?></strong></td>
  </tr>
</table>
<p style="margin:0 0 18px;font-size:14px;line-height:1.6;">
  <strong>Delivery to</strong><br>
  <?= $e($order['name']) ?>, <?= $e($order['phone']) ?><br>
  <?= $e($address['line1']) ?><?= $address['line2'] ? ', ' . $e($address['line2']) : '' ?><br>
  <?= $e($address['city']) ?><?= $address['postal_code'] ? ' ' . $e($address['postal_code']) : '' ?>
  <?php if (!empty($order['note'])): ?><br><span style="color:#5c6170;">Note: <?= $e($order['note']) ?></span><?php endif; ?>
</p>
