<?php
/* POST m=ID (+ t=CHAVE ou sessão): "estou na sala". Devolve quem está presente. */
require __DIR__ . '/_api.php';

$c = api_caller();
$m = api_match();
$mine = caller_team($c, $m);
/* O mediador (ABC) informa quem entrou pelo jogo, inclusive quem veio do CM do próprio PC (Radmin VPN): team=home|away. */
if ($c['host']) {
    $side = api_param('team');
    $mine = $side === 'home' ? (int)$m['home_id'] : ($side === 'away' ? (int)$m['away_id'] : 0);
}
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$st = match_state($m, $comp);
if ($mine && $m['status'] === 'scheduled' && $st['open']) {
    $src = $c['host'] ? 'game' : (api_param('src') === 'client' ? 'client' : 'site');
    $p = one('SELECT * FROM presence WHERE match_id = ? AND team_id = ?', [$m['id'], $mine]);
    if ($p) upd('presence', ['seen' => now(), 'user_id' => $c['user']['id'] ?? null, 'src' => in_array($p['src'], ['client', 'game'], true) ? $p['src'] : $src], 'match_id = ? AND team_id = ?', [$m['id'], $mine]);
    else ins('presence', ['match_id' => $m['id'], 'team_id' => $mine, 'user_id' => $c['user']['id'] ?? null, 'first_seen' => now(), 'seen' => now(), 'src' => $src]);
    $st = match_state($m, $comp);
}
$was = api_param('status');
json_out([
    'status' => $m['status'],
    'present' => array_map(fn($t) => team((int)$t)['name'], array_keys($st['present'])),
    'can_wo' => $st['can_wo'],
    'reload' => $was !== null && $was !== $m['status'],
]);
