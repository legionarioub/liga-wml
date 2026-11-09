<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
$rounds = all('SELECT * FROM rounds WHERE comp_id = ? ORDER BY num', [$comp['id']]);
$rid = (int)($_GET['r'] ?? 0);
$round = null;
foreach ($rounds as $r) if ((int)$r['id'] === $rid) $round = $r;
if (!$round) foreach ($rounds as $r) if (ts($r['ends']) >= time()) { $round = $r; break; }
$round ??= end($rounds) ?: null;
page_head('Jogos', $comp, 'jogos.php');
?>
<h1>Jogos</h1>
<?php if (!$round): ?><p class="muted">Sem rodadas criadas.</p><?php page_foot(); exit; endif ?>
<form class="round-nav" method="get">
  <?php $i = array_search($round, $rounds, true); ?>
  <?php if ($i > 0): ?><a class="btn ghost small" href="?r=<?= (int)$rounds[$i - 1]['id'] ?>">‹</a><?php endif ?>
  <select name="r" onchange="this.form.submit()">
    <?php foreach ($rounds as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $r === $round ? 'selected' : '' ?>><?= h($r['title']) ?></option><?php endforeach ?>
  </select>
  <?php if ($i < count($rounds) - 1): ?><a class="btn ghost small" href="?r=<?= (int)$rounds[$i + 1]['id'] ?>">›</a><?php endif ?>
  <span class="muted">Prazo <?= h(fmt_d($round['starts'])) ?> a <?= h(fmt_d($round['ends'])) ?><?= $round['game_date'] ? ' · data no jogo ' . h($round['game_date']) : '' ?></span>
</form>
<?php $ms = all('SELECT m.* FROM matches m WHERE m.round_id = ? ORDER BY (m.num + 0), m.id', [$round['id']]); ?>
<div class="grid-auto"><?php foreach ($ms as $m) echo match_card($m) ?></div>
<?php page_foot();
