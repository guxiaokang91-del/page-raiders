<?php
declare(strict_types=1);

const DEFAULT_STARTER_PISTOL_AMMO = 50;

function tuning_store(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS game_tuning (
        revision INTEGER PRIMARY KEY,
        payload TEXT NOT NULL,
        saved_at REAL NOT NULL
    )');
}

function tuning_loot_defaults(): array {
    return [
        'weapon:smg'    => ['kind'=>'weapon','weapon'=>'smg','weight'=>45,'amount'=>1,'label'=>'冲锋枪'],
        'weapon:shotgun'=> ['kind'=>'weapon','weapon'=>'shotgun','weight'=>35,'amount'=>1,'label'=>'霰弹枪'],
        'weapon:rocket' => ['kind'=>'weapon','weapon'=>'rocket','weight'=>20,'amount'=>1,'label'=>'火箭筒'],
        'ammo:pistol'   => ['kind'=>'ammo','weapon'=>'pistol','weight'=>75,'amount'=>12,'label'=>'手枪弹'],
        'ammo:smg'      => ['kind'=>'ammo','weapon'=>'smg','weight'=>65,'amount'=>30,'label'=>'冲锋枪弹'],
        'ammo:shotgun'  => ['kind'=>'ammo','weapon'=>'shotgun','weight'=>40,'amount'=>6,'label'=>'霰弹'],
        'ammo:rocket'   => ['kind'=>'ammo','weapon'=>'rocket','weight'=>30,'amount'=>2,'label'=>'火箭弹'],
        'coin:small'    => ['kind'=>'coin','weapon'=>'coin','weight'=>45,'amount'=>5,'label'=>'小份金币'],
        'coin:medium'   => ['kind'=>'coin','weapon'=>'coin','weight'=>25,'amount'=>10,'label'=>'中份金币'],
        'coin:large'    => ['kind'=>'coin','weapon'=>'coin','weight'=>10,'amount'=>20,'label'=>'大份金币'],
    ];
}

function tuning_defaults(): array {
    return [
        'starterPistolAmmo' => DEFAULT_STARTER_PISTOL_AMMO,
        'pointsPerTarget' => 1,
        'loot' => array_map(fn(array $row) => array_intersect_key($row, ['weight'=>true,'amount'=>true]), tuning_loot_defaults()),
        'market' => array_map(fn(array $row) => array_intersect_key($row, ['buy'=>true,'sell'=>true,'pack'=>true]), MARKET),
    ];
}

function tuning_current(PDO $db): array {
    $row = $db->query('SELECT revision,payload FROM game_tuning ORDER BY revision DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['revision'=>0] + tuning_defaults();
    return ['revision'=>(int)$row['revision']] + json_decode($row['payload'], true, 8, JSON_THROW_ON_ERROR);
}

function tuning_number(mixed $value, int $min, int $max, string $label): int {
    if (is_string($value) && strlen($value) <= 8 && preg_match('/^[0-9]+$/D', $value)) $value = (int)$value;
    if (!is_int($value) || $value < $min || $value > $max) {
        fail("{$label}须为 {$min} 到 {$max} 的整数。", 422);
    }
    return $value;
}

function tuning_validate(array $payload): array {
    $settings = [
        'starterPistolAmmo'=>tuning_number($payload['starterPistolAmmo'] ?? null, 0, 1000, '开局手枪弹'),
        'pointsPerTarget'=>tuning_number($payload['pointsPerTarget'] ?? null, 0, 1000, '每个目标的积分'),
        'loot'=>[], 'market'=>[],
    ];
    $sum = 0;
    foreach (tuning_loot_defaults() as $id => $item) {
        $row = $payload['loot'][$id] ?? [];
        $weight = tuning_number($row['weight'] ?? null, 0, 1000, $item['label'].'掉落权重');
        $amount = tuning_number($row['amount'] ?? null, 1, 1000, $item['label'].'掉落数量');
        $settings['loot'][$id] = ['weight'=>$weight, 'amount'=>$amount];
        $sum += $weight;
    }
    if ($sum > 1000) fail('所有掉落权重的合计不能超过 1000。', 422);
    foreach (MARKET as $id => $item) {
        $row = $payload['market'][$id] ?? [];
        $buy = tuning_number($row['buy'] ?? null, 1, 1000000, $item['name'].'买价');
        $sell = tuning_number($row['sell'] ?? null, 0, $buy, $item['name'].'卖价');
        $pack = tuning_number($row['pack'] ?? null, 1, 1000, $item['name'].'默认交易数量');
        $settings['market'][$id] = ['buy'=>$buy,'sell'=>$sell,'pack'=>$pack];
    }
    return $settings;
}

function tuning_save(PDO $db, array $payload, int $expectedRevision): array {
    $validated = tuning_validate($payload);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $current = tuning_current($db);
        if ($expectedRevision !== $current['revision']) fail('配置已被更新，请刷新页面后重新编辑。', 409);
        if ($validated === array_diff_key($current, ['revision'=>true])) {
            $db->exec('COMMIT');
            return $current;
        }
        $revision = $expectedRevision + 1;
        $db->prepare('INSERT INTO game_tuning(revision,payload,saved_at) VALUES(?,?,?)')->execute([
            $revision, json_encode($validated, JSON_THROW_ON_ERROR), microtime(true),
        ]);
        $db->prepare('DELETE FROM game_tuning WHERE revision<=?')->execute([$revision-100]);
        $db->exec('COMMIT');
        return ['revision'=>$revision] + $validated;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function tuning_catalog(array $settings): array {
    $catalog = MARKET;
    foreach ($catalog as $id => &$item) $item = array_replace($item, $settings['market'][$id]);
    unset($item);
    return ['catalog'=>$catalog,'catalogRevision'=>$settings['revision']];
}
