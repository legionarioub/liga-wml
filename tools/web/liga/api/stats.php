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
$fr = is_friendly(one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]));   /* amistoso já entra aprovado */
if ($m['approved_at'] && !$fr) json_out(['error' => 'Jogo já aprovado.'], 409);
$n = save_stats($m, $in);
logmsg((int)$m['id'], "Estatísticas da partida recebidas ($n jogadores)");
json_out(['ok' => true, 'players' => $n]);
