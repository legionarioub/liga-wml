<?php
/* O link antigo da sala pública: agora a página do jogo é o link público (assistir ao vivo), e para jogar cada técnico
 * entra com o login dele. */
require __DIR__ . '/inc/layout.php';
$key = preg_replace('/[^0-9a-f]/', '', (string)($_GET['k'] ?? ''));
$m = strlen($key) === 32 ? one('SELECT id FROM matches WHERE quick_key = ? ORDER BY leg LIMIT 1', [$key]) : null;
redirect($m ? 'jogo.php?id=' . (int)$m['id'] : 'jogos.php');
