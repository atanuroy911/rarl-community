<?php
/**
 * RARL — after an event: one thank-you email to everyone who came, with the event
 * page, slides, recording and certificate. It is only ever sent by the admin
 * (admin/event-thanks.php), once per person: event_thanks holds who got it.
 */

/** Everyone who took part, email => name (plain text): marked attended, or holding a certificate for it. */
function eventAttendees(int $eventId): array {
    $s = db()->prepare("SELECT LOWER(m.email) email, IF(m.type = 'lab', m.lab_name, m.full_name) name FROM event_registrations r JOIN members m ON m.id = r.member_id WHERE r.event_id = ? AND r.status = 'attended'
        UNION ALL SELECT LOWER(email), full_name FROM event_guest_registrations WHERE event_id = ? AND status = 'attended'
        UNION ALL SELECT LOWER(recipient_email), recipient_name FROM certificates WHERE event_id = ? AND cert_type = 'event'");
    $s->execute([$eventId, $eventId, $eventId]);
    $out = [];
    foreach ($s as $r) if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $out[$r['email']] ??= html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8');
    return $out;
}
/** Of those, who has not had the email yet. */
function thanksWaiting(int $eventId): array {
    $s = db()->prepare('SELECT LOWER(email) FROM event_thanks WHERE event_id = ?'); $s->execute([$eventId]);
    return array_diff_key(eventAttendees($eventId), array_flip($s->fetchAll(PDO::FETCH_COLUMN)));
}

function thanksDefaultNote(): string {
    return "Thank you for taking part. We appreciate your time and your contribution to the discussion.\n\nThe material from the event is available on its page.";
}

/** The email: [subject, html]. */
function thanksEmail(array $event, string $email, string $name, string $note): array {
    $pdo = db(); $id = (int)$event['id'];
    $title = html_entity_decode($event['title'], ENT_QUOTES, 'UTF-8');
    $slides = count(talksList(['event' => $id]));
    $video = videosReady() ? (bool)$pdo->query("SELECT 1 FROM videos WHERE is_published = 1 AND event_id = {$id} LIMIT 1")->fetchColumn() : false;
    if (!$video && !empty($event['recording_url'])) {   // a bare recording link is shown to members only
        $m = $pdo->prepare("SELECT 1 FROM members WHERE email = ? AND status = 'active'"); $m->execute([$email]); $video = (bool)$m->fetchColumn();
    }
    $photos = count(eventPhotos($id));
    $c = $pdo->prepare("SELECT uuid FROM certificates WHERE event_id = ? AND recipient_email = ? AND cert_type = 'event' ORDER BY id DESC LIMIT 1"); $c->execute([$id, $email]);
    $cert = $c->fetchColumn();
    $next = $pdo->query("SELECT * FROM events WHERE is_active = 1 AND visibility = 'public' AND event_date IS NOT NULL AND id <> {$id} AND starts_at_utc > UTC_TIMESTAMP() ORDER BY starts_at_utc LIMIT 1")->fetch() ?: null;
    $eventUrl = $event['is_active'] ? eventUrl($event) : null;
    $has = array_filter([$video ? 'the recording' : '', $slides ? ($slides === 1 ? 'the slides' : 'the slides of ' . $slides . ' talks') : '', $photos ? 'photos' : '']);
    ob_start(); require dirname(__DIR__) . '/emails/event-thanks.php';
    return ['Thank you for joining ' . $title, ob_get_clean()];
}

/** Queues the email for everyone who has not had it. Returns how many. */
function thanksSend(array $event, string $note): int {
    $batch = newEmailBatch(); $n = 0;
    $claim = db()->prepare('INSERT IGNORE INTO event_thanks (event_id, email, name) VALUES (?,?,?)');
    foreach (thanksWaiting((int)$event['id']) as $email => $name) {
        $claim->execute([(int)$event['id'], $email, clean(mb_substr($name, 0, 200))]);
        if (!$claim->rowCount()) continue;   // a second click got there first
        [$subject, $html] = thanksEmail($event, $email, $name, $note);
        queueEmail($batch, 'Thank you: ' . html_entity_decode($event['title'], ENT_QUOTES), $email, $name, $subject, $html);
        $n++;
    }
    return $n;
}

/** Events of the last 30 days whose attendees have not been thanked at all. */
function thanksDue(): array {
    try {
        $rows = db()->query('SELECT * FROM events e WHERE e.is_active = 1 AND ' . eventOverSql('e') . ' AND e.event_date >= CURDATE() - INTERVAL 30 DAY
            AND NOT EXISTS (SELECT 1 FROM event_thanks f WHERE f.event_id = e.id) ORDER BY e.event_date DESC LIMIT 3')->fetchAll();
        return array_values(array_filter($rows, fn($e) => (bool)eventAttendees((int)$e['id'])));
    } catch (Throwable $e) { return []; }
}
