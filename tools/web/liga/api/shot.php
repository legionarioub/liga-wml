<?php
/* POST multipart m, label, file: um print da partida (PNG/JPEG/WebP). Mediador ou técnico do jogo. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
$m = api_match();
if (!$c['host'] && !caller_team($c, $m)) json_out(['error' => 'Você não é técnico deste jogo.'], 403);
$fr = is_friendly(one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]));   /* amistoso já entra aprovado */
if ($fr && !friendly_prints_on()) json_out(['ok' => true, 'skipped' => 'prints dos amistosos desligados']);
if ($fr ? !in_array($m['status'], ['scheduled', 'preliminary', 'approved'], true) : (!in_array($m['status'], ['scheduled', 'preliminary', 'wo'], true) || $m['approved_at'])) json_out(['error' => 'Jogo fechado para prints.'], 409);
$f = $_FILES['file']['tmp_name'] ?? '';
if (!$f) json_out(['error' => 'Envie o arquivo em "file".'], 400);
if ((int)val('SELECT COUNT(*) FROM shots WHERE match_id = ?', [$m['id']]) >= 40) json_out(['error' => 'Limite de prints.'], 409);
try {
    $url = save_shot((int)$m['id'], $f, (string)(api_param('label') ?? 'print'));
} catch (RuntimeException $e) {
    json_out(['error' => $e->getMessage()], 400);
}
json_out(['ok' => true, 'url' => $url]);
