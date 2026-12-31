<?php
// Expects: $memberName, $level ('warn_1' | 'warn_2' | 'lapse'), $s (member with events and papers), $r (standingRules()), $deadline (?string).
$t = fn($v) => htmlspecialchars(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
$first = explode(' ', preg_replace('/^(dr|prof|mr|mrs|ms|engr)\.?\s+/i', '', trim(html_entity_decode((string)$memberName, ENT_QUOTES, 'UTF-8'))))[0] ?: $memberName;
$months = max(1, (int)round($r['window'] / 30));
$base = rtrim(SITE_URL, '/');
$btn = 'display:inline-block; padding:12px 22px; border-radius:8px; font-weight:bold; text-decoration:none; font-size:14px; background:' . BRAND_RED . '; color:#fff;';
$row = fn($label, $value) => '<tr><td style="padding:8px 14px; font-size:14px;">' . $label . '</td><td style="padding:8px 14px; font-size:14px; text-align:right;"><strong>' . $value . '</strong></td></tr>';
?>
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; color: #333; line-height: 1.6;">
  <div style="text-align: center; padding: 20px 0;">
    <img src="<?= emailLogoUrl() ?>" width="40" height="40" style="border-radius:8px;" alt="RARL"/>
  </div>
  <div style="background: #ffffff; padding: 30px; border-radius: 12px; border: 1px solid #eee;">
    <?php if ($level === 'lapse'): ?>
    <p style="margin:0 0 4px; font-size:12px; font-weight:bold; letter-spacing:.08em; text-transform:uppercase; color:#b45309;">Membership paused</p>
    <h2 style="margin:0 0 18px; font-size:22px; color:#111;">We've paused your RARL membership</h2>
    <p>Dear <?= $t($first) ?>,</p>
    <p>We have no record of an event or paper from you in the last <?= $months ?> months, so your RARL membership is now paused. While it is paused, your member ID card and membership certificate no longer verify, and members-only events and resources are closed.</p>
    <p>To reactivate it, please reply to this email.</p>
    <?php else: ?>
    <p style="margin:0 0 4px; font-size:12px; font-weight:bold; letter-spacing:.08em; text-transform:uppercase; color:<?= $level === 'warn_2' ? '#b91c1c' : BRAND_RED ?>;"><?= $level === 'warn_2' ? 'Final reminder' : 'Membership reminder' ?></p>
    <h2 style="margin:0 0 18px; font-size:22px; color:#111;"><?= $level === 'warn_2' ? 'Your membership may be paused after ' . $t($deadline) : 'Your RARL membership activity' ?></h2>
    <p>Dear <?= $t($first) ?>,</p>
    <p>RARL asks its members to attend at least one event, or publish one paper with the RARL affiliation, every <?= $months ?> months. We have no record of either for you in this period.</p>
    <?php if ($level === 'warn_2'): ?><p>This is your second and final reminder. Without an event or a paper by <strong><?= $t($deadline) ?></strong>, your membership, ID card and membership certificate may be paused.</p>
    <?php else: ?><p>To keep your membership active, please do one of these by <strong><?= $t($deadline) ?></strong>.</p><?php endif; ?>
    <table cellpadding="0" cellspacing="0" style="width:100%; margin:20px 0; background:#f8f9fa; border-radius:8px;">
      <?= $row('Events you attended', (int)$s['events']) ?>
      <?= $row('Papers with the RARL affiliation', (int)$s['papers']) ?>
    </table>
    <p>If you attended an event or published a paper that is missing here, please reply to this email.</p>
    <p style="text-align:center; margin:24px 0;"><a href="<?= $t($base . '/events.php') ?>" style="<?= $btn ?>">See upcoming events</a></p>
    <p style="font-size:13px; color:#666;">Your record is on your <a href="<?= $t($base . '/membership.php#standing') ?>">Membership page</a>.</p>
    <?php endif; ?>
    <p style="margin-bottom:0;">Kind regards,<br><strong>The RARL Team</strong></p>
  </div>
  <div style="text-align: center; font-size: 12px; color: #999; margin-top: 20px;">&copy; <?= date('Y') ?> Robotics &amp; Automation Research Lab (RARL)</div>
</div>
