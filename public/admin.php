<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/game.php';
require_once dirname(__DIR__) . '/src/admin-stats.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; img-src \'self\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');
header('X-Content-Type-Options: nosniff');
// Same-origin form submissions must preserve their Origin in Chromium.
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');

function admin_html(string|int $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_url(string $section = 'overview', array $parameters = []): string
{
    return 'admin.php' . ($section === 'overview' && !$parameters
        ? ''
        : '?' . http_build_query(['section' => $section] + $parameters, '', '&', PHP_QUERY_RFC3986));
}

function admin_redirect(string $section = 'overview'): never
{
    session_write_close();
    header('Location: ' . admin_url($section), true, 303);
    exit;
}

function admin_credential_hash(): ?string
{
    $path = data_dir() . '/admin-password.hash';
    if (!is_file($path) || is_link($path)) {
        return null;
    }
    $contents = @file_get_contents($path, false, null, 0, 512);
    $hash = is_string($contents) ? trim($contents) : '';
    return password_get_info($hash)['algo'] ? $hash : null;
}

function admin_open_session(bool $secure): void
{
    $directory = data_dir() . '/admin-sessions';
    if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))
        || is_link($directory) || !is_writable($directory)) {
        fail('管理员会话目录不可写。', 503);
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $cookiePath = str_starts_with($script, '/') && str_ends_with($script, '/admin.php')
        && !preg_match('/[\x00-\x20;,]/', $script) ? $script : '/admin.php';
    session_name('RAIDERSADMIN');
    session_cache_limiter('');
    if (!@session_start([
        'save_path' => $directory,
        'use_strict_mode' => true,
        'use_only_cookies' => true,
        'gc_maxlifetime' => 36000,
        'cookie_lifetime' => 0,
        'cookie_path' => $cookiePath,
        'cookie_secure' => $secure,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
    ])) {
        fail('暂时无法开启管理员会话。', 503);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function admin_check_post(bool $secure): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $own = ($secure ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
    $csrf = $_POST['csrf'] ?? null;
    if (($origin !== '' && strcasecmp($origin, $own) !== 0)
        || !is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
        fail('表单校验失败，请刷新页面后重试。', 403);
    }
}

function admin_int(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/^[0-9]{1,10}$/D', $value)) {
        return null;
    }
    $number = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT);
    return is_int($number) ? $number : null;
}

function admin_parse_tuning(array $shape, mixed $data): array
{
    if (!is_array($data)) {
        fail('请填写所有数值。');
    }
    $values = [];
    foreach ($shape as $key => $item) {
        if (is_array($item)) {
            $values[$key] = admin_parse_tuning($item, $data[$key] ?? null);
            continue;
        }
        $number = admin_int($data[$key] ?? null);
        if ($number === null) {
            fail('数值必须为非负整数。');
        }
        $values[$key] = $number;
    }
    return $values;
}

function admin_datetime(int|float|null $time): string
{
    if ($time === null || $time <= 0) {
        return '—';
    }
    return (new DateTimeImmutable('@' . (int) $time))
        ->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i');
}

function admin_number(string $name, int $value, string $label, int $minimum = 0, ?int $maximum = null): void
{
    ?>
    <input type="number" inputmode="numeric" step="1" required
        name="<?= admin_html($name) ?>" aria-label="<?= admin_html($label) ?>"
        value="<?= $value ?>" min="<?= $minimum ?>"<?= $maximum !== null ? ' max="' . $maximum . '"' : '' ?>>
    <?php
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestedSection = $_GET['section'] ?? '';
$section = in_array($requestedSection, ['overview', 'accounts', 'settings'], true) ? $requestedSection : 'overview';
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
$local = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$status = 200;
$error = '';
$notice = '';
$enabled = false;
$authenticated = false;
$stats = null;
$config = null;
$form = null;
$query = trim(cut(is_string($_GET['q'] ?? null) ? $_GET['q'] : '', 60));
$page = max(1, admin_int($_GET['page'] ?? null) ?? 1);

try {
    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        fail('此页仅支持 GET 和 POST。', 405);
    }
    if (!$secure && !$local) {
        fail('请使用 HTTPS 访问管理后台。', 403);
    }
    $passwordHash = admin_credential_hash();
    if ($passwordHash === null) {
        fail('管理后台尚未启用，请在服务器上设置管理员口令。', 503);
    }

    admin_open_session($secure);
    $enabled = true;
    $now = time();
    $credentialId = hash('sha256', $passwordHash);
    $authenticated = ($_SESSION['credential'] ?? null) === $credentialId
        && ($_SESSION['signedInAt'] ?? 0) > $now - 36000
        && ($_SESSION['lastSeenAt'] ?? 0) > $now - 1800;
    if ($authenticated) {
        $_SESSION['lastSeenAt'] = $now;
    } else {
        unset($_SESSION['credential'], $_SESSION['signedInAt'], $_SESSION['lastSeenAt'], $_SESSION['notice']);
    }

    if ($method === 'POST') {
        admin_check_post($secure);
        $action = $_POST['action'] ?? '';
        if ($action === 'login') {
            if ($authenticated) {
                admin_redirect();
            }
            $db = store();
            rate($db, 'admin-login', 8, []);
            $password = $_POST['password'] ?? null;
            if (!is_string($password) || $password === '' || strlen($password) > 1024 || !password_verify($password, $passwordHash)) {
                fail('管理员口令不正确。', 401);
            }
            if (!session_regenerate_id(true)) {
                fail('暂时无法建立管理员会话。', 503);
            }
            $_SESSION = [
                'credential' => $credentialId,
                'signedInAt' => $now,
                'lastSeenAt' => $now,
                'csrf' => bin2hex(random_bytes(32)),
            ];
            admin_redirect();
        }
        if (!$authenticated) {
            fail('请先登录后台。', 401);
        }
        if ($action === 'logout') {
            $_SESSION = [];
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => $now - 3600,
                'path' => $cookie['path'],
                'secure' => $cookie['secure'],
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_destroy();
            header('Location: ' . admin_url(), true, 303);
            exit;
        }
        if ($action !== 'save' && $action !== 'reset') {
            fail('无法识别管理操作。');
        }
        $section = 'settings';
        $revision = admin_int($_POST['revision'] ?? null);
        if ($revision === null) {
            fail('配置版本无效，请刷新页面后重试。');
        }
        $defaults = tuning_defaults();
        $form = $action === 'reset' ? $defaults : admin_parse_tuning($defaults, $_POST['tuning'] ?? null);
        tuning_save(store(), $form, $revision);
        $_SESSION['notice'] = $action === 'reset' ? '已恢复默认数值。' : '游戏配置已保存。';
        admin_redirect('settings');
    }

    if ($authenticated) {
        $notice = $_SESSION['notice'] ?? '';
        unset($_SESSION['notice']);
    }
} catch (GameError $e) {
    $status = $e->getCode();
    $error = $e->getMessage();
} catch (Throwable $e) {
    $status = 503;
    $error = '管理后台暂时不可用，请稍后重试。';
}

$csrf = $enabled ? $_SESSION['csrf'] : '';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($authenticated) {
    try {
        $db = store();
        if ($section === 'settings') {
            $config = tuning_current($db);
            if ($form === null || $status === 409) {
                $form = $config;
            }
        } else {
            $stats = admin_stats($db, $section === 'accounts' ? $query : '', $page);
        }
    } catch (Throwable $e) {
        $status = 503;
        $error = '暂时无法读取管理数据，请稍后重试。';
    }
}

http_response_code($status);
$sections = ['overview' => '运营总览', 'accounts' => '用户统计', 'settings' => '游戏数值'];
$pageTitle = $authenticated ? $sections[$section] : '管理员登录';
$assetVersion = substr((string) hash_file('sha256', __DIR__ . '/assets/admin.css'), 0, 12);
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= admin_html($pageTitle) ?> · 网页突击队管理台</title>
    <link rel="icon" href="assets/icon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="assets/admin.css?v=<?= $assetVersion ?>">
</head>
<body>
    <header class="admin-header">
        <div class="shell header-content">
            <a class="brand" href="admin.php">
                <img src="assets/icon.svg" width="35" height="35" alt="">
                <span>网页突击队<span class="brand-divider"> / </span><span class="brand-area">管理台</span></span>
            </a>
            <?php if ($authenticated): ?>
            <div class="header-actions">
                <a href="./">返回游戏</a>
                <form method="post" action="admin.php">
                    <input type="hidden" name="action" value="logout">
                    <input type="hidden" name="csrf" value="<?= admin_html($csrf) ?>">
                    <button class="quiet" type="submit">退出后台</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </header>

    <?php if (!$authenticated): ?>
    <main class="shell sign-in">
        <section class="panel">
            <h1>管理员登录</h1>
            <?php if ($error !== ''): ?><p class="message error" role="alert"><?= admin_html($error) ?></p><?php endif; ?>
            <?php if ($enabled): ?>
            <form class="login-form" method="post" action="admin.php">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf" value="<?= admin_html($csrf) ?>">
                <label>管理员口令
                    <input type="password" name="password" autocomplete="current-password" required autofocus>
                </label>
                <button class="primary" type="submit">登录后台</button>
            </form>
            <?php endif; ?>
            <a class="back-link" href="./">返回游戏</a>
        </section>
    </main>
    <?php else: ?>
    <main class="shell dashboard">
        <nav class="admin-nav" aria-label="后台栏目">
            <?php foreach ($sections as $key => $label): ?>
            <a href="<?= admin_html(admin_url($key)) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= admin_html($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-heading">
            <h1><?= admin_html($pageTitle) ?></h1>
            <?php if ($section === 'settings' && $config !== null): ?>
            <span class="revision">当前配置版本 <?= (int) $config['revision'] ?></span>
            <?php elseif ($stats !== null): ?>
            <span class="meta">北京时间 <?= admin_html(admin_datetime(time())) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($notice !== ''): ?><p class="message saved" role="status"><?= admin_html($notice) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="message error" role="alert"><?= admin_html($error) ?></p><?php endif; ?>

        <?php if ($section === 'overview' && $stats !== null): ?>
        <dl class="metrics">
            <?php
            $metrics = [
                'accountsTotal' => ['注册用户', '已注册的游戏账号'],
                'newToday' => ['今日新增', '今天完成注册的账号'],
                'activeToday' => ['今日活跃', '今天有活动的注册账号'],
                'onlinePlayers' => ['当前在线玩家', '含游客，按近 20 秒活动判定'],
                'onlineAccounts' => ['在线账号', '近 20 秒活跃的注册账号'],
                'onlineGuestPlayers' => ['在线游客', '近 20 秒活跃的游客角色'],
                'activeRooms' => ['活跃房间', '当前有在线玩家的房间'],
                'ordersToday' => ['今日商城交易', '今日完成的购买与出售'],
                'coinsTotal' => ['全站金币余额', '注册账号当前金币总和'],
                'pointsTotal' => ['全站累计积分', '注册账号当前积分总和'],
            ];
            foreach ($metrics as $key => [$label, $note]):
            ?>
            <div class="panel metric" data-metric="<?= admin_html($key) ?>">
                <dt><?= admin_html($label) ?></dt>
                <dd><?= number_format($stats[$key]) ?></dd>
                <dd class="metric-note"><?= admin_html($note) ?></dd>
            </div>
            <?php endforeach; ?>
        </dl>
        <section class="panel registrations">
            <h2>近 7 日注册</h2>
            <?php $highest = max(1, ...array_column($stats['registrations'], 'count')); ?>
            <ul>
            <?php foreach ($stats['registrations'] as $day): ?>
                <li>
                    <time datetime="<?= admin_html($day['date']) ?>"><?= admin_html(substr($day['date'], 5)) ?></time>
                    <meter min="0" max="<?= $highest ?>" value="<?= (int) $day['count'] ?>" aria-label="<?= admin_html($day['date']) ?> 新注册用户"></meter>
                    <span><?= number_format($day['count']) ?></span>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>
        <section class="panel people">
            <div class="section-heading">
                <h2>近 7 日渠道与转化</h2>
                <span class="meta">支持 ?utm_source=douyin|xhs|bili|app_splash|movie_site|room_invite</span>
            </div>
            <?php if (empty($stats['channels'])): ?>
                <p class="empty">近 7 日暂无渠道事件记录。使用带 <code>?utm_source=...</code> 或 <code>?scene=work</code> 的链接推广后，此处会自动汇总到达、开火、分享与注册转化。</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>渠道来源</th>
                                <th>今日到达</th>
                                <th>7日到达</th>
                                <th>7日首枪</th>
                                <th>7日预设靶场</th>
                                <th>7日战报/邀请</th>
                                <th>7日注册</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($stats['channels'] as $ch): ?>
                            <tr>
                                <td><strong><?= admin_html($ch['source']) ?></strong></td>
                                <td><?= number_format($ch['visitsToday']) ?></td>
                                <td><?= number_format($ch['visits7d']) ?></td>
                                <td><?= number_format($ch['shots7d']) ?></td>
                                <td><?= number_format($ch['presets7d']) ?></td>
                                <td><?= number_format($ch['shares7d'] + $ch['invites7d']) ?></td>
                                <td><?= number_format($ch['registers7d']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if (($section === 'overview' || $section === 'accounts') && $stats !== null): ?>
        <section class="panel people">
            <?php if ($section === 'overview'): ?>
                <div class="section-heading">
                    <h2>最近注册用户</h2>
                    <a href="<?= admin_html(admin_url('accounts')) ?>">查看全部</a>
                </div>
            <?php else: ?>
                <form class="search" method="get" action="admin.php">
                    <input type="hidden" name="section" value="accounts">
                    <label for="user-search">搜索账号</label>
                    <input id="user-search" type="search" name="q" value="<?= admin_html($query) ?>" placeholder="输入账号名称" maxlength="60">
                    <button class="primary" type="submit">搜索</button>
                    <?php if ($query !== ''): ?><a href="<?= admin_html(admin_url('accounts')) ?>">清除搜索</a><?php endif; ?>
                </form>
                <p class="meta">共 <?= number_format($stats['matching']) ?> 位用户。注册、登录和活动时间均为北京时间。</p>
            <?php endif; ?>

            <?php $accounts = $section === 'overview' ? array_slice($stats['accounts'], 0, 5) : $stats['accounts']; ?>
            <?php if (!$accounts): ?>
            <p class="empty"><?= $query === '' ? '暂无注册用户。' : '没有匹配的账号。' ?></p>
            <?php else: ?>
            <table class="admin-table users">
                <thead><tr><th scope="col">账号</th><th scope="col">状态</th><th scope="col">金币</th><th scope="col">积分</th><th scope="col">注册时间</th><th scope="col">最近登录</th><th scope="col">最近活动</th></tr></thead>
                <tbody>
                <?php foreach ($accounts as $account): ?>
                    <tr>
                        <th scope="row"><?= admin_html($account['name']) ?></th>
                        <td class="<?= $account['online'] ? 'online' : 'muted' ?>" data-label="状态"><?= $account['online'] ? '在线' : '离线' ?></td>
                        <td data-label="金币"><?= number_format($account['coins']) ?></td>
                        <td data-label="积分"><?= number_format($account['points']) ?></td>
                        <td data-label="注册时间"><?= admin_html(admin_datetime($account['created'])) ?></td>
                        <td data-label="最近登录"><?= admin_html(admin_datetime($account['lastLogin'])) ?></td>
                        <td data-label="最近活动"><?= admin_html(admin_datetime($account['lastSeen'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            <?php if ($section === 'accounts' && $stats['pages'] > 1): ?>
            <nav class="pagination" aria-label="用户列表分页">
                <?php if ($stats['page'] > 1): ?><a href="<?= admin_html(admin_url('accounts', ['q' => $query, 'page' => $stats['page'] - 1])) ?>">上一页</a><?php endif; ?>
                <span>第 <?= (int) $stats['page'] ?> / <?= (int) $stats['pages'] ?> 页</span>
                <?php if ($stats['page'] < $stats['pages']): ?><a href="<?= admin_html(admin_url('accounts', ['q' => $query, 'page' => $stats['page'] + 1])) ?>">下一页</a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($section === 'settings' && $config !== null && $form !== null): ?>
        <form class="tuning-form" method="post" action="<?= admin_html(admin_url('settings')) ?>">
            <input type="hidden" name="csrf" value="<?= admin_html($csrf) ?>">
            <input type="hidden" name="revision" value="<?= (int) $config['revision'] ?>">
            <section class="panel">
                <h2>开局与计分</h2>
                <div class="setting-pair">
                    <label>新角色赠送手枪弹（发）
                        <?php admin_number('tuning[starterPistolAmmo]', $form['starterPistolAmmo'], '新角色赠送手枪弹（发）', 0, 1000); ?>
                    </label>
                    <label>破坏一个目标获得积分
                        <?php admin_number('tuning[pointsPerTarget]', $form['pointsPerTarget'], '破坏一个目标获得积分', 0, 1000); ?>
                    </label>
                </div>
                <p class="meta">赠送弹药按创建角色时的配置发放。计分与新掉落使用保存后的配置。</p>
            </section>

            <section class="panel">
                <h2>掉落配置</h2>
                <p class="meta">每个目标最多掉落一项。权重的单位为千分之一，所有权重之和不得超过 1000。剩余概率为不掉落，权重为 0 可停用该项。</p>
                <p class="loot-total">已保存总掉落率 <strong><?= number_format(array_sum(array_column($config['loot'], 'weight')) / 10, 1) ?>%</strong></p>
                <table class="admin-table tuning-table">
                    <thead><tr><th scope="col">掉落物</th><th scope="col">权重（‰）</th><th scope="col">每次掉落数量</th></tr></thead>
                    <tbody>
                    <?php foreach (tuning_loot_defaults() as $id => $drop): ?>
                    <tr>
                        <th scope="row"><?= admin_html($drop['label']) ?></th>
                        <td data-label="权重（‰）"><?php admin_number("tuning[loot][$id][weight]", $form['loot'][$id]['weight'], $drop['label'] . '权重', 0, 1000); ?></td>
                        <td data-label="每次掉落数量"><?php admin_number("tuning[loot][$id][amount]", $form['loot'][$id]['amount'], $drop['label'] . '每次掉落数量', 1, 1000); ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>

            <section class="panel">
                <h2>商城配置</h2>
                <p class="meta">按件或按发计价。默认数量用于填入商城表单，玩家可以自行调整。卖价不得高于买价。</p>
                <table class="admin-table tuning-table">
                    <thead><tr><th scope="col">商品</th><th scope="col">买价（金币）</th><th scope="col">卖价（金币）</th><th scope="col">默认数量</th></tr></thead>
                    <tbody>
                    <?php foreach (MARKET as $id => $item): ?>
                    <tr>
                        <th scope="row"><?= admin_html($item['name']) ?></th>
                        <td data-label="买价（金币）"><?php admin_number("tuning[market][$id][buy]", $form['market'][$id]['buy'], $item['name'] . '买价', 1, 1000000); ?></td>
                        <td data-label="卖价（金币）"><?php admin_number("tuning[market][$id][sell]", $form['market'][$id]['sell'], $item['name'] . '卖价', 0, 1000000); ?></td>
                        <td data-label="默认数量"><?php admin_number("tuning[market][$id][pack]", $form['market'][$id]['pack'], $item['name'] . '默认数量', 1, 1000); ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
            <div class="save-actions">
                <button class="primary" type="submit" name="action" value="save">保存并发布</button>
                <button class="quiet" type="submit" name="action" value="reset" formnovalidate>恢复默认数值</button>
            </div>
        </form>
        <?php endif; ?>
    </main>
    <?php endif; ?>
</body>
</html>
