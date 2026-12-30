<?php
/**
 * RARL Admin — Certificate Management
 * Issue (CSV or single or all-members) → Generate PDFs → Email → Store in member profiles
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

$pdo    = db();
$events = $pdo->query("SELECT * FROM events WHERE is_active = 1 ORDER BY event_date DESC")->fetchAll();
const CERT_PER_PAGE = 50;

// ── People for one event (registrations and guests), who already has a
// certificate for it, and RARL members to look up by name ──
if (($_GET['action'] ?? '') === 'people') {
    $eventId = (int)($_GET['event'] ?? 0);
    $plain = fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
    $nameSql = "CASE WHEN m.type = 'individual' THEN COALESCE(NULLIF(TRIM(m.full_name),''), m.email)
                     ELSE COALESCE(NULLIF(TRIM(m.lab_name),''), NULLIF(TRIM(m.pi_name),''), m.email) END";
    $q = function (string $sql) use ($pdo, $eventId) { $s = $pdo->prepare($sql); $s->execute([$eventId]); return $s->fetchAll(); };
    $people = [];
    // A guest who is also registered as a member is listed once; having attended wins.
    foreach (array_merge(
        $q("SELECT {$nameSql} AS name, m.email, r.status, 0 AS guest FROM event_registrations r JOIN members m ON m.id = r.member_id WHERE r.event_id = ? AND r.status <> 'cancelled' AND m.email NOT LIKE '%@rarl.internal'"),
        $q("SELECT full_name AS name, email, status, 1 AS guest FROM event_guest_registrations WHERE event_id = ? AND status <> 'cancelled'")
    ) as $r) {
        $k = strtolower($r['email']);
        if (isset($people[$k])) { if ($r['status'] === 'attended') $people[$k]['status'] = 'attended'; continue; }
        $people[$k] = ['name' => properName($plain($r['name'])), 'email' => $k, 'status' => $r['status'], 'guest' => (bool)$r['guest']];
    }
    $rank = ['attended' => 0, 'registered' => 1, 'no_show' => 2];
    uasort($people, fn($a, $b) => [$rank[$a['status']] ?? 3, mb_strtolower($a['name'])] <=> [$rank[$b['status']] ?? 3, mb_strtolower($b['name'])]);
    $members = $pdo->query("SELECT {$nameSql} AS name, m.email FROM members m WHERE m.status = 'active' AND m.email_verified_at IS NOT NULL AND m.email NOT LIKE '%@rarl.internal' ORDER BY name")->fetchAll();
    header('Content-Type: application/json');
    echo json_encode(['event' => array_values($people), 'members' => array_map(fn($m) => ['name' => properName($plain($m['name'])), 'email' => $m['email']], $members),
        'has' => array_map('strtolower', array_values(array_unique(array_column($q('SELECT recipient_email FROM certificates WHERE event_id = ?'), 'recipient_email'))))]);
    exit;
}

// Column titles recognised in pasted lists (assets/cert-make.js), so spreadsheets exported from Google Forms /
// Excel / registration tools work without renaming columns first.
const CERT_NAME_HEADERS  = ['name', 'full_name', 'full name', 'fullname', 'participant', 'participant name', 'recipient', 'recipient name'];
const CERT_EMAIL_HEADERS = ['email', 'e-mail', 'email address', 'e-mail address', 'mail'];

function certTemplateFor(PDO $pdo, ?int $templateId): ?array {
    if ($templateId) {
        $t = $pdo->prepare("SELECT * FROM certificate_templates WHERE id = ? AND type = 'certificate'");
        $t->execute([$templateId]);
        if ($row = $t->fetch()) return $row;
    }
    return getDefaultTemplate('certificate');
}

// Writes the PDF for an event certificate; returns the stored filename or null.
function certWritePdf(?array $template, string $uuid, string $name, array $event, string $certNo): ?string {
    $certDir = UPLOADS_PATH . '/certificates/';
    if (!is_dir($certDir)) mkdir($certDir, 0755, true);
    $pdfFile = 'cert_' . str_replace('-', '', $uuid) . '.pdf';
    $eventDate = !empty($event['event_date']) ? date('d F Y', strtotime($event['event_date'])) : date('d F Y');
    if ($template) {
        $ok = renderTemplatePdf($template, [
            'name' => $name, 'event' => $event['title'] ?? '', 'cert_no' => $certNo, 'date' => $eventDate,
            'verify_url' => CERT_VERIFY_URL . '?id=' . $uuid,
        ], $certDir . $pdfFile);
        return $ok ? $pdfFile : null;
    }
    if (file_exists(dirname(__DIR__) . '/libs/fpdf/fpdf.php')) {
        require_once dirname(__DIR__) . '/libs/fpdf/fpdf.php';
        generateCertPDF($certDir . $pdfFile, $name, $event['title'] ?? '', $certNo, $event['event_date'] ?? date('Y-m-d'), $uuid);
        return $pdfFile;
    }
    return null;
}

// With $batch set, the email is queued (sent in the background) instead of sent inline.
// $custom: wording edited in the send dialog (subject, headline, message, closing).
function certSendEmail(PDO $pdo, array $c, ?string $batch = null, array $custom = []): void {
    $verifyUrl  = CERT_VERIFY_URL . '?id=' . $c['uuid'];
    $eventTitle = $c['event_title'] ?? 'RARL';
    $eventDate  = !empty($c['event_date']) ? date('d F Y', strtotime($c['event_date'])) : date('d F Y');
    $certNumber = $c['certificate_no'];
    $memberName = properName($c['recipient_name']);
    $eventType  = $c['event_type'] ?? null;
    if (!$eventType && !empty($c['event_id'])) {
        $et = $pdo->prepare('SELECT type FROM events WHERE id = ?'); $et->execute([$c['event_id']]);
        $eventType = $et->fetchColumn() ?: 'other';
    }
    if (empty($c['pdf_path']) && !empty($c['id'])) {
        $pp = $pdo->prepare('SELECT pdf_path FROM certificates WHERE id = ?'); $pp->execute([$c['id']]);
        $c['pdf_path'] = $pp->fetchColumn();
    }
    $attach = certEmailAttachment($c['pdf_path'] ?? '', $certNumber, $memberName);
    $pdfAttached = (bool)$attach;
    $subject = trim($custom['subject'] ?? '') !== ''
        ? html_entity_decode(certEmailFill($custom['subject'], certEmailVars($memberName, $eventTitle, $eventDate, $certNumber), false), ENT_QUOTES, 'UTF-8')
        : certEmailSubject($eventType, html_entity_decode((string)$eventTitle, ENT_QUOTES, 'UTF-8'));
    ob_start(); require dirname(__DIR__) . '/emails/certificate.php'; $body = ob_get_clean();
    if (!empty($c['_preview'])) { echo $body; return; }
    if ($batch) {
        queueEmail($batch, 'Certificates — ' . $eventTitle, $c['recipient_email'], $memberName, $subject, $body, $attach, 'cert:' . (int)$c['id']);
        return;
    }
    if (sendEmail($c['recipient_email'], $memberName, $subject, $body, $attach)) {
        $pdo->prepare("UPDATE certificates SET emailed_at = NOW() WHERE id = ?")->execute([$c['id']]);
    }
}

/** Emails a "join RARL" invite to a certificate recipient who is not a member. Returns false if they already are. */
function certInvite(PDO $pdo, array $c, ?string $batch = null): bool {
    $chk = $pdo->prepare('SELECT 1 FROM members WHERE email = ?'); $chk->execute([$c['recipient_email']]);
    if ($chk->fetchColumn()) return false;
    $memberName = properName($c['recipient_name']);
    $eventTitle = $c['event_title'] ?? '';
    $inviteUrl  = inviteUrl($c['recipient_email']);
    ob_start(); require dirname(__DIR__) . '/emails/member-invite.php'; $body = ob_get_clean();
    $subject = "You're invited to join RARL";
    return $batch ? queueEmail($batch, 'Member invites', $c['recipient_email'], $memberName, $subject, $body)
                  : sendEmail($c['recipient_email'], $memberName, $subject, $body);
}

// Issues one event certificate. Returns 'issued', 'duplicate' or 'invalid'.
function certIssue(PDO $pdo, array $event, string $name, string $email, ?int $templateId, bool $send, ?string $batch = null): string {
    if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'invalid';
    $dup = $pdo->prepare("SELECT id FROM certificates WHERE event_id = ? AND recipient_email = ?");
    $dup->execute([$event['id'], $email]);
    if ($dup->fetch()) return 'duplicate';

    $mem = $pdo->prepare("SELECT id FROM members WHERE email = ?");
    $mem->execute([$email]);
    $memberId = ($mem->fetch() ?: ['id' => null])['id'];

    $name    = clean(properName(html_entity_decode($name, ENT_QUOTES, 'UTF-8')));
    $uuid    = generateUuid();
    $certNo  = nextCertNumber();
    $pdfPath = certWritePdf(certTemplateFor($pdo, $templateId), $uuid, $name, $event, $certNo);

    $pdo->prepare("INSERT INTO certificates (uuid, certificate_no, member_id, recipient_name, recipient_email, event_id, template_id, pdf_path)
        VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$uuid, $certNo, $memberId, $name, $email, $event['id'], $templateId, $pdfPath]);

    if ($send) {
        certSendEmail($pdo, ['id' => $pdo->lastInsertId(), 'uuid' => $uuid, 'certificate_no' => $certNo, 'recipient_name' => $name,
            'recipient_email' => $email, 'event_title' => $event['title'], 'event_date' => $event['event_date'],
            'event_id' => $event['id'], 'event_type' => $event['type'] ?? null, 'pdf_path' => $pdfPath], $batch);
    }
    return 'issued';
}

function certFetch(PDO $pdo, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = $pdo->prepare("SELECT c.*, e.title as event_title, e.event_date, e.type AS event_type FROM certificates c LEFT JOIN events e ON c.event_id=e.id WHERE c.id IN ({$in})");
    $s->execute($ids);
    return $s->fetchAll();
}

// Rebuilds an event certificate PDF from its (or the current default) template —
// e.g. after fixing a typo in the design. Membership certificates are skipped.
// $newTemplate: switch the certificate to this design first (replaces the old one).
function certRegenerate(PDO $pdo, array $c, ?int $newTemplate = null): bool {
    if (($c['cert_type'] ?? 'event') === 'membership') {
        if (!$newTemplate) return regenerateMembershipCertificate($c);
        $t = $pdo->prepare("SELECT * FROM certificate_templates WHERE id = ? AND type = 'membership'");
        $t->execute([$newTemplate]);
        return ($tpl = $t->fetch()) ? regenerateMembershipCertificate($c, $tpl) : false;
    }
    if (empty($c['event_id'])) return false;
    if ($newTemplate) $c['template_id'] = $newTemplate;
    $c['recipient_name'] = properName($c['recipient_name']);
    $pdf = certWritePdf(certTemplateFor($pdo, $c['template_id'] ? (int)$c['template_id'] : null), $c['uuid'], $c['recipient_name'],
        ['title' => $c['event_title'], 'event_date' => $c['event_date']], $c['certificate_no']);
    if (!$pdf) return false;
    $pdo->prepare("UPDATE certificates SET pdf_path = ?, template_id = ?, recipient_name = ? WHERE id = ?")->execute([$pdf, $c['template_id'] ?: null, $c['recipient_name'], $c['id']]);
    return true;
}

// ── Filters (shared by the list and CSV export) ─────────────
/** WHERE clause + params for the History filters (q, event, status). */
function certFilterSql(array $f): array {
    $where = []; $params = [];
    $ev = (int)($f['event'] ?? 0); $st = $f['status'] ?? ''; $q = trim((string)($f['q'] ?? ''));
    if ($ev) { $where[] = 'c.event_id = ?'; $params[] = $ev; }
    if ($st === 'emailed')    $where[] = 'c.emailed_at IS NOT NULL';
    if ($st === 'unsent')     $where[] = 'c.emailed_at IS NULL';
    if ($st === 'membership') $where[] = "c.cert_type = 'membership'";
    if ($st === 'nopdf')      $where[] = 'c.pdf_path IS NULL';
    if ($q !== '') { $where[] = '(c.recipient_name LIKE ? OR c.recipient_email LIKE ? OR c.certificate_no LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}
// Sort key for names that ignores academic/courtesy titles ("Dr. Ada" sorts under A).
const CERT_NAME_KEY = "CASE WHEN c.recipient_name LIKE 'Dr. %' THEN SUBSTRING(c.recipient_name, 5) WHEN c.recipient_name LIKE 'Dr %' THEN SUBSTRING(c.recipient_name, 4)
    WHEN c.recipient_name LIKE 'Prof. %' THEN SUBSTRING(c.recipient_name, 7) WHEN c.recipient_name LIKE 'Prof %' THEN SUBSTRING(c.recipient_name, 6)
    WHEN c.recipient_name LIKE 'Mr. %' OR c.recipient_name LIKE 'Ms. %' THEN SUBSTRING(c.recipient_name, 5) WHEN c.recipient_name LIKE 'Mrs. %' THEN SUBSTRING(c.recipient_name, 6)
    ELSE c.recipient_name END";
const CERT_SORTS = [
    'newest' => ['Newest first', 'c.issued_at DESC, c.id DESC'],
    'oldest' => ['Oldest first', 'c.issued_at ASC, c.id ASC'],
    'name'   => ['Name A–Z', CERT_NAME_KEY . ' ASC'],
    'name_desc' => ['Name Z–A', CERT_NAME_KEY . ' DESC'],
    'number' => ['Certificate no.', 'c.certificate_no ASC'],
    'event'  => ['Event', 'e.title ASC, ' . CERT_NAME_KEY . ' ASC'],
];
$filterEvent  = (int)($_GET['event'] ?? 0);
$filterStatus = in_array($_GET['status'] ?? '', ['emailed','unsent','membership','nopdf'], true) ? $_GET['status'] : '';
$search       = trim($_GET['q'] ?? '');
$sort         = isset(CERT_SORTS[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'newest';
$groupBy      = in_array($_GET['group'] ?? '', ['event', 'status'], true) ? $_GET['group'] : '';
$perPage      = in_array((int)($_GET['per'] ?? 0), [50, 100, 250, 500], true) ? (int)$_GET['per'] : CERT_PER_PAGE;
[$ws, $params] = certFilterSql(['event' => $filterEvent, 'status' => $filterStatus, 'q' => $search]);

/** Streams the PDFs of $rows as one ZIP ("CERTNO - Name.pdf"). Returns false if none have a PDF. */
function certZipDownload(array $rows, string $label): bool {
    if (!class_exists('ZipArchive')) return false;
    $tmp = tempnam(sys_get_temp_dir(), 'rcz');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) return false;
    $added = 0; $used = [];
    foreach ($rows as $r) {
        $file = $r['pdf_path'] ? UPLOADS_PATH . '/certificates/' . basename($r['pdf_path']) : '';
        if (!$file || !is_file($file)) continue;
        $name = trim(preg_replace('/[^\w .,()&\'-]+/u', '', html_entity_decode($r['certificate_no'] . ' - ' . $r['recipient_name'], ENT_QUOTES, 'UTF-8'))) ?: 'certificate-' . $r['id'];
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION)) ?: 'pdf';
        $entry = $name . '.' . $ext;
        for ($n = 2; isset($used[strtolower($entry)]); $n++) $entry = "$name ($n).$ext";
        $used[strtolower($entry)] = true;
        $zip->addFile($file, $entry); $added++;
    }
    $zip->close();
    if (!$added) { @unlink($tmp); return false; }
    $fname = 'RARL certificates - ' . trim(preg_replace('/[^\w .,()&-]+/u', '', html_entity_decode($label, ENT_QUOTES, 'UTF-8'))) . ' - ' . date('Y-m-d') . '.zip';
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $fname . '"; filename*=UTF-8\'\'' . rawurlencode($fname));
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); @unlink($tmp);
    return true;
}

if (($_GET['export'] ?? '') === 'zip') {
    @set_time_limit(0);
    $stmt = $pdo->prepare("SELECT c.*, e.title AS event_title FROM certificates c LEFT JOIN events e ON c.event_id = e.id {$ws} ORDER BY c.recipient_name");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $label = $filterEvent && $rows ? ($rows[0]['event_title'] ?: 'event') : ($filterStatus === 'membership' ? 'membership' : 'all');
    if (certZipDownload($rows, $label)) exit;
    $_SESSION['flash'] = ['type' => 'error', 'msg' => $rows ? 'None of these certificates have a PDF yet. Regenerate them first.' : 'No certificates issued for this yet.'];
    header('Location: certificates.php' . ($filterEvent ? '?view=history&event=' . $filterEvent : '?view=history')); exit;
}

if (($_GET['export'] ?? '') === 'csv') {
    $stmt = $pdo->prepare("SELECT c.*, e.title as event_title FROM certificates c LEFT JOIN events e ON c.event_id = e.id {$ws} ORDER BY c.issued_at DESC");
    $stmt->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rarl-certificates-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['certificate_no', 'name', 'email', 'type', 'event', 'issued_at', 'emailed_at', 'verify_url']);
    while ($r = $stmt->fetch()) {
        fputcsv($out, [$r['certificate_no'], $r['recipient_name'], $r['recipient_email'], $r['cert_type'] ?? 'event', $r['event_title'], $r['issued_at'], $r['emailed_at'], CERT_VERIFY_URL . '?id=' . $r['uuid']]);
    }
    exit;
}

// ── Handle actions ─────────────────────────────────────────
// ── Live preview: a design with this person and event on it ──
if (($_GET['action'] ?? '') === 'design_preview') {
    $t = certTemplateFor($pdo, (int)($_GET['template'] ?? 0) ?: null);
    $e = $pdo->prepare('SELECT title, event_date FROM events WHERE id = ?'); $e->execute([(int)($_GET['event'] ?? 0)]); $e = $e->fetch() ?: [];
    $data = templateSampleData('certificate');
    if (trim((string)($_GET['name'] ?? '')) !== '') $data['name'] = mb_substr(trim((string)$_GET['name']), 0, 200);
    if ($e) $data = ['event' => html_entity_decode($e['title'], ENT_QUOTES, 'UTF-8'), 'date' => date('d F Y', strtotime($e['event_date'] ?: 'now'))] + $data;
    header('Content-Type: text/html; charset=utf-8');
    echo $t ? renderTemplateHtml($t, $data) : '<p>No design yet, so a plain built-in certificate is used.</p>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'issue_people' && !adminCsrfOk()) {
    header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'Your session ended. Reload the page and sign in.']); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && adminCsrfOk()) {
    $action = $_POST['action'] ?? '';
    $back = 'certificates.php' . (!empty($_POST['return_qs']) ? '?' . preg_replace('/[^\w=&%.+-]/', '', $_POST['return_qs']) : '');

    if ($action === 'create_event') {
        $title = clean($_POST['ev_title'] ?? '');
        $type  = clean($_POST['ev_type']  ?? 'other');
        $date  = clean($_POST['ev_date']  ?? '');
        $desc  = clean($_POST['ev_desc']  ?? '');
        if ($title) {
            $pdo->prepare("INSERT INTO events (title, type, event_date, description) VALUES (?,?,?,?)")
                ->execute([$title, $type, $date ?: null, $desc]);
            $_SESSION['flash'] = ['type'=>'success','msg'=>'Event “' . $title . '” created.'];
            $_SESSION['cert_last_event'] = (int)$pdo->lastInsertId();
            header('Location: certificates.php?for=' . $_SESSION['cert_last_event']); exit;
        }
        header('Location: certificates.php'); exit;
    }

    // Sent a few people at a time by assets/cert-make.js, so long lists never time out.
    if ($action === 'issue_people') {
        header('Content-Type: application/json');
        $ev = $pdo->prepare('SELECT * FROM events WHERE id = ?'); $ev->execute([(int)($_POST['event_id'] ?? 0)]);
        $event = $ev->fetch();
        $people = json_decode((string)($_POST['people'] ?? ''), true);
        if (!$event || !is_array($people) || !$people || count($people) > 20) { echo json_encode(['ok' => false, 'error' => 'Choose an event and at least one person.']); exit; }
        $_SESSION['cert_last_event'] = (int)$event['id'];
        @set_time_limit(120);
        $send  = !empty($_POST['send_email']);
        $batch = $send ? (preg_match('/^[\w-]{4,60}$/', (string)($_POST['batch'] ?? '')) ? $_POST['batch'] : newEmailBatch()) : null;
        $counts = ['issued' => 0, 'duplicate' => 0, 'invalid' => 0]; $nopdf = 0;
        foreach ($people as $p) {
            $email = cleanEmail((string)($p['email'] ?? ''));
            $r = certIssue($pdo, $event, clean((string)($p['name'] ?? '')), $email, (int)($_POST['template_id'] ?? 0) ?: null, $send, $batch);
            $counts[$r]++;
            if ($r === 'issued') { $n = $pdo->prepare('SELECT pdf_path IS NULL FROM certificates WHERE event_id = ? AND recipient_email = ?'); $n->execute([$event['id'], $email]); $nopdf += (int)$n->fetchColumn(); }
        }
        echo json_encode(['ok' => true, 'nopdf' => $nopdf, 'batch' => (string)$batch] + $counts); exit;
    }

    // Wording edited in the send dialog (only when the admin changed it).
    $customEmail = !empty($_POST['email_custom']) ? array_map(fn($k) => mb_substr(trim((string)($_POST['email_' . $k] ?? '')), 0, 2000), ['subject' => 'subject', 'headline' => 'headline', 'message' => 'message', 'closing' => 'closing']) : [];
    if ($action === 'email_preview') {
        $c = certFetch($pdo, [$_POST['cert_id'] ?? 0])[0] ?? null;
        if (!$c) { http_response_code(404); exit; }
        $c['_preview'] = true;
        $custom = $customEmail ?: array_map(fn($k) => (string)($_POST['email_' . $k] ?? ''), ['subject' => 'subject', 'headline' => 'headline', 'message' => 'message', 'closing' => 'closing']);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Email-Subject: ' . rawurlencode(html_entity_decode(certEmailFill($custom['subject'] ?: certEmailSubject($c['event_type'] ?? null, '{event}'), certEmailVars($c['recipient_name'], $c['event_title'] ?? '', !empty($c['event_date']) ? date('d F Y', strtotime($c['event_date'])) : '', $c['certificate_no']), false), ENT_QUOTES, 'UTF-8')));
        certSendEmail($pdo, $c, null, $custom);
        exit;
    }
    if ($action === 'email_cert') {
        foreach (certFetch($pdo, [$_POST['cert_id'] ?? 0]) as $c) {
            if (!$c['pdf_path']) { $_SESSION['flash'] = ['type'=>'error','msg'=>'This certificate has no PDF yet — regenerate it first.']; break; }
            certSendEmail($pdo, $c, null, $customEmail);
            $_SESSION['flash'] = ['type'=>'success','msg'=>'Certificate emailed to ' . $c['recipient_email'] . '.'];
        }
        header('Location: ' . $back); exit;
    }

    if ($action === 'invite_cert') {
        $c = certFetch($pdo, [$_POST['cert_id'] ?? 0])[0] ?? null;
        $_SESSION['flash'] = $c && certInvite($pdo, $c)
            ? ['type'=>'success','msg'=>'Invitation sent to ' . $c['recipient_email'] . '.']
            : ['type'=>'error','msg'=>'Already a member, so no invite was sent.'];
        header('Location: ' . $back); exit;
    }

    // Regenerate: keep each certificate's design, or replace it with a chosen one.
    $newTpl = null;
    if (($_POST['regen_mode'] ?? '') === 'new') {
        $chk = $pdo->prepare("SELECT id FROM certificate_templates WHERE id = ? AND type = 'certificate'");
        $chk->execute([(int)($_POST['new_template_id'] ?? 0)]);
        $newTpl = (int)$chk->fetchColumn() ?: null;
        if (!$newTpl) { $_SESSION['flash'] = ['type'=>'error','msg'=>'Choose the new design to use.']; header('Location: ' . $back); exit; }
    }
    if ($action === 'regen_cert') {
        $c = certFetch($pdo, [$_POST['cert_id'] ?? 0])[0] ?? null;
        $_SESSION['flash'] = $c && certRegenerate($pdo, $c, $newTpl)
            ? ['type'=>'success','msg'=>$newTpl ? 'Certificate regenerated with the new design.' : 'PDF regenerated with its current design.']
            : ['type'=>'error','msg'=>'Could not regenerate this certificate (membership certificates are regenerated from the member page).'];
        header('Location: ' . $back); exit;
    }

    if ($action === 'delete_cert') {
        foreach (certFetch($pdo, [$_POST['cert_id'] ?? 0]) as $c) {
            if ($c['pdf_path']) @unlink(UPLOADS_PATH . '/certificates/' . basename($c['pdf_path']));
            $pdo->prepare("DELETE FROM certificates WHERE id = ?")->execute([$c['id']]);
        }
        $_SESSION['flash'] = ['type'=>'success','msg'=>'Certificate deleted.'];
        header('Location: ' . $back); exit;
    }

    if ($action === 'bulk') {
        if (($_POST['all_matching'] ?? '') === '1') {
            parse_str((string)($_POST['return_qs'] ?? ''), $fq);
            [$fws, $fparams] = certFilterSql($fq);
            $s = $pdo->prepare("SELECT c.*, e.title as event_title, e.event_date FROM certificates c LEFT JOIN events e ON c.event_id = e.id {$fws}");
            $s->execute($fparams); $rows = $s->fetchAll();
        } else {
            $rows = certFetch($pdo, $_POST['ids'] ?? []);
        }
        $bulkOp = $_POST['bulk_op'] ?? '';
        @set_time_limit(0);
        if (!$rows) {
            $_SESSION['flash'] = ['type'=>'error','msg'=>'Select at least one certificate first.'];
        } elseif ($bulkOp === 'invite') {
            $batch = 'invite-' . date('YmdHis'); $sent = 0; $seen = [];
            foreach ($rows as $c) {
                $k = strtolower($c['recipient_email']);
                if (isset($seen[$k])) continue; $seen[$k] = true;
                if (certInvite($pdo, $c, $batch)) $sent++;
            }
            $_SESSION['flash'] = ['type'=>'success','msg'=>"Queued {$sent} invitation(s)" . ($sent < count($seen) ? ' — existing members were skipped.' : '.')];
        } elseif ($bulkOp === 'zip') {
            if (certZipDownload($rows, count($rows) . ' selected')) exit;
            $_SESSION['flash'] = ['type'=>'error','msg'=>'None of the selected certificates have a PDF yet.'];
        } elseif ($bulkOp === 'delete') {
            foreach ($rows as $r) {
                if ($r['pdf_path']) @unlink(UPLOADS_PATH . '/certificates/' . basename($r['pdf_path']));
                $pdo->prepare("DELETE FROM certificates WHERE id = ?")->execute([$r['id']]);
            }
            $_SESSION['flash'] = ['type'=>'success','msg'=>count($rows) . ' certificate(s) deleted.'];
        } elseif ($bulkOp === 'send' || $bulkOp === 'resend') {
            $sent = 0; $batch = newEmailBatch();
            foreach ($rows as $c) {
                if (!$c['pdf_path'] || ($bulkOp === 'send' && $c['emailed_at'])) continue;
                certSendEmail($pdo, $c, $batch, $customEmail); $sent++;
            }
            $_SESSION['flash'] = ['type'=>'success','msg'=>"Queued {$sent} certificate email(s) — sending in the background." . ($bulkOp === 'send' && $sent < count($rows) ? ' Already-sent ones were skipped.' : '') . emailQueueEta($sent)];
        } elseif ($bulkOp === 'regen') {
            $done = 0;
            foreach ($rows as $c) if (certRegenerate($pdo, $c, $newTpl)) $done++;
            $_SESSION['flash'] = ['type'=>'success','msg'=>"Regenerated {$done} PDF(s)" . ($newTpl ? ' with the new design' : '') . ($done < count($rows) ? ' (membership certificates skipped).' : '.')];
        }
        header('Location: ' . $back); exit;
    }
}

// ── List ───────────────────────────────────────────────────
$page  = max(1, (int)($_GET['page'] ?? 1));
$cnt   = $pdo->prepare("SELECT COUNT(*) FROM certificates c {$ws}"); $cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);
// Grouping sorts by the group first so each group's rows sit together.
$order = ($groupBy === 'event' ? 'COALESCE(e.title, \'~\') ASC, ' : ($groupBy === 'status' ? '(c.pdf_path IS NULL) DESC, (c.emailed_at IS NULL) DESC, ' : '')) . CERT_SORTS[$sort][1];
$stmt  = $pdo->prepare("SELECT c.*, e.title as event_title, e.event_date, e.type AS event_type, COALESCE(mi.status, me.status) AS member_status FROM certificates c LEFT JOIN events e ON c.event_id = e.id LEFT JOIN members mi ON mi.id = c.member_id LEFT JOIN members me ON c.member_id IS NULL AND me.email = c.recipient_email {$ws} ORDER BY {$order} LIMIT " . $perPage . " OFFSET " . (($page - 1) * $perPage));
$stmt->execute($params);
$certificates = $stmt->fetchAll();
$templates    = $pdo->query("SELECT * FROM certificate_templates WHERE type = 'certificate' ORDER BY is_default DESC, id DESC")->fetchAll();
$stats = $pdo->query("SELECT COUNT(*) total, SUM(emailed_at IS NOT NULL) emailed, SUM(emailed_at IS NULL) unsent,
    SUM(issued_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) month FROM certificates")->fetch();
$lastEvent = (int)($_GET['for'] ?? 0) ?: (int)($_SESSION['cert_last_event'] ?? 0);
// Two jobs, two views: Issue (default) and History. Any filter means History.
$view = (($_GET['view'] ?? '') === 'history' || $filterEvent || $filterStatus || $search || isset($_GET['page'])) ? 'history' : 'issue';
$qs = http_build_query(array_filter(['view' => 'history', 'q' => $search, 'event' => $filterEvent ?: null, 'status' => $filterStatus, 'sort' => $sort !== 'newest' ? $sort : null, 'group' => $groupBy ?: null, 'per' => $perPage !== CERT_PER_PAGE ? $perPage : null, 'page' => $page > 1 ? $page : null]));

adminWrap(function() use ($events, $certificates, $templates, $filterEvent, $filterStatus, $search, $stats, $total, $page, $pages, $lastEvent, $qs, $view, $sort, $groupBy, $perPage) {
    adminFlash();
    $input = 'w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm bg-white focus:outline-none focus:ring-2 focus:ring-rarl-red/25 focus:border-rarl-red';
    $pageUrl = fn(array $over) => 'certificates.php?' . http_build_query(array_filter(array_merge(['view' => 'history', 'q' => $search, 'event' => $filterEvent ?: null, 'status' => $filterStatus, 'sort' => $sort !== 'newest' ? $sort : null, 'group' => $groupBy ?: null, 'per' => $perPage !== CERT_PER_PAGE ? $perPage : null], $over)));
    $defaultTpl = null; foreach ($templates as $t) if ($t['is_default']) $defaultTpl = $t;
?>

<?= certTabs($view === 'issue' ? 'make' : 'made') ?>
<div class="rarl-page-head">
  <div><h1><?= $view === 'issue' ? 'Make certificates' : 'Certificates made' ?></h1><p><?= $view === 'issue' ? 'For the people who came to an event.' : 'Everyone you have made a certificate for, and whether it was emailed.' ?></p></div>
  <?php if ($view === 'history'): ?><div class="flex gap-2"><a href="<?= ex($pageUrl(['export' => 'zip'])) ?>" class="rarl-btn"><i class="fa-solid fa-file-zipper"></i> Download ZIP</a><a href="<?= ex($pageUrl(['export' => 'csv'])) ?>" class="rarl-btn"><i class="fa-solid fa-file-csv"></i> Export</a></div><?php endif; ?>
</div>

<?php if ($view === 'issue'): ?>
<section id="cm" class="cm-grid">
  <div>
    <div class="cm-step">
      <h2><label for="cm-event">Which event?</label></h2>
      <div class="cm-row">
        <select id="cm-event" class="cm-in" style="flex:1 1 18rem">
          <option value="">Choose an event</option>
          <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" data-title="<?= ex(html_entity_decode($e['title'], ENT_QUOTES, 'UTF-8')) ?>" <?= $lastEvent === (int)$e['id'] ? 'selected' : '' ?>><?= ex(html_entity_decode($e['title'], ENT_QUOTES, 'UTF-8')) ?><?= $e['event_date'] ? ' (' . date('d M Y', strtotime($e['event_date'])) . ')' : '' ?></option><?php endforeach; ?>
        </select>
        <button type="button" class="cm-link" onclick="document.getElementById('new-event').showModal()">New event</button>
      </div>
      <p class="cm-hint" id="cm-issued" hidden style="margin:.7rem 0 0"><span></span> <a class="cm-link">See them</a></p>
    </div>

    <div class="cm-step">
      <h2>Who gets one?</h2>
      <p class="cm-hint" id="cm-who" role="status"></p>
      <div class="cm-row" id="cm-tools" hidden style="margin-bottom:.7rem">
        <input type="search" id="cm-q" class="cm-in" style="flex:1 1 12rem" placeholder="Find a name" aria-label="Find a name in the list"/>
        <span id="cm-count" class="font-semibold"></span>
        <button type="button" class="cm-link" id="cm-all">Tick all</button><button type="button" class="cm-link" id="cm-none">Untick all</button>
      </div>
      <div class="cm-list" id="cm-list" role="group" aria-label="People"></div>
      <details class="cm-adder" id="cm-adder">
        <summary>+ Add people who aren't listed</summary>
        <form id="cm-add" data-no-loading>
          <label for="cm-paste" class="cm-hint" style="display:block;margin-bottom:.5rem">One per line: name, email. You can paste two columns from Excel or Google Sheets, or start typing a member's name.</label>
          <textarea id="cm-paste" class="cm-area" rows="4" placeholder="Jane Smith, jane@university.edu"></textarea>
          <div class="cm-hits" id="cm-hits" hidden></div>
          <p class="cm-warn" id="cm-bad" hidden role="status"></p>
          <div class="cm-row" style="margin-top:.7rem"><button class="rarl-btn rarl-btn-dark">Add to the list</button><button type="button" class="cm-link" onclick="document.getElementById('cm-file').click()">Use a CSV file</button><input type="file" id="cm-file" accept=".csv,.txt,.tsv,text/csv" hidden data-no-chip/></div>
        </form>
      </details>
    </div>

    <div class="cm-step" style="padding-bottom:0">
      <h2>Which design?</h2>
      <p class="cm-hint"><?= $templates ? 'The preview shows it with a real name.' : 'No designs yet, so a plain built-in certificate is used.' ?> <a class="cm-link" href="templates.php"><?= $templates ? 'Add or change designs' : 'Add a design' ?></a></p>
      <div class="cm-designs" role="radiogroup" aria-label="Design">
        <?php foreach ($templates as $i => $t): ?>
        <label><input type="radio" name="cm-tpl" value="<?= (int)$t['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>><span class="pic"><?= renderTemplateHtml($t, templateSampleData('certificate')) ?></span><b><?= ex(html_entity_decode($t['name'], ENT_QUOTES, 'UTF-8')) ?></b></label>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <aside class="cm-side">
    <div class="cm-done" id="cm-done" hidden style="margin-bottom:1.75rem"><h2 tabindex="-1" style="outline:none"></h2><p class="cm-hint" style="margin:.3rem 0 0"></p>
      <div class="cm-row"><a id="cm-see" class="rarl-btn rarl-btn-dark"></a><a id="cm-zip" class="rarl-btn"><i class="fa-solid fa-file-zipper"></i> Download all</a></div></div>
    <div class="cm-pv" id="cm-pv" aria-label="Preview"><p>Preview</p></div>
    <?php if ($templates): ?><p style="margin-top:.7rem"><a id="cm-edit" class="cm-link" hidden>Change the wording or signatures</a></p><?php endif; ?>
    <p class="cm-say" aria-live="polite"><span id="cm-say"></span><small id="cm-skip"></small></p>
    <label class="cm-send"><input type="checkbox" id="cm-send" class="rarl-switch"><span><b>Email them straight away</b><small>Leave this off to look at them first and email later.</small></span></label>
    <button type="button" class="cm-go" id="cm-go" disabled>Create certificates</button>
    <div class="cm-bar" id="cm-bar" hidden><i></i></div>
  </aside>
</section>
<script type="application/json" id="cm-data"><?= json_encode(['csrf' => $GLOBALS['acsrf'], 'fixed' => !empty($_GET['for']), 'nameHeads' => CERT_NAME_HEADERS, 'emailHeads' => CERT_EMAIL_HEADERS], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="../assets/cert-make.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/cert-make.js') ?>" defer></script>
<?php endif; ?>

<!-- ══ HISTORY VIEW ══ -->
<?php if ($view === 'history'): ?>
<section id="view-history">
<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6">
  <?php foreach ([
      ['Total issued', (int)$stats['total'], 'fa-trophy', 'text-gray-900', ''],
      ['Emailed', (int)$stats['emailed'], 'fa-envelope-circle-check', 'text-green-600', 'emailed'],
      ['Not sent yet', (int)$stats['unsent'], 'fa-clock', 'text-amber-600', 'unsent'],
      ['This month', (int)$stats['month'], 'fa-calendar-check', 'text-gray-900', ''],
  ] as [$label, $val, $icon, $tone, $st]): ?>
  <a href="<?= ex($st ? $pageUrl(['status' => $st, 'page' => null]) : 'certificates.php?view=history') ?>" class="rarl-stat <?= $st && $filterStatus === $st ? 'is-active' : '' ?>">
    <span class="rarl-stat-label"><i class="fa-solid <?= $icon ?> <?= $tone ?>"></i> <?= $label ?></span>
    <span class="rarl-stat-value <?= $tone ?>"><?= number_format($val) ?></span>
  </a>
  <?php endforeach; ?>
</div>
  <div class="min-w-0">
    <div class="bg-white border border-gray-200 rounded-2xl overflow-hidden shadow-sm">
      <form method="GET" class="px-4 py-3 border-b border-gray-100 flex flex-wrap gap-2 items-center"><input type="hidden" name="view" value="history">
        <div class="relative flex-1 min-w-[180px]">
          <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
          <input type="search" name="q" value="<?= ex($search) ?>" placeholder="Search name, email, certificate no…  ( / )" class="w-full pl-8 pr-3 py-2 text-xs border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-rarl-red/25 focus:border-rarl-red"/>
        </div>
        <select name="event" onchange="this.form.submit()" class="px-3 py-2 text-xs border border-gray-300 rounded-lg max-w-[200px]">
          <option value="">All events</option>
          <?php foreach ($events as $e): ?><option value="<?= $e['id'] ?>" <?= $filterEvent === (int)$e['id'] ? 'selected':'' ?>><?= ex(mb_strimwidth($e['title'],0,35,'…')) ?></option><?php endforeach; ?>
        </select>
        <select name="status" onchange="this.form.submit()" class="px-3 py-2 text-xs border border-gray-300 rounded-lg">
          <?php foreach (['' => 'Any status', 'emailed' => 'Emailed', 'unsent' => 'Not sent', 'nopdf' => 'Missing PDF', 'membership' => 'Membership'] as $k => $l): ?>
          <option value="<?= $k ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="px-3 py-2 bg-gray-900 text-white text-xs font-semibold rounded-lg">Search</button>
        <?php if ($search || $filterEvent || $filterStatus): ?><a href="certificates.php?view=history" class="px-2 py-2 text-xs text-gray-500 hover:text-rarl-red">Clear</a><?php endif; ?>
        <div class="w-full flex flex-wrap items-center gap-2 pt-1 text-xs text-gray-500">
          <label class="flex items-center gap-1.5">Sort
            <select name="sort" onchange="this.form.submit()" class="px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg"><?php foreach (CERT_SORTS as $k => [$l]): ?><option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
          <label class="flex items-center gap-1.5">Group
            <select name="group" onchange="this.form.submit()" class="px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg"><?php foreach (['' => 'None', 'event' => 'By event', 'status' => 'By status'] as $k => $l): ?><option value="<?= $k ?>" <?= $groupBy === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
          <label class="flex items-center gap-1.5">Show
            <select name="per" onchange="this.form.submit()" class="px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg"><?php foreach ([50, 100, 250, 500] as $n): ?><option value="<?= $n ?>" <?= $perPage === $n ? 'selected' : '' ?>><?= $n ?> per page</option><?php endforeach; ?></select></label>
          <span class="ms-auto hidden sm:inline">Tick certificates to email, download, regenerate or delete them together.</span>
        </div>
      </form>

      <?= bulkFormOpen('', ['return_qs' => $qs, 'all_matching' => '0']) ?>
      <?php if ($total > count($certificates)): ?>
      <div id="all-matching" hidden class="mx-4 mt-3 px-4 py-2.5 rounded-xl bg-blue-50 text-blue-900 text-xs flex flex-wrap items-center gap-2">
        <span data-am-text>All <?= count($certificates) ?> on this page are selected.</span>
        <button type="button" class="font-semibold underline" data-am-on>Select all <?= number_format($total) ?> matching certificates</button>
        <button type="button" class="font-semibold underline" data-am-off hidden>Clear selection</button>
      </div>
      <?php endif; ?>
      <div class="px-4 pt-3"><?= bulkBar([
          ['label'=>'<i class="fa-solid fa-paper-plane"></i> Send unsent','op'=>'send','class'=>'bg-amber-600 hover:bg-amber-500','attrs'=>'data-email-bulk="send"'],
          ['label'=>'<i class="fa-solid fa-envelope"></i> Resend','op'=>'resend','class'=>'bg-gray-700 hover:bg-gray-600','attrs'=>'data-email-bulk="resend"'],
          ['label'=>'<i class="fa-solid fa-user-plus"></i> Invite non-members','op'=>'invite','class'=>'bg-green-700 hover:bg-green-600','confirm'=>'Email a personal join link to the selected people who are not members yet? Existing members are skipped.'],
          ['label'=>'<i class="fa-solid fa-file-zipper"></i> Download ZIP','op'=>'zip','class'=>'bg-gray-700 hover:bg-gray-600','no_loading'=>true],
          ['label'=>'<i class="fa-solid fa-rotate"></i> Regenerate','op'=>'regen','class'=>'bg-blue-600 hover:bg-blue-500','attrs'=>'data-regen-bulk'],
          ['label'=>'<i class="fa-solid fa-trash"></i> Delete','op'=>'delete','class'=>'bg-red-600 hover:bg-red-500','confirm'=>'Delete the selected certificates? Their PDFs are removed and their verification links stop working. This cannot be undone.'],
      ]) ?></div>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-gray-50 border-y border-gray-200">
            <tr>
              <th class="px-4 py-3 w-8"><?= bulkSelectAllCheckbox() ?></th>
              <th class="text-left px-3 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Recipient</th>
              <th class="text-left px-3 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Certificate · Issued</th>
              <th class="text-left px-3 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Event</th>
              <th class="text-left px-3 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Membership</th>
              <th class="text-left px-3 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Status</th>
              <th class="text-right px-4 py-3 text-[10px] font-bold uppercase tracking-wider text-gray-500">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <?php if (empty($certificates)): ?>
            <tr><td colspan="7" class="py-14 text-center">
              <div class="w-12 h-12 mx-auto rounded-2xl bg-gray-100 text-gray-400 flex items-center justify-center text-xl mb-2"><i class="fa-solid fa-trophy"></i></div>
              <p class="text-sm text-gray-500"><?= $search || $filterEvent || $filterStatus ? 'No certificates match these filters.' : 'No certificates yet. <a href="certificates.php" class="font-semibold text-rarl-red hover:underline">Make the first ones</a>' ?></p>
            </td></tr>
            <?php endif; ?>
            <?php
              $statusOf = fn($c) => !$c['pdf_path'] ? 'Missing PDF' : ($c['emailed_at'] ? 'Emailed' : 'Not sent yet');
              $groupKey = fn($c) => $groupBy === 'event' ? (($c['cert_type'] ?? '') === 'membership' ? 'membership' : 'e' . (int)$c['event_id']) : ($groupBy === 'status' ? $statusOf($c) : '');
              $groupCounts = $groupBy ? array_count_values(array_map($groupKey, $certificates)) : [];
              $lastGroup = null;
            ?>
            <?php foreach ($certificates as $c): $verify = CERT_VERIFY_URL . '?id=' . $c['uuid']; $isMembership = ($c['cert_type'] ?? 'event') === 'membership';
              $gk = $groupKey($c);
              if ($groupBy && $gk !== $lastGroup): $lastGroup = $gk;
                $gLabel = $groupBy === 'status' ? $gk : ($gk === 'membership' ? 'Membership certificates' : ($c['event_title'] ?: 'No event')); ?>
            <tr class="bg-gray-50/80 border-t-2 border-gray-200" data-group-head="<?= ex($gk) ?>">
              <td class="px-4 py-2.5"><input type="checkbox" class="accent-rarl-red w-4 h-4" data-group-select="<?= ex($gk) ?>" aria-label="Select all in <?= ex($gLabel) ?>"/></td>
              <td colspan="6" class="px-3 py-2.5">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="font-semibold text-gray-900 text-sm"><?= ex($gLabel) ?></span>
                  <span class="text-xs text-gray-500"><?= (int)$groupCounts[$gk] ?> on this page<?= $groupBy === 'event' && $gk !== 'membership' && $c['event_date'] ? ' · ' . date('d M Y', strtotime($c['event_date'])) : '' ?></span>
                  <?php if ($groupBy === 'event' && $gk !== 'membership' && $c['event_id']): ?>
                  <a href="certificates.php?export=zip&event=<?= (int)$c['event_id'] ?>" class="ms-auto inline-flex items-center gap-1.5 text-xs font-semibold text-gray-700 hover:text-rarl-red"><i class="fa-solid fa-file-zipper"></i> Download ZIP</a>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endif; ?>
            <tr class="hover:bg-gray-50" data-group="<?= ex($gk) ?>">
              <td class="px-4 py-3" data-etype="<?= ex($c['event_type'] ?? '') ?>" data-has-pdf="<?= $c['pdf_path'] ? 1 : 0 ?>" data-sent="<?= $c['emailed_at'] ? 1 : 0 ?>"><?= bulkRowCheckbox((int)$c['id']) ?></td>
              <td class="px-3 py-3" data-sort="<?= ex($c['recipient_name']) ?>">
                <div class="flex items-center gap-2.5 min-w-0">
                  <span class="w-8 h-8 rounded-full bg-rarl-red/10 text-rarl-red font-bold text-xs flex items-center justify-center flex-shrink-0"><?= ex(mb_strtoupper(mb_substr(preg_replace('/^(dr|prof|mr|mrs|ms)\.?\s+/i', '', $c['recipient_name']), 0, 1))) ?></span>
                  <div class="min-w-0"><p class="font-medium text-gray-900 text-xs truncate max-w-[150px]"><?= ex(properName($c['recipient_name'])) ?></p><p class="text-[10px] text-gray-400 truncate max-w-[150px]"><?= ex($c['recipient_email']) ?></p></div>
                </div>
              </td>
              <td class="px-3 py-3" data-sort="<?= ex($c['issued_at']) ?>">
                <button type="button" class="copy-btn whitespace-nowrap font-mono text-[10px] text-gray-700 bg-gray-100 hover:bg-gray-200 px-2 py-0.5 rounded" data-copy="<?= ex($c['certificate_no']) ?>" title="Copy certificate number"><?= ex($c['certificate_no']) ?></button>
                <span class="block text-[10px] text-gray-400 mt-0.5 whitespace-nowrap" title="Issued <?= ex($c['issued_at']) ?>">Issued <?= date('d M Y', strtotime($c['issued_at'])) ?></span>
              </td>
              <td class="px-3 py-3 text-[11px] text-gray-600"><?= $isMembership ? '<span class="font-semibold text-purple-600">Membership</span>' : '<span class="line-clamp-2 max-w-[150px] block" title="' . ex($c['event_title'] ?? '') . '">' . ex(mb_strimwidth($c['event_title'] ?? '', 0, 40, '…')) . '</span>' ?></td>
              <td class="px-3 py-3" data-sort="<?= ex($c['member_status'] ?? 'zz') ?>">
                <?php $ms = $c['member_status'] ?? null; if ($ms === 'active'): ?>
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-green-50 text-green-700 whitespace-nowrap"><i class="fa-solid fa-check"></i> Member</span>
                <?php elseif ($ms): ?>
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-50 text-amber-700 whitespace-nowrap"><?= ex(ucfirst($ms)) ?> member</span>
                <?php else: ?>
                <span class="block text-[10px] text-gray-500 whitespace-nowrap">Not a member</span>
                <form method="POST" class="inline"><?= acsrfField() ?><input type="hidden" name="action" value="invite_cert"><input type="hidden" name="cert_id" value="<?= $c['id'] ?>"><input type="hidden" name="return_qs" value="<?= ex($qs) ?>">
                  <button type="submit" class="mt-0.5 inline-flex items-center gap-1 text-[11px] font-semibold text-green-700 hover:underline whitespace-nowrap"><i class="fa-solid fa-user-plus"></i> Invite</button>
                </form>
                <?php endif; ?>
              </td>
              <td class="px-3 py-3">
                <?php if (!$c['pdf_path']): ?><span class="inline-flex items-center gap-1 whitespace-nowrap text-[10px] font-semibold text-red-700 bg-red-50 px-2 py-0.5 rounded-full"><i class="fa-solid fa-file-circle-exclamation"></i> No PDF</span>
                <?php elseif ($c['emailed_at']): ?><span class="inline-flex items-center gap-1 whitespace-nowrap text-[10px] font-semibold text-green-700 bg-green-50 px-2 py-0.5 rounded-full" title="<?= ex($c['emailed_at']) ?>"><i class="fa-solid fa-check"></i> Sent <?= date('d M', strtotime($c['emailed_at'])) ?></span>
                <?php else: ?><span class="inline-flex items-center gap-1 whitespace-nowrap text-[10px] font-semibold text-amber-700 bg-amber-50 px-2 py-0.5 rounded-full"><i class="fa-solid fa-clock"></i> Not sent</span><?php endif; ?>
              </td>
              <td class="px-4 py-3">
                <div class="flex items-center justify-end gap-0.5">
                  <?php if ($c['pdf_path']): ?>
                  <a href="../uploads/certificates/<?= urlencode($c['pdf_path']) ?>" target="_blank" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900" title="Open PDF"><i class="fa-solid fa-file-pdf"></i></a>
                  <?php endif; ?>
                  <button type="button" class="copy-btn w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900" data-copy="<?= ex($verify) ?>" title="Copy verification link"><i class="fa-solid fa-link"></i></button>
                  <?php if ($c['pdf_path']): ?>
                  <form method="POST" class="inline"><?= acsrfField() ?><input type="hidden" name="action" value="email_cert"><input type="hidden" name="cert_id" value="<?= $c['id'] ?>"><input type="hidden" name="return_qs" value="<?= ex($qs) ?>">
                    <button type="button" data-email-one="<?= $c['id'] ?>" data-email-type="<?= ex($c['event_type'] ?? '') ?>" data-email-to="<?= ex($c['recipient_email']) ?>" data-email-sent="<?= $c['emailed_at'] ? 1 : 0 ?>" class="w-8 h-8 inline-flex items-center justify-center rounded-lg <?= $c['emailed_at'] ? 'text-gray-500 hover:bg-gray-100' : 'text-amber-600 bg-amber-50 hover:bg-amber-100' ?>" title="<?= $c['emailed_at'] ? 'Resend email' : 'Send email' ?>"><i class="fa-solid fa-paper-plane"></i></button>
                  </form>
                  <?php endif; ?>
                  <?php if (!$isMembership): ?>
                  <button type="button" data-regen="<?= $c['id'] ?>" data-regen-tpl="<?= (int)$c['template_id'] ?>" data-regen-name="<?= ex($c['recipient_name']) ?>" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900" title="Regenerate certificate"><i class="fa-solid fa-rotate"></i></button>
                  <?php endif; ?>
                  <form method="POST" class="inline" data-confirm="Delete the certificate for <?= ex($c['recipient_name']) ?>? Its verification link will stop working."><?= acsrfField() ?><input type="hidden" name="action" value="delete_cert"><input type="hidden" name="cert_id" value="<?= $c['id'] ?>"><input type="hidden" name="return_qs" value="<?= ex($qs) ?>">
                    <button type="submit" class="w-8 h-8 inline-flex items-center justify-center rounded-lg text-gray-400 hover:bg-red-50 hover:text-red-600" title="Delete"><i class="fa-solid fa-trash-can"></i></button>
                  </form>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="px-4 py-3 border-t border-gray-100 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
        <span><?= $total ? 'Showing ' . number_format(($page - 1) * $perPage + 1) . '–' . number_format(min($total, $page * $perPage)) . ' of ' . number_format($total) : '0 results' ?></span>
        <?php if ($pages > 1): ?>
        <div class="flex items-center gap-1">
          <a href="<?= ex($pageUrl(['page' => $page - 1])) ?>" class="px-2.5 py-1.5 rounded-lg border border-gray-200 <?= $page <= 1 ? 'pointer-events-none opacity-40' : 'hover:bg-gray-50' ?>"><i class="fa-solid fa-chevron-left"></i></a>
          <span class="px-2">Page <?= $page ?> of <?= $pages ?></span>
          <a href="<?= ex($pageUrl(['page' => $page + 1])) ?>" class="px-2.5 py-1.5 rounded-lg border border-gray-200 <?= $page >= $pages ? 'pointer-events-none opacity-40' : 'hover:bg-gray-50' ?>"><i class="fa-solid fa-chevron-right"></i></a>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<dialog id="new-event" class="rarl-dialog w-full max-w-md">
  <form method="POST" class="p-6 space-y-3">
    <?= acsrfField() ?><input type="hidden" name="action" value="create_event">
    <div class="flex items-center justify-between mb-2"><h2 class="font-heading font-bold text-lg">New event</h2><button type="button" onclick="this.closest('dialog').close()" class="w-8 h-8 rounded-lg text-gray-400 hover:bg-gray-100" aria-label="Close"><i class="fa-solid fa-xmark"></i></button></div>
    <input type="text" name="ev_title" required placeholder="Event title" class="<?= $input ?>"/>
    <div class="grid grid-cols-2 gap-2">
      <select name="ev_type" class="<?= $input ?>">
        <?php foreach (['workshop','webinar','hackathon','competition','volunteer','conference','seminar','other'] as $t): ?><option value="<?= $t ?>"><?= ucfirst($t) ?></option><?php endforeach; ?>
      </select>
      <input type="date" name="ev_date" value="<?= date('Y-m-d') ?>" class="<?= $input ?>"/>
    </div>
    <textarea name="ev_desc" rows="2" placeholder="Description (optional)" class="<?= $input ?> resize-none"></textarea>
    <div class="flex justify-end gap-2 pt-2">
      <button type="button" onclick="this.closest('dialog').close()" class="px-4 py-2 text-sm font-semibold text-gray-600 hover:bg-gray-100 rounded-xl">Cancel</button>
      <button type="submit" class="px-4 py-2 bg-gray-900 hover:bg-gray-700 text-white text-sm font-semibold rounded-xl">Create event</button>
    </div>
  </form>
</dialog>

<?php if ($view === 'history'): ?>
<?= bulkBarScript() ?>
<script>
(function () {
  const rows = () => [...document.querySelectorAll('.row-check')];
  const fire = el => el.dispatchEvent(new Event('change', {bubbles: true}));
  // Group checkbox selects that group's rows.
  document.querySelectorAll('[data-group-select]').forEach(g => g.addEventListener('change', () => {
    document.querySelectorAll('tr[data-group="' + CSS.escape(g.dataset.groupSelect) + '"] .row-check').forEach(c => { c.checked = g.checked; });
    rows().length && fire(rows()[0]);
  }));
  // Keep the top and group checkboxes in step with the rows, whichever was clicked.
  document.addEventListener('change', e => {
    if (!e.target.classList.contains('row-check') && e.target.id !== 'select-all' && !e.target.dataset.groupSelect) return;
    const top = document.getElementById('select-all'), rs = rows();
    if (top && e.target !== top) { top.checked = rs.length && rs.every(c => c.checked); top.indeterminate = !top.checked && rs.some(c => c.checked); }
    if (top && e.target === top) top.indeterminate = false;
    document.querySelectorAll('[data-group-select]').forEach(g => {
      const rs = [...document.querySelectorAll('tr[data-group="' + CSS.escape(g.dataset.groupSelect) + '"] .row-check')];
      g.checked = rs.length && rs.every(c => c.checked); g.indeterminate = !g.checked && rs.some(c => c.checked);
    });
  });
  // "Select all N matching": bulk actions apply to every certificate matching the filters, across pages.
  const bar = document.getElementById('all-matching'), flag = document.querySelector('#bulk-form [name=all_matching]'), all = document.getElementById('select-all');
  if (!bar || !flag || !all) return;
  const count = document.getElementById('bulk-count');
  function setAll(on) {
    flag.value = on ? '1' : '0';
    bar.querySelector('[data-am-on]').hidden = on; bar.querySelector('[data-am-off]').hidden = !on;
    bar.querySelector('[data-am-text]').textContent = on ? 'All <?= number_format($total) ?> certificates matching your filters are selected.' : 'All <?= count($certificates) ?> on this page are selected.';
    if (count) count.textContent = on ? '<?= number_format($total) ?>' : rows().filter(c => c.checked).length;
  }
  document.addEventListener('change', e => {
    if (!e.target.classList.contains('row-check') && e.target !== all) return;
    const allOnPage = rows().length && rows().every(c => c.checked);
    bar.hidden = !allOnPage; if (!allOnPage) setAll(false); else if (flag.value === '1') setAll(true);
  });
  bar.querySelector('[data-am-on]').addEventListener('click', () => setAll(true));
  bar.querySelector('[data-am-off]').addEventListener('click', () => { rows().forEach(c => { c.checked = false; }); all.checked = false; setAll(false); bar.hidden = true; fire(all); });
})();
</script>
<script>
(function() {
  // Copy buttons
  document.querySelectorAll('.copy-btn').forEach(b => b.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(b.dataset.copy); rarlToast('Copied to clipboard', 'success'); } catch (e) { prompt('Copy:', b.dataset.copy); }
  }));

})();
</script>
<?php endif; ?>

<?php if ($view === 'history'):
  adminModalOpen('regen-modal', 'Regenerate certificate', '<span id="regen-sub"></span>', ['form' => true, 'width' => '640px', 'form_attrs' => 'id="regen-form"']); ?>
  <input type="hidden" name="action" value="regen_cert">
  <input type="hidden" name="cert_id" id="regen-id">
  <input type="hidden" name="return_qs" value="<?= ex($qs) ?>">
  <fieldset class="grid sm:grid-cols-2 gap-2">
    <legend class="sr-only">Design</legend>
    <label class="flex gap-3 p-3 rounded-xl border border-gray-200 cursor-pointer has-[:checked]:border-rarl-red has-[:checked]:bg-red-50/40">
      <input type="radio" name="regen_mode" value="keep" checked class="mt-1 accent-rarl-red">
      <span><span class="block text-sm font-semibold text-gray-900">Existing design</span><span class="block text-xs text-gray-500" id="regen-cur">Rebuild with the design it already uses.</span></span>
    </label>
    <label class="flex gap-3 p-3 rounded-xl border border-gray-200 cursor-pointer has-[:checked]:border-rarl-red has-[:checked]:bg-red-50/40">
      <input type="radio" name="regen_mode" value="new" class="mt-1 accent-rarl-red">
      <span><span class="block text-sm font-semibold text-gray-900">New design</span><span class="block text-xs text-gray-500">Pick a design to replace the old one.</span></span>
    </label>
  </fieldset>
  <div id="regen-new" class="hidden space-y-2">
    <label for="regen-tpl" class="block text-sm font-semibold text-gray-800">New design</label>
    <select name="new_template_id" id="regen-tpl" class="<?= $input ?>">
      <?php foreach ($templates as $t): ?><option value="<?= $t['id'] ?>"><?= ex($t['name']) ?><?= $t['is_default'] ? ' (default)' : '' ?></option><?php endforeach; ?>
    </select>
    <div class="rounded-xl overflow-hidden border border-gray-100 bg-gray-50">
      <?php foreach ($templates as $t): ?><div data-rthumb="<?= $t['id'] ?>" class="hidden pointer-events-none"><?= renderTemplateHtml($t, templateSampleData('certificate')) ?></div><?php endforeach; ?>
    </div>
    <p class="text-xs text-gray-500">The certificate number and verification link stay the same. Re-send the email if recipients need the new PDF.</p>
  </div>
<?php adminModalClose('<i class="fa-solid fa-rotate"></i> Regenerate', '', true); ?>
<script>
(function () {
  const dlg = document.getElementById('regen-modal'), form = document.getElementById('regen-form');
  if (!dlg) return;
  const names = <?= json_encode((object)array_column(array_map(fn($t) => ['id' => (int)$t['id'], 'n' => html_entity_decode($t['name'], ENT_QUOTES, 'UTF-8')], $templates), 'n', 'id')) ?>;
  const defId = <?= (int)($defaultTpl['id'] ?? 0) ?>;
  const sel = document.getElementById('regen-tpl'), box = document.getElementById('regen-new');
  const sync = () => {
    box.classList.toggle('hidden', form.regen_mode.value !== 'new');
    dlg.querySelectorAll('[data-rthumb]').forEach(d => d.classList.toggle('hidden', d.dataset.rthumb !== sel.value));
  };
  form.addEventListener('change', sync);
  let bulk = false;
  const open = (title, cur) => {
    document.getElementById('regen-sub').textContent = title;
    document.getElementById('regen-cur').textContent = cur;
    form.regen_mode.value = 'keep'; sync();
    dlg.showModal();
  };
  document.addEventListener('click', e => {
    const one = e.target.closest('[data-regen]');
    if (one) {
      bulk = false;
      document.getElementById('regen-id').value = one.dataset.regen;
      const tid = +one.dataset.regenTpl || defId;
      if (names[tid]) sel.value = tid;
      open(one.dataset.regenName, 'Currently: ' + (names[tid] || 'default design') + '.');
      return;
    }
    const many = e.target.closest('[data-regen-bulk]');
    if (many) {
      e.preventDefault(); bulk = true;
      open(document.getElementById('bulk-count').textContent + ' selected certificates', 'Each keeps the design it already uses.');
    }
  }, true);
  form.addEventListener('submit', e => {
    if (!bulk) return;
    // Bulk: send the choice through the selection form.
    e.preventDefault();
    const bf = document.getElementById('bulk-form');
    bf.querySelectorAll('.regen-x').forEach(n => n.remove());
    [['regen_mode', form.regen_mode.value], ['new_template_id', sel.value]].forEach(([k, v]) => {
      const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; i.className = 'regen-x'; bf.appendChild(i);
    });
    document.getElementById('bulk-op').value = 'regen';
    dlg.close(); bf.submit();
  });
})();
</script>
<?php endif; ?>

<?php if ($view === 'history'):
  $copies = []; foreach (['webinar','seminar','workshop','conference','hackathon','competition','volunteer','other'] as $ty) $copies[$ty] = certEmailCopy($ty);
  adminModalOpen('email-modal', 'Email certificate', '<span id="em-sub"></span>', ['form' => true, 'width' => '980px', 'form_attrs' => 'id="em-form"']); ?>
  <input type="hidden" name="action" value="email_cert">
  <input type="hidden" name="cert_id" id="em-id">
  <input type="hidden" name="return_qs" value="<?= ex($qs) ?>">
  <input type="hidden" name="email_custom" id="em-custom" value="">
  <div class="grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] gap-5">
    <div class="space-y-3">
      <div><label for="em-subject" class="block text-xs font-semibold text-gray-700 mb-1">Subject</label><input id="em-subject" name="email_subject" class="<?= $input ?>"></div>
      <div><label for="em-headline" class="block text-xs font-semibold text-gray-700 mb-1">Headline</label><input id="em-headline" name="email_headline" class="<?= $input ?>"></div>
      <div><label for="em-message" class="block text-xs font-semibold text-gray-700 mb-1">Message</label><textarea id="em-message" name="email_message" rows="6" class="<?= $input ?> resize-y"></textarea></div>
      <div><label for="em-closing" class="block text-xs font-semibold text-gray-700 mb-1">Closing line</label><textarea id="em-closing" name="email_closing" rows="2" class="<?= $input ?> resize-y"></textarea></div>
      <div class="text-xs text-gray-500">
        <p class="mb-1">Insert for each person:</p>
        <div class="flex flex-wrap gap-1.5">
          <?php foreach (['{first_name}', '{name}', '{event}', '{date}', '{cert_no}'] as $ph): ?><button type="button" data-ph="<?= $ph ?>" class="px-2 py-0.5 rounded-md bg-gray-100 hover:bg-gray-200 font-mono text-[11px] text-gray-700"><?= $ph ?></button><?php endforeach; ?>
        </div>
        <p class="mt-2">The PDF is attached and the LinkedIn and verify buttons are added automatically.</p>
        <button type="button" id="em-reset" class="mt-2 text-rarl-red font-semibold hover:underline"><i class="fa-solid fa-rotate-left"></i> Reset to default wording</button>
      </div>
    </div>
    <div class="min-w-0">
      <p class="text-xs font-semibold text-gray-700 mb-1">Preview <span class="font-normal text-gray-500" id="em-pv-who"></span></p>
      <div class="rounded-xl border border-gray-200 bg-gray-50 overflow-hidden">
        <div class="px-3 py-2 border-b border-gray-200 bg-white text-xs text-gray-700 truncate"><span class="text-gray-400">Subject:</span> <span id="em-pv-subject"></span></div>
        <iframe id="em-pv" title="Email preview" class="w-full h-[440px] bg-white" sandbox="allow-same-origin allow-popups"></iframe>
      </div>
    </div>
  </div>
<?php adminModalClose('<i class="fa-solid fa-paper-plane"></i> <span id="em-go">Send</span>', '', true); ?>
<script>
(function () {
  const dlg = document.getElementById('email-modal'), form = document.getElementById('em-form');
  if (!dlg) return;
  const copies = <?= json_encode($copies, JSON_UNESCAPED_UNICODE) ?>;
  const F = ['subject', 'headline', 'message', 'closing'], el = k => document.getElementById('em-' + k);
  let bulk = null, previewId = 0, type = 'other', timer, lastField = el('message');
  const fill = () => { const c = copies[type] || copies.other; F.forEach(k => el(k).value = c[k]); document.getElementById('em-custom').value = ''; };
  const edited = () => F.some(k => el(k).value !== (copies[type] || copies.other)[k]);
  async function preview() {
    if (!previewId) return;
    const fd = new FormData(form); fd.set('action', 'email_preview'); fd.set('cert_id', previewId);
    try {
      const r = await fetch('certificates.php', {method: 'POST', body: fd});
      document.getElementById('em-pv').srcdoc = await r.text();
      document.getElementById('em-pv-subject').textContent = decodeURIComponent(r.headers.get('X-Email-Subject') || '');
    } catch (e) {}
  }
  const queue = () => { clearTimeout(timer); timer = setTimeout(preview, 300); };
  F.forEach(k => el(k).addEventListener('input', () => { document.getElementById('em-custom').value = edited() ? '1' : ''; queue(); }));
  F.forEach(k => el(k).addEventListener('focus', () => lastField = el(k)));
  dlg.querySelectorAll('[data-ph]').forEach(b => b.addEventListener('click', () => {
    const f = lastField, s = f.selectionStart ?? f.value.length;
    f.value = f.value.slice(0, s) + b.dataset.ph + f.value.slice(f.selectionEnd ?? s);
    f.focus(); f.selectionStart = f.selectionEnd = s + b.dataset.ph.length; f.dispatchEvent(new Event('input'));
  }));
  document.getElementById('em-reset').addEventListener('click', () => { fill(); preview(); });
  const open = (sub, who, go) => {
    document.getElementById('em-sub').textContent = sub;
    document.getElementById('em-pv-who').textContent = who;
    document.getElementById('em-go').textContent = go;
    fill(); dlg.showModal(); preview();
  };
  document.addEventListener('click', e => {
    const one = e.target.closest('[data-email-one]');
    if (one) {
      e.preventDefault(); bulk = null;
      previewId = +one.dataset.emailOne; type = one.dataset.emailType || 'other';
      document.getElementById('em-id').value = previewId;
      open('To ' + one.dataset.emailTo, '', one.dataset.emailSent === '1' ? 'Resend' : 'Send');
      return;
    }
    const many = e.target.closest('[data-email-bulk]');
    if (many) {
      e.preventDefault(); e.stopImmediatePropagation();
      bulk = many.dataset.emailBulk;
      const rows = [...document.querySelectorAll('.row-check:checked')].map(c => c.closest('td'));
      const target = rows.filter(td => td.dataset.hasPdf === '1' && (bulk === 'resend' || td.dataset.sent !== '1'));
      const allMatching = document.querySelector('#bulk-form [name=all_matching]')?.value === '1';
      if (!target.length && !allMatching) { rarlToast(bulk === 'send' ? 'All selected certificates were already emailed. Use Resend.' : 'None of the selected certificates have a PDF yet.', 'error'); return; }
      const first = (target[0] || rows[0]);
      previewId = +first.querySelector('.row-check').value; type = first.dataset.etype || 'other';
      const types = new Set(target.map(td => td.dataset.etype || 'other'));
      const n = allMatching ? document.getElementById('bulk-count').textContent : target.length;
      open(n + ' recipient' + (n == 1 ? '' : 's') + (types.size > 1 ? ' · mixed event types: each gets its own wording unless you edit it' : ''), '(first recipient)', 'Send ' + n + ' email' + (n == 1 ? '' : 's'));
    }
  }, true);
  form.addEventListener('submit', e => {
    if (!bulk) return;
    e.preventDefault();
    const bf = document.getElementById('bulk-form');
    bf.querySelectorAll('.em-x').forEach(n => n.remove());
    ['email_custom', ...F.map(k => 'email_' + k)].forEach(k => {
      const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = form.elements[k].value; i.className = 'em-x'; bf.appendChild(i);
    });
    document.getElementById('bulk-op').value = bulk;
    dlg.close(); bf.submit();
  });
})();
</script>
<?php endif; ?>
<?php }, 'certificates', 'Certificates');
