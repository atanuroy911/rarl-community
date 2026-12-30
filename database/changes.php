<?php
/**
 * RARL — one-off data changes.
 *
 * Schema changes do NOT go here: edit database/schema.sql instead.
 * Use this only for a data fix that must run exactly once on every install,
 * e.g. renaming a value or moving data into a new column. Each entry runs
 * once (recorded in schema_migrations as "change:<name>") and must be safe
 * if the data it expects is not there.
 *
 * Keep names dated and descriptive, and never rename or remove an entry that
 * has been deployed.
 *
 * Example:
 *   '2026-11-01 fill new members.country_code' => function (PDO $pdo): void {
 *       $pdo->exec("UPDATE members SET country_code = 'GB' WHERE country = 'United Kingdom' AND country_code IS NULL");
 *   },
 */
return [
    // Events gained a time zone, derived UTC start/end and a share key. Existing
    // events were entered in the site's time zone, so they keep meaning that.
    '2026-11-23 events: time zone, UTC times, share keys' => function (PDO $pdo): void {
        $pdo->prepare('UPDATE events SET timezone = ? WHERE timezone IS NULL')->execute([date_default_timezone_get()]);
        $upd = $pdo->prepare('UPDATE events SET starts_at_utc = ?, ends_at_utc = ?, share_token = COALESCE(share_token, ?) WHERE id = ?');
        foreach ($pdo->query('SELECT * FROM events')->fetchAll() as $e) {
            $u = eventUtcColumns($e);
            $upd->execute([$u['starts_at_utc'], $u['ends_at_utc'], eventNewShareToken(), $e['id']]);
        }
    },

    // The site's topics. They live here, not in seed.sql, so a topic an admin
    // deletes stays deleted. Older topics are hidden, not removed: Admin →
    // Resources can show them again.
    '2026-12-30 topics: Robotics, Automation, Digital Twins' => function (PDO $pdo): void {
        $pdo->exec("UPDATE resource_categories SET is_published = 0, display_order = display_order + 10 WHERE slug NOT IN ('robotics', 'automation', 'digital-twins')");
        $add = $pdo->prepare('INSERT INTO resource_categories (name, slug, icon_emoji, description, display_order) VALUES (?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE is_published = 1, display_order = VALUES(display_order)');
        $add->execute(['Robotics', 'robotics', '🤖', 'Robot design, control, perception and service robots.', 1]);
        $add->execute(['Automation', 'automation', '⚙️', 'Industrial automation, control systems and smart manufacturing.', 2]);
        $add->execute(['Digital Twins', 'digital-twins', '🌐', 'Virtual models of robots, machines and processes, kept in step with the real ones.', 3]);
    },

    // Announces the journal once in Updates and on every member's home page.
    '2026-12-30 updates: RAD journal launch' => function (PDO $pdo): void {
        $pdo->prepare("INSERT INTO announcements (title, content, type, is_pinned, is_published, link_url, link_label) VALUES (?,?,'opportunity',0,1,?,'Submit a paper')")->execute([
            'Our new journal: Robotics, Automation and Digital Twins (RAD)',
            "RARL is the academic supporter of a new peer-reviewed, open-access journal, published by Hovin Publishing.\n\nIt welcomes original research, methods, experimental results and critical reviews in robotics, intelligent automation, digital twins, AI, smart sensing and electronic noses.\n\nThe journal is open for submissions now.",
            JOURNAL_URL . '/about/submissions']);
    },

    // Event posts are now unpinned when their event ends. Older ones are matched
    // by title; if the event was renamed since, the date in the post decides.
    '2026-12-30 updates: link event posts to their events' => function (PDO $pdo): void {
        $pdo->exec("UPDATE announcements a JOIN events e ON a.title = CONCAT('New event: ', e.title) SET a.event_id = e.id WHERE a.type = 'event' AND a.event_id IS NULL");
        foreach ($pdo->query("SELECT id, content FROM announcements WHERE type = 'event' AND is_pinned = 1 AND event_id IS NULL AND title LIKE 'New event: %'")->fetchAll() as $a)
            if (preg_match('/^\w{3}, (\d{2} \w{3} \d{4})/', $a['content'], $m) && strtotime($m[1] . ' 23:59:59') < time())
                $pdo->prepare('UPDATE announcements SET is_pinned = 0 WHERE id = ?')->execute([$a['id']]);
        unpinPastEventPosts();
    },
];
