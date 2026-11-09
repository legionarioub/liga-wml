<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
$t = team((int)($_GET['id'] ?? 0));
if (!$t) redirect('index.php');
page_head($t['name'], $comp);
$owners = all("SELECT name FROM users WHERE team_id = ?", [$t['id']]);
$ms = $comp ? all('SELECT m.*, r.title round_title FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND (m.home_id = ? OR m.away_id = ?)
                   AND m.home_id <> m.away_id ORDER BY r.num, m.id', [$comp['id'], $t['id'], $t['id']]) : [];
$sus = $comp ? (suspensions($comp)[$t['id']] ?? []) : [];
$goals = $comp ? all("SELECT e.player, COUNT(*) n FROM events e JOIN matches m ON m.id = e.match_id WHERE m.comp_id = ? AND e.team_id = ?
                      AND e.type IN ('goal','pen') AND m.status IN ('preliminary','approved') GROUP BY e.player ORDER BY n DESC LIMIT 10", [$comp['id'], $t['id']]) : [];
?>
<div class="card hero">
  <?= team_logo($t, 84) ?>
  <div><h1><?= h($t['name']) ?></h1>
    <div class="chips">
      <div class="chip"><b>Técnico</b><?= h(implode(', ', array_column($owners, 'name')) ?: '—') ?></div>
      <?php if ($t['game_name']): ?><div class="chip"><b>Clube no jogo</b><?= h($t['game_name']) ?></div><?php endif ?>
    </div>
  </div>
</div>
<div class="grid2">
  <div class="card"><h2>Jogos</h2><div class="matches"><?php foreach ($ms as $m) echo match_card($m, true) ?></div></div>
  <div>
    <div class="card"><h2>Fora do próximo jogo</h2>
      <ul class="list"><?php foreach ($sus['suspended'] ?? [] as $p): ?>
        <li><span class="grow"><?= h($p['player']) ?> <small><?= h($p['why']) ?></small></span><span class="badge red"><?= $p['games'] ?> jogo(s)</span></li>
      <?php endforeach ?>
      <?php foreach ($sus['injured'] ?? [] as $p): ?>
        <li><span class="grow">🚑 <?= h($p['player']) ?> <small><?= h($p['why']) ?></small></span><span class="badge red"><?= $p['games'] ?> jogo(s)</span></li>
      <?php endforeach ?><?php if (empty($sus['suspended']) && empty($sus['injured'])): ?><li class="muted">Ninguém suspenso ou lesionado.</li><?php endif ?></ul>
    </div>
    <div class="card"><h2>Pendurados</h2>
      <ul class="list"><?php foreach ($sus['yellows'] ?? [] as $p): ?>
        <li><span class="grow"><?= h($p['player']) ?></span><span class="badge amber"><?= $p['yellow'] ?> 🟨</span></li>
      <?php endforeach ?><?php if (empty($sus['yellows'])): ?><li class="muted">Nenhum cartão acumulado.</li><?php endif ?></ul>
    </div>
    <div class="card"><h2>Artilheiros do time</h2>
      <ul class="list"><?php foreach ($goals as $g): ?><li><span class="grow"><?= h($g['player']) ?></span><span class="num"><?= $g['n'] ?></span></li><?php endforeach ?>
      <?php if (!$goals): ?><li class="muted">Sem gols registrados.</li><?php endif ?></ul>
    </div>
  </div>
</div>
<?php page_foot();
