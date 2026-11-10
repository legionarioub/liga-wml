<?php
/* Suspensos, pendurados e lesionados da competição escolhida no topo (as mesmas contas da página do jogo:
 * suspensions() em inc/league.php), por time. */
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
page_head('Suspensos', $comp, 'suspensos.php');
$tb = teams_by_id();
$sus = suspensions($comp);
$lim = (int)comp_settings($comp)['yellow_limit'];
$f = (int)($_GET['time'] ?? 0);
$rows = [];   /* time => [suspensos, pendurados, lesionados] */
foreach ($sus as $tid => $x) {
    if ($f && $tid !== $f) continue;
    $hang = array_values(array_filter($x['yellows'] ?? [], fn($p) => $lim > 1 && $p['yellow'] + 1 >= $lim));
    if (empty($x['suspended']) && empty($x['injured']) && !$hang) continue;
    $rows[$tid] = [$x['suspended'] ?? [], $hang, $x['injured'] ?? []];
}
uksort($rows, fn($a, $b) => strcmp($tb[$a]['name'] ?? '', $tb[$b]['name'] ?? ''));
$count = fn(int $k) => array_sum(array_map(fn($r) => count($r[$k]), $rows));
$teams = all('SELECT t.id, t.name FROM teams t JOIN comp_teams ct ON ct.team_id = t.id WHERE ct.comp_id = ? ORDER BY t.name', [$comp['id']]);
?>
<h1>Suspensos e pendurados <small class="muted"><?= h($comp['name']) ?></small></h1>
<p class="muted">Para o próximo jogo de cada time. <?= $lim > 1 ? "$lim amarelos = 1 jogo de suspensão; pendurado é quem está a um amarelo disso." : '' ?>
  Vermelho: <?= (int)comp_settings($comp)['red_games'] ?> jogo(s). Suspensões valem só nesta competição.</p>
<form method="get" class="row" style="align-items:end;margin-bottom:12px">
  <label>Time<select name="time" onchange="this.form.submit()"><option value="">Todos</option>
    <?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $f === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></label>
</form>
<div class="chips" style="margin-bottom:12px">
  <span class="chip"><b>⛔ Suspensos</b><?= $count(0) ?></span>
  <span class="chip"><b>🟨 Pendurados</b><?= $count(1) ?></span>
  <span class="chip"><b>🚑 Lesionados</b><?= $count(2) ?></span>
</div>
<?php if (!$rows): ?><div class="card"><p class="muted">Ninguém suspenso, pendurado ou lesionado<?= $f ? ' neste time' : '' ?>.</p></div><?php endif ?>
<div class="grid-auto">
<?php foreach ($rows as $tid => [$s, $hg, $inj]): ?>
  <div class="card">
    <h2 style="display:flex;gap:8px;align-items:center"><?= team_logo($tb[$tid] ?? null, 30) ?><a href="time.php?id=<?= (int)$tid ?>"><?= h($tb[$tid]['name'] ?? '') ?></a></h2>
    <ul class="list">
      <?php foreach ($s as $p): ?><li><span class="grow"><?= h($p['player']) ?><br><small><?= h($p['why']) ?></small></span><span class="badge red">Suspenso · <?= (int)$p['games'] ?> jogo(s)</span></li><?php endforeach ?>
      <?php foreach ($hg as $p): ?><li><span class="grow"><?= h($p['player']) ?><br><small><?= (int)$p['yellow'] ?> amarelo(s)</small></span><span class="badge amber">Pendurado</span></li><?php endforeach ?>
      <?php foreach ($inj as $p): ?><li><span class="grow"><?= h($p['player']) ?><br><small><?= h($p['why']) ?></small></span><span class="badge gray">Lesionado · <?= (int)$p['games'] ?> jogo(s)</span></li><?php endforeach ?>
    </ul>
  </div>
<?php endforeach ?>
</div>
<?php page_foot();
