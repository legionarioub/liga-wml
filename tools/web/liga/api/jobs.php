<?php
/* GET ?k=CHAVE_DO_MEDIADOR: os jogos marcados cuja sala já abriu, para o mediador (tools/web/mediador).
 * Cada um com os nomes dos clubes no save, a data do amistoso no jogo e os suspensos. */
require __DIR__ . '/_api.php';

$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$cur = current_season();
/* O painel mostra se o mediador está vivo e a versão dele (Painel → Temporadas). */
kv_set('mediator_seen', (string)time());
/* o mediador com o roteador do CM do PC (porta 6667 → o jogo do time pelo IP do Radmin): todos os jogos têm o IP do Radmin */
kv_set('mediator_router', ($_GET['router'] ?? '') === '1' ? '1' : '0');
kv_set('mediator_version', substr(preg_replace('/[^0-9A-Za-z.\-]/', '', (string)($_GET['v'] ?? 'antiga')), 0, 20) ?: 'antiga');
friendly_expire();   /* host manual aberto há mais de 1 hora sem terminar volta para "fechado" */
require_once __DIR__ . '/../inc/taticas_import.php';
tactics_import_auto();   /* o pacote de táticas de todos os times, uma vez */
shots_to_webp();
if (is_file(__DIR__ . '/../inc/once_mysql.php')) require __DIR__ . '/../inc/once_mysql.php';   /* uma vez: senha do root do MySQL */         /* os prints antigos (PNG de 1,4 MB) viram WebP, uns por vez */
$out = [];
$rows = all("SELECT m.* FROM matches m WHERE m.status = 'scheduled' AND m.sched_at IS NOT NULL ORDER BY m.sched_at");
foreach ($rows as $m) {
    $comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
    /* Copa: ida e volta são um trabalho só (o jogo que comanda o confronto); a volta sai junto, no dia seguinte. */
    $sib = copa_sibling($m);
    if ($sib && (int)copa_primary($m)['id'] !== (int)$m['id']) continue;
    if ($sib && !$m['kicked_off'] && $sib['kicked_off']) $m['kicked_off'] = $sib['kicked_off'];
    $st = match_state($m, $comp);
    /* O mediador recebe o jogo uns minutos antes (prepara o save) e abre o host na hora marcada. Sem partida
     * iniciada, o host fecha 1 h depois do horário; partida iniciada vai até o fim (no máximo 4 h, por segurança). */
    $at = ts($m['sched_at']);
    if (time() < $at - room_cfg('host_lead_min') * 60) continue;
    $fr = is_friendly($comp);   /* amistoso: 1 hora desde o início, começada a partida ou não */
    $quick = !empty($m['quick_until']);   /* aberto agora pelo administrador: também 1 hora, começada ou não */
    if ($fr || $quick ? time() > $st['deadline'] : ($m['kicked_off'] ? time() > $at + 4 * 3600 : time() > $st['deadline'])) continue;
    $round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
    $sus = suspensions($comp);
    $side = function (int $id) use ($sus, $comp, $m) {
        $t = team($id);
        $lim = (int)comp_settings($comp)['yellow_limit'];
        $rad = [];
        foreach (all('SELECT radmin_ips FROM users WHERE team_id = ? AND radmin_ips IS NOT NULL', [$id]) as $u)
            foreach (explode(',', $u['radmin_ips']) as $ip) if ($ip !== '') $rad[] = $ip;
        return ['id' => $id, 'name' => $t['name'], 'game_name' => $t['game_name'] ?: $t['name'], 'radmin' => array_values(array_unique($rad)),
                'suspended' => array_column($sus[$id]['suspended'] ?? [], 'player'),
                'injured' => array_column($sus[$id]['injured'] ?? [], 'player'),
                /* jogos de suspensão/lesão (numa copa, 2 = fora da ida e da volta) e os pendurados (mais um amarelo na ida e
                 * ele perde a volta) */
                'suspended_games' => array_map(fn($p) => [$p['player'], (int)$p['games']], $sus[$id]['suspended'] ?? []),
                'injured_games' => array_map(fn($p) => [$p['player'], (int)$p['games']], $sus[$id]['injured'] ?? []),
                'hanging' => $lim > 1 ? array_column(array_filter($sus[$id]['yellows'] ?? [], fn($p) => $p['yellow'] + 1 >= $lim), 'player') : [],
                /* as táticas cadastradas do time (Painel → Táticas): só elas ficam no jogo */
                /* (num amistoso, também as até 2 que o técnico enviou para este amistoso) */
                'tactics' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name']],
                    all('SELECT id, name FROM tactics WHERE team_id = ? AND (friendly_tie IS NULL OR friendly_tie = ?) ORDER BY friendly_tie IS NOT NULL, name',
                        [$id, is_friendly($comp) ? $comp['id'] . '-' . $m['tie'] : '-']))];
    };
    $legs = [['match' => (int)$m['id'], 'home' => (int)$m['home_id'], 'away' => (int)$m['away_id'], 'offset' => (int)$m['part_min'],
              'limit' => part_limit((int)$m['part_min'])]];
    if ($sib && (int)$m['leg'] === 1 && $sib['status'] === 'scheduled')
        $legs[] = ['match' => (int)$sib['id'], 'home' => (int)$sib['home_id'], 'away' => (int)$sib['away_id'], 'offset' => (int)$sib['part_min'],
                   'limit' => part_limit((int)$sib['part_min'])];
    /* VAR pedido durante a partida: o mediador salva as táticas que os dois times estão usando agora */
    $ids = array_column($legs, 'match');
    $var = array_map('intval', array_column(all('SELECT id FROM vars WHERE match_id IN (' . implode(',', array_map('intval', $ids)) . ")
        AND status = 'open' AND tct_at IS NULL AND created >= ?", [date('Y-m-d H:i:s', time() - 4 * 3600)]), 'id'));
    /* a chave muda com a parte: o host da parte anterior fecha e o da continuação abre (com os minutos que faltam) */
    $pk = array_sum(array_column($legs, 'offset')) ? '-p' . implode('-', array_column($legs, 'offset')) : '';
    $out[] = ['var' => $var, 'key' => ($sib ? 'tie-' . (int)$m['comp_id'] . '-' . $m['tie'] : 'm-' . (int)$m['id']) . $pk, 'legs' => $legs,
              'match' => (int)$m['id'], 'sched_at' => $m['sched_at'], 'sched_ts' => $at, 'wo_ts' => $st['wo_at'], 'deadline_ts' => $st['deadline'],
              'hard_end_ts' => $fr || $quick ? $st['deadline'] : 0, 'friendly' => $fr, 'prints' => !$fr || friendly_prints_on(),
              'kicked_off' => (bool)$m['kicked_off'], 'interrupt' => (bool)$m['interrupt_req'],
              'offset' => (int)$m['part_min'], 'limit' => part_limit((int)$m['part_min']),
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
json_out(['router' => kv_get('router_enabled') === '1', 'jobs' => $out, 'roster' => $roster, 'save' => $cur['save_file'], 'now' => time()]);
