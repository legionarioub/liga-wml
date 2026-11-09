<?php
/* POST multipart m, side=home|away, file: a tática que o time usou no jogo (salva pelo mediador no pontapé inicial),
 * para a moderação conferir num VAR. Só o mediador. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$m = api_match();
$side = api_param('side') === 'away' ? 'away' : 'home';
$tmp = $_FILES['file']['tmp_name'] ?? '';
if (!$tmp || filesize($tmp) > 64 * 1024) json_out(['error' => 'Arquivo de tática inválido.'], 400);
$dir = upload_dir('var', (int)$m['id']);
if (!is_file(__DIR__ . '/../uploads/var/.htaccess')) file_put_contents(__DIR__ . '/../uploads/var/.htaccess', "Require all denied\n");
$dst = "$dir/mediador-$side.tct";
if (!move_uploaded_file($tmp, $dst)) json_out(['error' => 'Falha ao salvar.'], 500);
logmsg((int)$m['id'], 'Mediador salvou a tática do ' . team((int)($side === 'home' ? $m['home_id'] : $m['away_id']))['name']);
json_out(['ok' => true]);
