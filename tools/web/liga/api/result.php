<?php
/* POST (JSON) {m, hg, ag, hp?, ap?, events: [{side: home|away, player, type, minute, info}], report?: {...}}
 * Mediador (k) ou técnico do jogo (t). Vira "resultado preliminar" até a moderação aprovar. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
$in = json_body();
$_GET['m'] = $in['m'] ?? $_GET['m'] ?? null;
$m = api_match();
$mine = caller_team($c, $m);
if (!$c['host'] && !$mine) json_out(['error' => 'Você não é técnico deste jogo.'], 403);
/* O mediador pode reenviar enquanto não foi aprovado; o técnico só envia uma vez, se o jogo está marcado. */
$fr = is_friendly(one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]));   /* amistoso já entra aprovado: o mediador pode reenviar */
$ok = $c['host'] ? in_array($m['status'], ['scheduled', 'preliminary'], true) && !$m['approved_at'] || $fr && $m['status'] === 'approved' : $m['status'] === 'scheduled';
if (!$ok) json_out(['error' => 'Este jogo não aceita resultado agora (' . $m['status'] . ').'], 409);
try {
    save_result($m, $in, $c['host'] ? 'cliente da liga (mediador)' : 'cliente da liga (' . team($mine)['name'] . ')');
    copa_sync((int)$m['id']);   /* uma ida interrompida leva a volta junto para "a marcar" */
} catch (RuntimeException $e) {
    json_out(['error' => $e->getMessage()], 400);
}
json_out(['ok' => true, 'status' => 'preliminary']);
