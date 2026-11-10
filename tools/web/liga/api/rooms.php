<?php
/* GET (público): as salas abertas agora, para a página do cliente do jogo mostrar o que digitar em "Juntar-se a Jogo
 * em Rede". [{match, home, away, addr, radmin, phase}] */
require __DIR__ . '/_api.php';

$out = [];
foreach (all("SELECT * FROM matches WHERE status = 'scheduled' AND sched_at IS NOT NULL ORDER BY sched_at") as $m) {
    $comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
    if (copa_sibling($m) && (int)copa_primary($m)['id'] !== (int)$m['id']) continue;
    $st = match_state($m, $comp);
    if (!in_array($st['phase'], ['room', 'live', 'paused'], true)) continue;
    $ra = room_addr($m);
    $out[] = ['match' => (int)$m['id'], 'home' => team((int)$m['home_id'])['name'] ?? '', 'away' => team((int)$m['away_id'])['name'] ?? '',
              'addr' => $ra['web'], 'radmin' => $ra['radmin'], 'phase' => $st['phase']];
}
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
echo json_encode(['rooms' => $out, 'default' => cfg('mediator_web') ?: '10.66.0.1', 'radmin' => (string)cfg('mediator_ip')], JSON_UNESCAPED_UNICODE);
