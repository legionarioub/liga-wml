<?php
/* POST (JSON) {m} do mediador: o host deste jogo fechou no meio da partida (o CM ou o próprio mediador caíram). O que
 * foi jogado fica como a primeira parte e o jogo abre de novo com os minutos que faltam (inc/match_actions.php
 * resume_from_live). */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$in = json_body();
$_GET['m'] = $in['m'] ?? null;
$m = api_match();
try {
    json_out(['ok' => true, 'msg' => resume_from_live($m, 'mediador: ' . mb_substr((string)($in['why'] ?? 'o host caiu'), 0, 100))]);
} catch (RuntimeException $e) {
    json_out(['error' => $e->getMessage()], 409);
}
