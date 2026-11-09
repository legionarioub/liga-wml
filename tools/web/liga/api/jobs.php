<?php
/* GET ?k=CHAVE_DO_MEDIADOR: os jogos marcados cuja sala já abriu, para o mediador (tools/web/mediador).
 * Cada um com os nomes dos clubes no save, a data do amistoso no jogo e os suspensos. */
require __DIR__ . '/_api.php';

$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$cur = current_season();
$out = [];
$rows = all("SELECT m.* FROM matches m WHERE m.status = 'scheduled' AND m.sched_at IS NOT NULL ORDER BY m.sched_at");
foreach ($rows as $m) {
    $comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
    $st = match_state($m, $comp);
    if (!$st['open'] || time() > ts($m['sched_at']) + 4 * 3600) continue;
    $round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
    $sus = suspensions($comp);
    $side = function (int $id) use ($sus) {
        $t = team($id);
        return ['id' => $id, 'name' => $t['name'], 'game_name' => $t['game_name'] ?: $t['name'],
                'suspended' => array_column($sus[$id]['suspended'] ?? [], 'player'),
                'injured' => array_column($sus[$id]['injured'] ?? [], 'player')];
    };
    $out[] = ['match' => (int)$m['id'], 'sched_at' => $m['sched_at'], 'sched_ts' => ts($m['sched_at']), 'wo_ts' => $st['wo_at'],
              'game_date' => $round['game_date'] ?: (cfg('game_date') ?: '28/12/2002'),
              'save' => val('SELECT save_file FROM seasons WHERE id = ?', [(int)$comp['season_id']]),
              'home' => $side((int)$m['home_id']), 'away' => $side((int)$m['away_id'])];
}
/* Pedido de atualizar os elencos (Painel → Temporadas): todos os times das competições da temporada. */
$roster = null;
$rs = kv_get('roster_request');
if ($rs) {
    $season = one('SELECT * FROM seasons WHERE id = ?', [(int)$rs]);
    if ($season) {
        $teams = all('SELECT DISTINCT t.id, t.name, t.game_name FROM teams t JOIN comp_teams ct ON ct.team_id = t.id JOIN comps c ON c.id = ct.comp_id
                      WHERE c.season_id = ? ORDER BY t.name', [$season['id']]);
        $roster = ['season' => (int)$season['id'], 'save' => $season['save_file'],
                   'teams' => array_map(fn($t) => ['id' => (int)$t['id'], 'game_name' => $t['game_name'] ?: $t['name']], $teams)];
    }
}
json_out(['jobs' => $out, 'roster' => $roster, 'save' => $cur['save_file'], 'now' => time()]);
