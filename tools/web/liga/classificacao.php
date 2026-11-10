<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
page_head('Classificação', $comp, 'classificacao.php');
$s = comp_settings($comp);
$tb = teams_by_id();
$q = (int)$s['ko_qualify'];

if ($comp['format'] === 'copa'):
    $rounds = all("SELECT * FROM rounds WHERE comp_id = ? ORDER BY num", [$comp['id']]);
    $seeds = copa_seeds($comp); ?>
  <h1>Chaveamento</h1>
  <p class="muted">Ida e volta no mesmo save (28/12 e 29/12). Vence o agregado; empate passa o mais bem colocado no ranking (número antes do nome).</p>
  <?php if (!$rounds): ?><p class="muted">A tabela ainda não foi gerada.</p><?php endif ?>
  <div class="bracket">
  <?php foreach ($rounds as $r): ?>
    <div class="br-col"><h2><?= h($r['title']) ?></h2>
      <?php foreach (copa_ties((int)$r['id']) as $tie => $legs): $agg = copa_aggregate($legs); $w = copa_tie_winner($legs, $seeds); ?>
        <a class="br-tie" href="jogo.php?id=<?= (int)$legs[0]['id'] ?>">
          <?php foreach ($agg as $tid => $g): $t = $tb[$tid] ?? null; ?>
            <div class="br-team <?= $w === $tid ? 'win' : ($w ? 'out' : '') ?>"><?= team_logo($t, 22) ?><small><?= isset($seeds[$tid]) && $seeds[$tid] < 1000 ? $seeds[$tid] . 'º' : '' ?></small>
              <span><?= h($t['name'] ?? '?') ?></span><b><?= $g === null ? '' : $g ?></b></div>
          <?php endforeach ?>
          <small class="br-legs"><?php foreach ($legs as $l) if ($l['home_id'] != $l['away_id']) echo ((int)$l['leg'] === 1 ? 'Ida ' : ' · Volta ') . (in_array($l['status'], PLAYED, true) && $l['hg'] !== null ? (int)$l['hg'] . '-' . (int)$l['ag'] : h(STATUS[$l['status']] ?? '')) ?></small>
        </a>
      <?php endforeach ?>
    </div>
  <?php endforeach ?>
  </div>
<?php elseif ($comp['format'] === 'cup'):
    $rounds = all("SELECT * FROM rounds WHERE comp_id = ? ORDER BY num", [$comp['id']]); ?>
  <h1>Chaveamento</h1>
  <div class="grid-auto">
  <?php foreach ($rounds as $r):
      $ms = all('SELECT m.*, ? round_title FROM matches m WHERE round_id = ? ORDER BY (num + 0), id', [$r['title'], $r['id']]); ?>
    <div class="card"><h2><?= h($r['title']) ?></h2><div class="matches"><?php foreach ($ms as $m) echo match_card($m) ?></div></div>
  <?php endforeach ?>
  </div>
<?php else:
    $tables = standings($comp); ?>
  <h1>Classificação</h1>
  <?php if (!empty($s['count_preliminary'])): ?><p class="muted">Inclui resultados preliminares (ainda não aprovados pela moderação).</p><?php endif ?>
  <div class="grid-auto" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 540px), 1fr))">
  <?php foreach ($tables as $g => $rows): ?>
    <div class="card scroll-x">
      <?php if ($g !== ''): ?><h2 style="text-align:center">GRUPO <?= h($g) ?></h2><?php endif ?>
      <table class="tbl">
        <tr><th>Pos</th><th class="t">Equipes</th><th>Pts</th><th>J</th><th>V</th><th>E</th><th>D</th><th>GP</th><th>GC</th><th>SG</th><th>%</th><th>Últimos</th></tr>
        <?php foreach ($rows as $i => $r): $t = $tb[$r['team_id']]; ?>
        <tr>
          <td><span class="pos <?= $i < $q ? 'q' : '' ?>"><?= $i + 1 ?></span></td>
          <td class="t"><a href="time.php?id=<?= (int)$t['id'] ?>"><?= team_logo($t, 26) ?><?= h($t['name']) ?></a></td>
          <td><b class="pts"><?= $r['p'] ?></b></td><td><?= $r['j'] ?></td><td><?= $r['v'] ?></td><td><?= $r['e'] ?></td><td><?= $r['d'] ?></td>
          <td><?= $r['gp'] ?></td><td><?= $r['gc'] ?></td><td><?= $r['gp'] - $r['gc'] ?></td>
          <td><?= $r['j'] ? round(100 * $r['p'] / (3 * $r['j'])) : 0 ?></td>
          <td class="form"><?php foreach (array_slice($r['form'], -5) as $f): ?><span class="<?= $f ?>"><?= $f ?></span><?php endforeach ?></td>
        </tr>
        <?php endforeach ?>
      </table>
    </div>
  <?php endforeach ?>
  </div>
  <?php
    $ko = all("SELECT * FROM rounds WHERE comp_id = ? AND stage = 'ko' ORDER BY num", [$comp['id']]);
    if ($ko): ?>
    <h1>Mata-mata</h1>
    <div class="grid-auto">
    <?php foreach ($ko as $r): $ms = all('SELECT m.* FROM matches m WHERE round_id = ? ORDER BY id', [$r['id']]); ?>
      <div class="card"><h2><?= h($r['title']) ?></h2><div class="matches"><?php foreach ($ms as $m) echo match_card($m) ?></div></div>
    <?php endforeach ?>
    </div>
  <?php endif;
endif;
page_foot();
