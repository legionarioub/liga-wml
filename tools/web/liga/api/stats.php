<?php
/* POST (JSON) {m, teams: {home: {...}, away: {...}}, players: [{side, name, ...}], lines: [[minuto, evento, texto]]}
 * do mediador: as estatísticas completas da partida (equipes, jogadores, narração). Substitui as anteriores do jogo. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$in = json_body();
$_GET['m'] = $in['m'] ?? null;
$m = api_match();
if ($m['approved_at']) json_out(['error' => 'Jogo já aprovado.'], 409);
db()->beginTransaction();
q('DELETE FROM match_stats WHERE match_id = ?', [$m['id']]);
q('DELETE FROM match_players WHERE match_id = ?', [$m['id']]);
ins('match_stats', ['match_id' => $m['id'], 'created' => now(),
    'data' => json_encode(['teams' => $in['teams'] ?? [], 'lines' => $in['lines'] ?? []], JSON_UNESCAPED_UNICODE)]);
$n = 0;
foreach ($in['players'] ?? [] as $p) {
    $tid = ($p['side'] ?? '') === 'home' ? (int)$m['home_id'] : (($p['side'] ?? '') === 'away' ? (int)$m['away_id'] : 0);
    if (!$tid || trim((string)($p['name'] ?? '')) === '') continue;
    ins('match_players', ['match_id' => $m['id'], 'team_id' => $tid, 'player' => mb_substr(trim($p['name']), 0, 100),
        'rating' => isset($p['rating']) ? (int)$p['rating'] : null, 'goals' => (int)($p['goals'] ?? 0), 'assists' => (int)($p['assists'] ?? 0),
        'yellow' => (int)($p['yellow'] ?? 0), 'red' => (int)($p['red'] ?? 0), 'fouls' => (int)($p['fouls'] ?? 0),
        'data' => json_encode($p, JSON_UNESCAPED_UNICODE)]);
    $n++;
}
db()->commit();
logmsg((int)$m['id'], "Estatísticas da partida recebidas ($n jogadores)");
json_out(['ok' => true, 'players' => $n]);
