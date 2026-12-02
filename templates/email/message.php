<?php
/**
 * A short message: a heading, paragraphs (plain text, escaped here; line breaks kept), an optional photo and an
 * optional button. Used by back-in-stock alerts, newsletters, the newsletter confirmation and notices to the shop.
 * Variables: $heading, $paragraphs, $image (optional: ['url', 'alt']), $button (label, optional), $link, $e (escaper).
 */
?>
<h1 style="margin:0 0 14px;font-size:20px;"><?= $e($heading) ?></h1>
<?php if (!empty($image)): ?>
  <p style="margin:0 0 16px;">
    <a href="<?= $e($link ?? '') ?>"><img src="<?= $e($image['url']) ?>" alt="<?= $e($image['alt']) ?>" width="240" style="display:block;max-width:100%;height:auto;border-radius:12px;border:0;"></a>
  </p>
<?php endif; ?>
<?php foreach ($paragraphs as $paragraph): ?>
  <p style="margin:0 0 14px;"><?= nl2br($e($paragraph)) ?></p>
<?php endforeach; ?>
<?php if (!empty($button) && !empty($link)): ?>
  <p style="margin:8px 0 0;">
    <a href="<?= $e($link) ?>" style="display:inline-block;background:#e57a2e;color:#070c1f;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:999px;"><?= $e($button) ?></a>
  </p>
<?php endif; ?>
