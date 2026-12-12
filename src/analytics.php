<?php
declare(strict_types=1);

const ANALYTICS_EVENTS = [
    'visit',
    'scene_preset',
    'custom_scene',
    'quick_join',
    'shot_first',
    'share_card',
    'invite_copy',
    'register_from_result',
    'register',
];

function analytics_store(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS channel_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        day TEXT NOT NULL,
        source TEXT NOT NULL,
        campaign TEXT NOT NULL,
        content TEXT NOT NULL,
        event TEXT NOT NULL,
        created REAL NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_channel_events_day_source ON channel_events(day, source, event)');
}

function analytics_clean_tag(mixed $value, string $fallback = ''): string
{
    if (!is_string($value)) {
        return $fallback;
    }
    $clean = strtolower(trim($value));
    $clean = preg_replace('/[^a-z0-9_.-]/', '', $clean) ?? '';
    $clean = substr($clean, 0, 40);
    return $clean !== '' ? $clean : $fallback;
}

function record_channel_event(PDO $db, array $input): array
{
    $event = is_string($input['event'] ?? null) ? trim($input['event']) : '';
    if (!in_array($event, ANALYTICS_EVENTS, true)) {
        fail('未知统计事件。');
    }
    $source = analytics_clean_tag($input['source'] ?? null, 'direct');
    $campaign = analytics_clean_tag($input['campaign'] ?? null, '');
    $content = analytics_clean_tag($input['content'] ?? null, '');
    $now = microtime(true);
    $tz = new DateTimeZone('Asia/Shanghai');
    $day = (new DateTimeImmutable('@' . (int) $now))->setTimezone($tz)->format('Y-m-d');
    $cutoff = $now - 90 * 86400;

    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('INSERT INTO channel_events(day, source, campaign, content, event, created) VALUES(?,?,?,?,?,?)')
            ->execute([$day, $source, $campaign, $content, $event, $now]);
        $db->prepare('DELETE FROM channel_events WHERE created < ?')->execute([$cutoff]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return ['recorded' => true];
}

function admin_channel_stats(PDO $db): array
{
    $tz = new DateTimeZone('Asia/Shanghai');
    $today = new DateTimeImmutable('today', $tz);
    $todayStr = $today->format('Y-m-d');
    $weekStartStr = $today->modify('-6 days')->format('Y-m-d');

    $stmt = $db->prepare('SELECT source, event, COUNT(*) AS cnt,
        SUM(CASE WHEN day = ? THEN 1 ELSE 0 END) AS today_cnt
        FROM channel_events WHERE day >= ? GROUP BY source, event');
    $stmt->execute([$todayStr, $weekStartStr]);

    $bySource = [];
    foreach ($stmt as $row) {
        $src = (string) $row['source'];
        if (!isset($bySource[$src])) {
            $bySource[$src] = [
                'source' => $src,
                'visits7d' => 0,
                'visitsToday' => 0,
                'shots7d' => 0,
                'shares7d' => 0,
                'invites7d' => 0,
                'registers7d' => 0,
                'presets7d' => 0,
            ];
        }
        $cnt = (int) $row['cnt'];
        $todayCnt = (int) $row['today_cnt'];
        switch ($row['event']) {
            case 'visit':
                $bySource[$src]['visits7d'] += $cnt;
                $bySource[$src]['visitsToday'] += $todayCnt;
                break;
            case 'shot_first':
                $bySource[$src]['shots7d'] += $cnt;
                break;
            case 'share_card':
                $bySource[$src]['shares7d'] += $cnt;
                break;
            case 'invite_copy':
                $bySource[$src]['invites7d'] += $cnt;
                break;
            case 'register':
            case 'register_from_result':
                $bySource[$src]['registers7d'] += $cnt;
                break;
            case 'scene_preset':
            case 'custom_scene':
            case 'quick_join':
                $bySource[$src]['presets7d'] += $cnt;
                break;
        }
    }
    uasort($bySource, static fn (array $a, array $b): int => ($b['visits7d'] <=> $a['visits7d']) ?: strcmp($a['source'], $b['source']));
    return array_values($bySource);
}
