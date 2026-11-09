<?php
/* POST multipart m, t, note, file (a tática em uso, salva pelo cliente numa pasta à parte), target=home|away.
 * O técnico que pede VAR; a cópia vai para a moderação e não substitui nenhuma tática aprovada. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
$m = api_match();
$mine = caller_team($c, $m);
if (!$mine && !$c['host']) json_out(['error' => 'Você não é técnico deste jogo.'], 403);
$target = api_param('target');
$tt = $target === 'home' ? (int)$m['home_id'] : ($target === 'away' ? (int)$m['away_id'] : ($mine == $m['home_id'] ? (int)$m['away_id'] : (int)$m['home_id']));
$from = $mine ?: (int)(api_param('team') === 'home' ? $m['home_id'] : $m['away_id']);
try {
    $id = save_var($m, $from, $tt, (string)(api_param('note') ?? ''), $_FILES['file']['tmp_name'] ?? null, $_FILES['file']['name'] ?? null);
} catch (RuntimeException $e) {
    json_out(['error' => $e->getMessage()], 400);
}
json_out(['ok' => true, 'var' => $id]);
