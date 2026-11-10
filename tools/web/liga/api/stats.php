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
/* Jogo em partes (interrompido por desconexão e remarcado): offset = minutos já jogados antes desta parte. Cada parte
 * fica guardada à parte; a página do jogo mostra uma por uma, com os minutos da súmula (offset + minuto). */
$off = max(0, (int)($in['offset'] ?? 0));
$part = $off + 1;
$old = one('SELECT data FROM match_stats WHERE match_id = ?', [$m['id']]);
$data = $old ? (json_decode($old['data'], true) ?: []) : [];
if (!isset($data['parts'])) $data = ['parts' => $data ? ['0' => $data] : []];   /* formato antigo: uma parte só */
if ($off === 0) $data['parts'] = [];
$data['parts'][(string)$off] = ['teams' => $in['teams'] ?? [], 'lines' => $in['lines'] ?? [], 'to' => (int)($in['to'] ?? 0) ?: null];
ksort($data['parts'], SORT_NUMERIC);
db()->beginTransaction();
q('DELETE FROM match_stats WHERE match_id = ?', [$m['id']]);
if ($off === 0) q('DELETE FROM match_players WHERE match_id = ?', [$m['id']]);
else q('DELETE FROM match_players WHERE match_id = ? AND part = ?', [$m['id'], $part]);
ins('match_stats', ['match_id' => $m['id'], 'created' => now(), 'data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
$n = 0;
foreach ($in['players'] ?? [] as $p) {
    $tid = ($p['side'] ?? '') === 'home' ? (int)$m['home_id'] : (($p['side'] ?? '') === 'away' ? (int)$m['away_id'] : 0);
    if (!$tid || trim((string)($p['name'] ?? '')) === '') continue;
    ins('match_players', ['match_id' => $m['id'], 'team_id' => $tid, 'player' => mb_substr(trim($p['name']), 0, 100), 'part' => $part,
        'rating' => isset($p['rating']) ? (int)$p['rating'] : null, 'goals' => (int)($p['goals'] ?? 0), 'assists' => (int)($p['assists'] ?? 0),
        'yellow' => (int)($p['yellow'] ?? 0), 'red' => (int)($p['red'] ?? 0), 'fouls' => (int)($p['fouls'] ?? 0),
        'data' => json_encode($p, JSON_UNESCAPED_UNICODE)]);
    $n++;
}
db()->commit();
logmsg((int)$m['id'], "Estatísticas da partida recebidas ($n jogadores)");
json_out(['ok' => true, 'players' => $n]);
