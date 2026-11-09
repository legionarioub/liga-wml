<?php
/* GET ?m=ID&t=CHAVE (ou k=CHAVE_DO_MEDIADOR): tudo que o cliente precisa para montar a partida. */
require __DIR__ . '/_api.php';

$c = api_caller();
$m = api_match();
$mine = caller_team($c, $m);
if (!$c['host'] && !$mine && !in_array($c['user']['role'] ?? '', ['admin', 'mod'], true)) json_out(['error' => 'Você não é técnico deste jogo.'], 403);
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
$s = comp_settings($comp);
$st = match_state($m, $comp);
$sus = suspensions($comp);
$tm = function (int $id) use ($sus) {
    $t = team($id);
    return ['id' => $id, 'name' => $t['name'], 'game_name' => $t['game_name'] ?: $t['name'], 'short' => $t['short'],
            'suspended' => array_map(fn($p) => ['player' => $p['player'], 'games' => $p['games'], 'why' => $p['why']],
                array_merge($sus[$id]['suspended'] ?? [], $sus[$id]['injured'] ?? []))];
};
json_out([
    'match' => (int)$m['id'], 'competition' => $comp['name'], 'round' => $round['title'], 'num' => $m['num'], 'leg' => (int)$m['leg'],
    'knockout' => $round['stage'] === 'ko', 'status' => $m['status'], 'sched_at' => $m['sched_at'], 'sched_ts' => ts($m['sched_at']),
    'game_date' => $round['game_date'], 'home' => $tm((int)$m['home_id']), 'away' => $tm((int)$m['away_id']),
    'you' => $c['host'] ? 'host' : ($mine == $m['home_id'] ? 'home' : ($mine ? 'away' : 'viewer')),
    'open' => $st['open'], 'opens_ts' => $st['opens_at'], 'wo_ts' => $st['wo_at'], 'mediator_club' => 'ABC', 'mediator_ip' => cfg('mediator_ip'), 'mediator_web' => cfg('mediator_web') ?: '10.66.0.1',
    'rules' => ['no_transfers' => true, 'yellow_limit' => (int)$s['yellow_limit'], 'red_games' => (int)$s['red_games']],
    'shots' => ['Panorama Jogo', 'Estatísticas Jogo', 'Zonas de Ação', 'Relatório Jogo', 'Dados ' . team((int)$m['home_id'])['name'],
                'Classificações Jogadores', 'Últimos Resultados', 'Dados ' . team((int)$m['away_id'])['name'], 'Tática ' . team((int)$m['home_id'])['name'],
                'Tática ' . team((int)$m['away_id'])['name']],
]);
