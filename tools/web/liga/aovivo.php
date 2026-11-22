<?php
/* Assistir ao vivo: a página pública da transmissão de um jogo (inc/aovivo.php), para quem não vai jogar, com login
 * ou sem. Quem vai jogar entra pela sala do jogo (jogo.php#sala, botão "Entrar no jogo"). */
require __DIR__ . '/inc/layout.php';

$m = one('SELECT * FROM matches WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$m) redirect('jogos.php');
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$round = one('SELECT * FROM rounds WHERE id = ?', [$m['round_id']]);
$tb = teams_by_id();
$home = $tb[$m['home_id']];
$away = $tb[$m['away_id']];
$mine = user_side($m) !== null && user_side($m) !== '';
page_head('Ao vivo: ' . $home['name'] . ' x ' . $away['name'], $comp, is_friendly($comp) ? 'host-manual.php' : 'jogos.php');
?>
<p style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
  <a href="jogo.php?id=<?= (int)$m['id'] ?>">‹ Página do jogo</a>
  <span class="muted"><?= h($comp['name']) ?> · <?= h($round['title']) ?></span>
  <?php if ($mine && $m['status'] === 'scheduled'): ?><a class="btn small green" href="jogo.php?id=<?= (int)$m['id'] ?>#sala" style="margin-left:auto">▶ Entrar no jogo (você joga esta partida)</a><?php endif ?>
</p>
<style>main { max-width: 1280px; }</style>
<?php include __DIR__ . '/inc/aovivo.php'; ?>
<?php page_foot();
