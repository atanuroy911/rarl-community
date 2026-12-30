<?php
/**
 * RARL — posts new talks on the main website's blog (WordPress REST API).
 * Connected in Admin → Talks & slides with a WordPress application password.
 * The post holds the view-only viewer (embed.php), so the slides stay protected,
 * and a new version or a hidden talk takes effect on the blog by itself.
 */

function blogKey(): string { return hash_hmac('sha256', 'blog-password:' . SECRET_SALT, appSecret(), true); }

/** ['url','user','pass','status','category','categories'], or null when the blog isn't connected. */
function blogConfig(): ?array {
    $c = json_decode(setting('blog_share', ''), true);
    if (!is_array($c) || empty($c['pass'])) return null;
    $raw = base64_decode($c['pass']);
    $pass = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', blogKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pass === false ? null : ['pass' => $pass] + $c;
}
function blogSave(array $c): void {
    $iv = random_bytes(12);
    $enc = openssl_encrypt($c['pass'], 'aes-256-gcm', blogKey(), OPENSSL_RAW_DATA, $iv, $tag);
    settingSet('blog_share', json_encode(['pass' => base64_encode($iv . $tag . $enc)] + $c));
}
function blogHost(array $c): string { return (string)preg_replace('/^www\./', '', (string)parse_url($c['url'], PHP_URL_HOST)); }

/** One API call. Returns the decoded answer; throws RuntimeException with a message fit for the admin. */
function blogRequest(array $c, string $method, string $path, ?array $json = null, ?string $file = null, string $name = ''): array {
    $ch = curl_init($c['url'] . '/wp-json/wp/v2/' . $path);
    $head = ['Accept: application/json'];
    if ($file !== null) { $head[] = 'Content-Type: image/jpeg'; $head[] = 'Content-Disposition: attachment; filename="' . $name . '"'; }
    elseif ($json !== null) $head[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25,
        CURLOPT_USERPWD => $c['user'] . ':' . $c['pass'], CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_HTTPHEADER => $head,
        CURLOPT_USERAGENT => 'RARL Community',
    ]);
    if ($file !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $file);
    elseif ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_INVALID_UTF8_SUBSTITUTE));
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('The blog did not answer.');
    $r = json_decode($body, true);
    if ($code >= 200 && $code < 300 && is_array($r)) return $r;
    if ($code === 401) throw new RuntimeException('The blog refused the sign-in. Check the username and application password, and that Wordfence allows application passwords.');
    if ($code === 403) throw new RuntimeException('The blog blocked this request' . (!empty($r['message']) ? ': ' . strip_tags((string)$r['message']) : '. Wordfence may be blocking it.'));
    if ($code >= 300 && $code < 400) throw new RuntimeException('That address forwards somewhere else. Use the exact address of the blog.');
    throw new RuntimeException(!empty($r['message']) ? strip_tags((string)$r['message']) : "The blog answered with error {$code}.");
}

/** Signs in, checks the account may post the viewer, and stores the connection. Throws like blogRequest(). */
function blogConnect(string $url, string $user, string $pass): array {
    $p = parse_url(cleanUrl($url)) ?: [];
    $local = in_array($p['host'] ?? '', ['127.0.0.1', 'localhost'], true);
    if (empty($p['host']) || (($p['scheme'] ?? '') !== 'https' && !$local)) throw new RuntimeException('The blog address must start with https://');
    $c = ['url' => $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . rtrim($p['path'] ?? '', '/'), 'user' => trim($user), 'pass' => preg_replace('/\s+/', '', $pass)];
    if ($c['user'] === '' || $c['pass'] === '') throw new RuntimeException('Enter the username and the application password.');
    $me = blogRequest($c, 'GET', 'users/me?context=edit');
    // Without unfiltered_html WordPress silently strips the viewer from the post.
    foreach (['publish_posts', 'upload_files', 'unfiltered_html'] as $cap) if (empty($me['capabilities'][$cap])) throw new RuntimeException('That WordPress account can\'t post slides. Use an Editor or Administrator account.');
    $c['categories'] = [];
    foreach (blogRequest($c, 'GET', 'categories?per_page=100&_fields=id,name,slug') as $k) $c['categories'][(int)$k['id']] = html_entity_decode($k['name'], ENT_QUOTES);
    $c += ['status' => 'publish', 'category' => (int)array_search('News', $c['categories'], true)];
    blogSave($c);
    return $c;
}

/** Title, message and link for a set of talks; used for Updates and for the blog. */
function talksShareText(array $rows): array {
    $plain = fn($s) => html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8');
    $n = count($rows); $f = $rows[0]; $oneEvent = count(array_unique(array_column($rows, 'event_id'))) === 1;
    $who = array_values(array_unique(array_filter(array_map(fn($r) => $plain($r['speaker_name']), $rows))));
    return [
        'title' => $n === 1 ? 'Slides: ' . $plain($f['title']) : 'Slides from ' . ($oneEvent && $f['event_title'] ? $plain($f['event_title']) : "{$n} new talks"),
        'body'  => 'Read the slides online.' . ($who ? ' ' . (count($who) === 1 ? 'Speaker: ' : 'Speakers: ') . implode(', ', $who) . '.' : ''),
        'link'  => $n === 1 ? talkUrl($f) : rtrim(SITE_URL, '/') . '/resources.php?view=talks' . ($oneEvent && $f['event_id'] ? '&event=' . (int)$f['event_id'] : ''),
    ];
}

/** The post body as WordPress blocks: per talk a heading, who and where, the summary and the viewer. */
function blogTalksHtml(array $rows): string {
    $para = fn(string $h) => "<!-- wp:paragraph -->\n<p>{$h}</p>\n<!-- /wp:paragraph -->\n\n";
    $many = count($rows) > 1; $out = '';
    foreach ($rows as $t) {
        if ($many) $out .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . ex($t['title']) . "</h2>\n<!-- /wp:heading -->\n\n";
        $by = implode(', ', array_filter([ex($t['speaker_name']), ex($t['speaker_affiliation'])]));
        $at = $t['event_title'] ? 'Presented at ' . ex($t['event_title']) . ($t['event_date'] ? ', ' . date('j F Y', strtotime($t['event_date'])) : '') . '.' : '';
        if ($by || $at) $out .= $para(trim(($by ? "<strong>{$by}</strong>" . ($at ? '<br>' : '') : '') . $at));
        if ($t['description']) $out .= $para(nl2br(ex($t['description']), false));
        $out .= "<!-- wp:html -->\n" . talkEmbedCode($t) . "\n<!-- /wp:html -->\n\n";
        $out .= $para('<a href="' . ex(talkUrl($t)) . '">Open these slides on RARL Community</a>');
    }
    return $out;
}

/**
 * Posts talks on the blog as one post. Members-only and hidden talks are left out.
 * Never posts the same talk twice: it looks for its own earlier post, and unless
 * $force is set also for a blog post with a similar title.
 * Returns ['url','status','existing' => bool] or null when there is nothing to post; throws RuntimeException.
 */
function blogShareTalks(array $rows, bool $force = false): ?array {
    $c = blogConfig();
    $rows = array_values(array_filter($rows, fn($t) => $t['is_published'] && $t['access_level'] === 'public' && empty($t['blog_post_id'])));
    if (!$c || !$rows) return null;
    $text = talksShareText($rows);
    $slug = 'slides-' . (count($rows) === 1 ? $rows[0]['slug'] : 'talks-' . implode('-', array_slice(array_column($rows, 'id'), 0, 12)));
    $any = 'publish,draft,pending,future,private';
    $remember = function (array $p) use ($rows): void {
        $s = db()->prepare('UPDATE talks SET blog_post_id = ?, blog_post_url = ? WHERE id = ?');
        foreach ($rows as $t) $s->execute([(int)$p['id'], mb_substr((string)$p['link'], 0, 500), $t['id']]);
    };
    // An earlier attempt may have reached the blog although its answer never reached us.
    $old = blogRequest($c, 'GET', 'posts?slug=' . rawurlencode($slug) . "&status={$any}&_fields=id,link,status");
    if ($old) { $remember($old[0]); return ['url' => $old[0]['link'], 'status' => $old[0]['status'], 'existing' => true]; }
    if (!$force) {
        $q = count($rows) === 1 ? html_entity_decode($rows[0]['title'], ENT_QUOTES) : $text['title'];
        foreach (blogRequest($c, 'GET', 'posts?per_page=20&search=' . rawurlencode($q) . "&status={$any}&_fields=id,link,status,title") as $p)
            if (dupSimilar($q, (string)$p['title']['rendered'])) return ['url' => $p['link'], 'status' => $p['status'], 'existing' => true, 'similar' => true];
    }
    $image = 0;
    try {   // the first slide as the post's picture; a post without one is still fine
        $cover = talkDir($rows[0]['storage_key']) . '/cover.jpg';
        if (is_file($cover)) $image = (int)(blogRequest($c, 'POST', 'media', null, (string)file_get_contents($cover), "{$slug}.jpg")['id'] ?? 0);
    } catch (RuntimeException $e) { error_log('Blog cover: ' . $e->getMessage()); }
    $post = blogRequest($c, 'POST', 'posts', array_filter([
        'title' => $text['title'], 'slug' => $slug, 'content' => blogTalksHtml($rows), 'excerpt' => $text['body'],
        'status' => $c['status'], 'categories' => !empty($c['category']) ? [(int)$c['category']] : null, 'featured_media' => $image ?: null,
    ], fn($v) => $v !== null));
    $remember($post);
    return ['url' => $post['link'], 'status' => $post['status'], 'existing' => false];
}
