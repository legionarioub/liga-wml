<?php
/* POST m=ID (+ t=CHAVE ou sessão): "estou na sala". Devolve quem está presente. */
require __DIR__ . '/_api.php';

$c = api_caller();
$m = api_match();
$mine = caller_team($c, $m);
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$st = match_state($m, $comp);
if ($mine && $m['status'] === 'scheduled' && $st['open']) {
    $src = api_param('src') === 'client' ? 'client' : 'site';
    $p = one('SELECT * FROM presence WHERE match_id = ? AND team_id = ?', [$m['id'], $mine]);
    if ($p) upd('presence', ['seen' => now(), 'user_id' => $c['user']['id'], 'src' => $p['src'] === 'client' ? 'client' : $src], 'match_id = ? AND team_id = ?', [$m['id'], $mine]);
    else ins('presence', ['match_id' => $m['id'], 'team_id' => $mine, 'user_id' => $c['user']['id'], 'first_seen' => now(), 'seen' => now(), 'src' => $src]);
    $st = match_state($m, $comp);
}
$was = api_param('status');
json_out([
    'status' => $m['status'],
    'present' => array_map(fn($t) => team((int)$t)['name'], array_keys($st['present'])),
    'can_wo' => $st['can_wo'],
    'reload' => $was !== null && $was !== $m['status'],
]);
