<?php
/* Para o mediador: GET ?team=ID → as táticas do time [{id, name}]; GET ?id=N → o arquivo .tct. */
require __DIR__ . '/_api.php';

$c = api_caller();
if (!$c['host']) json_out(['error' => 'Só o mediador.'], 403);
if (isset($_GET['id'])) {
    $t = one('SELECT * FROM tactics WHERE id = ?', [(int)$_GET['id']]);
    $f = $t ? __DIR__ . '/../data/tactics/' . $t['file'] : '';
    if (!$t || !is_file($f)) json_out(['error' => 'Tática não encontrada.'], 404);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}
json_out(['tactics' => array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name']],
    all('SELECT id, name FROM tactics WHERE team_id = ? AND friendly_tie IS NULL ORDER BY name', [(int)($_GET['team'] ?? 0)]))]);
