<?php
/* POST multipart m, side=home|away, file: a tática que o time usou no jogo (salva pelo mediador no pontapé inicial),
 * para a moderação conferir num VAR. Só o mediador.
 * Com var=ID: as táticas em uso na hora do pedido de VAR (m = o jogo que estava rolando, para saber quem é o
 * mandante); sem file e com nomatch=1: a partida não estava em andamento, não deu para pegar. */
require __DIR__ . '/_api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Use POST.'], 405);
$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
$m = api_match();
$side = api_param('side') === 'away' ? 'away' : 'home';
$vid = (int)(api_param('var') ?? 0);
$v = $vid ? one('SELECT * FROM vars WHERE id = ?', [$vid]) : null;
if ($vid && !$v) json_out(['error' => 'VAR não encontrado.'], 404);
if ($v && api_param('nomatch')) {
    upd('vars', ['tct_at' => now()], 'id = ?', [$v['id']]);
    logmsg((int)$v['match_id'], 'VAR: o mediador não pegou as táticas (a partida não estava em andamento)');
    json_out(['ok' => true]);
}
$tmp = $_FILES['file']['tmp_name'] ?? '';
if (!$tmp || filesize($tmp) > 64 * 1024) json_out(['error' => 'Arquivo de tática inválido.'], 400);
$tid = (int)($side === 'home' ? $m['home_id'] : $m['away_id']);
$mid = $v ? (int)$v['match_id'] : (int)$m['id'];
$dir = upload_dir('var', $mid);
if (!is_file(__DIR__ . '/../uploads/var/.htaccess')) file_put_contents(__DIR__ . '/../uploads/var/.htaccess', "Require all denied\n");
$dst = $v ? "$dir/var-{$v['id']}-time$tid.tct" : "$dir/mediador-$side.tct";
if (!move_uploaded_file($tmp, $dst)) json_out(['error' => 'Falha ao salvar.'], 500);
if ($v) {
    $row = ['tct_at' => now()];
    if ((int)$v['target_team'] === $tid || !$v['target_team']) $row['file'] = substr(realpath($dst), strlen(realpath(__DIR__ . '/..')) + 1);
    upd('vars', $row, 'id = ?', [$v['id']]);
    logmsg($mid, 'VAR: o mediador salvou a tática em uso do ' . (team($tid)['name'] ?? $side));
} else logmsg((int)$m['id'], 'Mediador salvou a tática do ' . (team($tid)['name'] ?? $side));
json_out(['ok' => true]);
