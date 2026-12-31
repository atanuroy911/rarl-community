<?php
// Expects (from libs/EventThanks.php): $event, $name, $title, $note, $has, $cert, $next, $eventUrl
$t = fn($v) => htmlspecialchars(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
$red = BRAND_RED; $link = "color: {$red};";
?>
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; color: #333; line-height: 1.6;">
  <div style="text-align: center; padding: 20px 0;">
    <img src="<?= emailLogoUrl() ?>" width="40" height="40" style="border-radius:8px;" alt="RARL"/>
  </div>
  <div style="background: #ffffff; padding: 28px; border-radius: 12px; border: 1px solid #eee;">
    <h2 style="margin:0 0 16px; font-size:22px; line-height:1.3; color:#111;"><?= $t($title) ?></h2>
    <p>Dear <?= htmlspecialchars($name ?: 'participant') ?>,</p>
    <p><?= nl2br(htmlspecialchars(trim($note)), false) ?></p>
    <?php if ($eventUrl): ?>
    <div style="margin: 24px 0; text-align:center;">
      <a href="<?= $t($eventUrl) ?>" style="background: <?= $red ?>; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 999px; font-weight: bold; display: inline-block;">Open the event page</a>
      <?php if ($has): ?><p style="font-size:13px; color:#666; margin:10px 0 0;">With <?= $t(count($has) > 1 ? implode(', ', array_slice($has, 0, -1)) . ' and ' . end($has) : reset($has)) ?>.</p><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($cert): ?><p style="text-align:center; font-size:14px;"><a href="<?= $t(rtrim(SITE_URL, '/') . '/verify.php?id=' . $cert) ?>" style="<?= $link ?>">See your certificate</a></p><?php endif; ?>

    <p>If you have questions or suggestions, please reply to this email.</p>
    <p>Kind regards,<br>Robotics &amp; Automation Research Lab</p>

    <?php if ($next): ?><p style="font-size:14px; border-top:1px solid #eee; padding-top:16px; margin-top:22px;"><strong>Next event:</strong> <a href="<?= $t(eventUrl($next)) ?>" style="<?= $link ?>"><?= $t($next['title']) ?></a>, <?= $t(eventWhenText($next)) ?></p><?php endif; ?>
    <p style="font-size:14px; <?= $next ? '' : 'border-top:1px solid #eee; padding-top:16px; margin-top:22px;' ?>">Our journal, <a href="<?= $t(JOURNAL_URL) ?>" style="<?= $link ?>">Robotics, Automation and Digital Twins</a>, is open for submissions.</p>
  </div>
  <div style="text-align: center; font-size: 12px; color: #767676; margin-top: 20px;">You received this email because you took part in this event.<br>&copy; <?= date('Y') ?> Robotics &amp; Automation Research Lab (RARL)</div>
</div>
