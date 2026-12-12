<?php
declare(strict_types=1);
$data = getenv('WEB_BLASTER_DATA_DIR');
if (!$data || !str_contains(str_replace('\\', '/', $data), 'isolation')) {
    throw new RuntimeException('Isolated test directory required');
}
require_once dirname(__DIR__) . '/src/game.php';
require_once dirname(__DIR__) . '/src/admin-stats.php';

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$db = store();
$db->exec('DELETE FROM limits');
$rows = [];
function verify_growth(string $scenario, bool $ok, mixed $actual = null): void
{
    global $rows;
    $rows[] = ['scenario' => $scenario, 'expected' => 'PASS', 'actual' => $actual, 'status' => $ok ? 'PASS' : 'FAIL'];
    echo ($ok ? 'PASS ' : 'FAIL ') . $scenario . PHP_EOL;
}

// 1. Preset scenes
foreach (['work', 'exam', 'ads'] as $preset) {
    $res = handle_action($db, ['action' => 'create', 'url' => 'preset:' . $preset, 'name' => 'Tester']);
    $scene = $res['scene'] ?? [];
    $ok = ($scene['preset'] ?? '') === $preset && count($scene['nodes'] ?? []) > 40 && !empty($res['code']);
    verify_growth("preset scene {$preset} creates playable room", $ok, ['preset' => $scene['preset'] ?? null, 'nodes' => count($scene['nodes'] ?? [])]);
}

// 2. Unknown preset rejected
$rejected = false;
try {
    handle_action($db, ['action' => 'create', 'url' => 'preset:nonexistent']);
} catch (GameError $e) {
    $rejected = true;
}
verify_growth('unknown preset rejected', $rejected);

// 3. Channel analytics tracking & sanitization
$events = [
    ['event' => 'visit', 'source' => 'DouYin!@#', 'campaign' => 'launch', 'content' => 'v1'],
    ['event' => 'shot_first', 'source' => 'douyin'],
    ['event' => 'scene_preset', 'source' => 'douyin'],
    ['event' => 'share_card', 'source' => 'douyin'],
    ['event' => 'invite_copy', 'source' => 'douyin'],
    ['event' => 'register_from_result', 'source' => 'douyin'],
    ['event' => 'visit', 'source' => 'app_splash'],
];
$allTracked = true;
foreach ($events as $ev) {
    $r = handle_action($db, ['action' => 'track'] + $ev);
    if (empty($r['recorded'])) {
        $allTracked = false;
    }
}
verify_growth('channel events tracked and sanitized', $allTracked);

// 4. Invalid event rejected
$invalidEventRejected = false;
try {
    handle_action($db, ['action' => 'track', 'event' => 'evil_event', 'source' => 'xhs']);
} catch (GameError $e) {
    $invalidEventRejected = true;
}
verify_growth('unknown channel event rejected', $invalidEventRejected);

// 5. Admin stats aggregates channel funnel accurately
$stats = admin_stats($db);
$channels = [];
foreach ($stats['channels'] ?? [] as $row) {
    $channels[$row['source']] = $row;
}
$dy = $channels['douyin'] ?? null;
$sp = $channels['app_splash'] ?? null;
verify_growth('admin_stats aggregates douyin funnel', $dy !== null
    && $dy['visitsToday'] === 1
    && $dy['visits7d'] === 1
    && $dy['shots7d'] === 1
    && $dy['presets7d'] === 1
    && $dy['shares7d'] === 1
    && $dy['invites7d'] === 1
    && $dy['registers7d'] === 1, $dy);
verify_growth('admin_stats aggregates app_splash visit', $sp !== null && $sp['visits7d'] === 1, $sp);

// 6. Custom text scene generation
$customRes = handle_action($db, [
    'action' => 'create',
    'name' => 'HostA',
    'public' => false,
    'custom' => ['style' => 'chat', 'title' => '老板周末加急群', 'body' => '收到请回复1'],
]);
$cScene = $customRes['scene'] ?? [];
verify_growth('custom scene creates playable chat target', ($cScene['preset'] ?? '') === 'custom'
    && ($cScene['title'] ?? '') === '老板周末加急群'
    && ($cScene['customSpec']['style'] ?? '') === 'chat'
    && count($cScene['nodes'] ?? []) > 40
    && ($customRes['state']['isPublic'] ?? true) === false);

// 7. Quick join ignores private room and creates a new public room
$db->exec('DELETE FROM limits');
$qjNew = handle_action($db, ['action' => 'quick_join', 'name' => 'SoloPlayer']);
verify_growth('quick_join creates new public room when none available', ($qjNew['matched'] ?? true) === false
    && ($qjNew['state']['isPublic'] ?? false) === true
    && $qjNew['code'] !== $customRes['code']);

// 8. Quick join matches second player into the existing public room
$qjMatch = handle_action($db, ['action' => 'quick_join', 'name' => 'MatePlayer']);
verify_growth('quick_join matches into active public room', ($qjMatch['matched'] ?? false) === true
    && $qjMatch['code'] === $qjNew['code']
    && count($qjMatch['state']['players'] ?? []) === 2);

// 9. Host can toggle visibility, non-host rejected
$visOk = handle_action($db, [
    'action' => 'visibility',
    'code' => $qjNew['code'],
    'id' => $qjNew['id'],
    'token' => $qjNew['token'],
    'public' => false,
]);
verify_growth('host can toggle room visibility to private', ($visOk['state']['isPublic'] ?? true) === false);

$nonHostRejected = false;
try {
    handle_action($db, [
        'action' => 'visibility',
        'code' => $qjNew['code'],
        'id' => $qjMatch['id'],
        'token' => $qjMatch['token'],
        'public' => true,
    ]);
} catch (GameError $e) {
    $nonHostRejected = $e->getCode() === 403;
}
verify_growth('non-host visibility toggle rejected', $nonHostRejected);

// 10. New analytics events accepted
$r1 = handle_action($db, ['action' => 'track', 'event' => 'custom_scene', 'source' => 'xhs']);
$r2 = handle_action($db, ['action' => 'track', 'event' => 'quick_join', 'source' => 'xhs']);
verify_growth('custom_scene and quick_join analytics events tracked', !empty($r1['recorded']) && !empty($r2['recorded']));

$failed = array_filter($rows, static fn (array $r): bool => $r['status'] !== 'PASS');
$reportPath = getenv('RAIDERS_REPORT');
if (is_string($reportPath) && $reportPath !== '') {
    file_put_contents($reportPath, json_encode(['rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
if ($failed) {
    exit(1);
}
