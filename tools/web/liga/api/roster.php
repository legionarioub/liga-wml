<?php
/* POST (JSON) {season, clubs: [{site, game, players: [[nome, posição], ...]}]} do mediador: os elencos do save da
 * temporada, para as páginas dos times. Substitui os elencos da temporada dos times enviados. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$in = json_body();
$season = (int)($in['season'] ?? 0);
if (!val('SELECT id FROM seasons WHERE id = ?', [$season])) json_out(['error' => 'Temporada desconhecida.'], 400);
if (!empty($in['error'])) {                      /* a leitura falhou no mediador: o painel mostra o motivo */
    kv_set('roster_error', date('d/m H:i') . ' — ' . mb_substr((string)$in['error'], 0, 300));
    json_out(['ok' => true]);
}
$done = 0;
db()->beginTransaction();
foreach ($in['clubs'] ?? [] as $club) {
    $tid = (int)($club['team_id'] ?? 0);
    if (!$tid || !team($tid)) continue;
    q('DELETE FROM team_players WHERE season_id = ? AND team_id = ?', [$season, $tid]);
    foreach (array_values($club['players'] ?? []) as $i => $p)
        ins('team_players', ['season_id' => $season, 'team_id' => $tid, 'player' => mb_substr((string)$p[0], 0, 100),
            'position' => mb_substr((string)($p[1] ?? ''), 0, 30), 'ord' => $i]);
    if (!empty($club['game'])) {
        $t = team($tid);
        if (!$t['game_name']) upd('teams', ['game_name' => $club['game']], 'id = ?', [$tid]);
    }
    $done++;
}
db()->commit();
kv_set('roster_request', null);
kv_set('roster_error', null);
json_out(['ok' => true, 'clubs' => $done]);
