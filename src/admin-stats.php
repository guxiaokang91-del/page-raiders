<?php
declare(strict_types=1);

function admin_stats(PDO $db, string $search='', int $page=1): array {
    $now = microtime(true);
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Shanghai'));
    $startToday = $today->getTimestamp();
    $startWeek = $today->modify('-6 days')->getTimestamp();
    $db->exec('BEGIN');
    try {
        $stats = array_map('intval', $db->query('SELECT COUNT(*) AS accountsTotal,
            COALESCE(SUM(coins),0) AS coinsTotal, COALESCE(SUM(points),0) AS pointsTotal
            FROM accounts')->fetch(PDO::FETCH_ASSOC));
        $queries = [
            'activeToday'=>'SELECT COUNT(*) FROM account_activity WHERE last_seen>=?',
            'ordersToday'=>'SELECT COUNT(*) FROM market_orders WHERE created>=?',
        ];
        foreach ($queries as $key=>$sql) {
            $statement = $db->prepare($sql);
            $statement->execute([$startToday]);
            $stats[$key] = (int)$statement->fetchColumn();
        }
        $statement = $db->prepare('SELECT created FROM accounts WHERE created>=?');
        $statement->execute([$startWeek]);
        $registrations = [];
        for ($offset=6; $offset>=0; $offset--) $registrations[$today->modify("-{$offset} days")->format('Y-m-d')] = 0;
        foreach ($statement as $row) {
            $day = (new DateTimeImmutable('@'.(int)$row['created']))->setTimezone($today->getTimezone())->format('Y-m-d');
            if (isset($registrations[$day])) $registrations[$day]++;
        }
        $stats['newToday'] = $registrations[$today->format('Y-m-d')];
        $stats['registrations'] = [];
        foreach ($registrations as $date=>$count) $stats['registrations'][] = ['date'=>$date,'count'=>$count];

        $statement = $db->prepare('SELECT state FROM rooms WHERE updated>=?');
        $statement->execute([$now-20]);
        $online = [];
        $stats += ['onlineGuestPlayers'=>0,'onlinePlayers'=>0,'activeRooms'=>0];
        foreach ($statement as $row) {
            $state = json_decode($row['state'], true);
            $activeRoom = false;
            foreach ($state['players'] ?? [] as $player) {
                if (($player['last'] ?? 0) <= $now-20) continue;
                $activeRoom = true;
                $stats['onlinePlayers']++;
                if (isset($player['userId'])) $online[$player['userId']] = true;
                else $stats['onlineGuestPlayers']++;
            }
            if ($activeRoom) $stats['activeRooms']++;
        }
        $stats['onlineAccounts'] = count($online);

        $filter = mb_strtolower(mb_substr(trim($search),0,30),'UTF-8');
        $statement = $db->prepare('SELECT COUNT(*) FROM accounts WHERE instr(name_key,?)>0');
        $statement->execute([$filter]);
        $matching = (int)$statement->fetchColumn();
        $pages = max(1,(int)ceil($matching/20));
        $page = min($pages,max(1,$page));
        $statement = $db->prepare('SELECT a.id,a.name,a.coins,a.points,a.created,
            s.last_login,s.last_seen FROM accounts a LEFT JOIN account_activity s ON s.account_id=a.id
            WHERE instr(a.name_key,?)>0 ORDER BY a.created DESC,a.id DESC LIMIT 20 OFFSET ?');
        $statement->bindValue(1,$filter);
        $statement->bindValue(2,20*($page-1),PDO::PARAM_INT);
        $statement->execute();
        $accounts = [];
        foreach ($statement as $row) {
            $accounts[] = [
                'name'=>$row['name'], 'coins'=>(int)$row['coins'], 'points'=>(int)$row['points'],
                'created'=>(int)$row['created'],
                'lastLogin'=>$row['last_login']===null?null:(int)$row['last_login'],
                'lastSeen'=>$row['last_seen']===null?null:(int)$row['last_seen'],
                'online'=>isset($online[$row['id']]),
            ];
        }
        $channels = admin_channel_stats($db);
        $db->exec('COMMIT');
        return $stats + ['accounts'=>$accounts,'matching'=>$matching,'page'=>$page,'pages'=>$pages,'channels'=>$channels];
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
