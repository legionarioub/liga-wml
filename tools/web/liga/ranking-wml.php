<?php
/* Ranking de clubes WML: pontuação acumulada de todas as edições e a galeria de títulos. Tudo vem do banco e a
 * moderação edita em Painel → Ranking WML (inc/ranking.php). */
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/ranking.php';

rank_seed();
rank_recompute();   /* com a atualização automática ligada */
$team_of = rank_team_finder();
$clubs = [];
foreach (rank_clubs() as $i => $r) {
    $c = ['pos' => $i + 1, 'id' => (int)$r['id'], 'name' => $r['name'], 'coach' => (string)$r['coach'], 'team_id' => $r['team_id'] ? (int)$r['team_id'] : null, 'pg' => (int)$r['pg']];
    foreach (['g' => '', 'c' => 'c_', 'f' => 'f_'] as $k => $p) {
        $c[$k] = [];
        foreach (array_keys(RANK_NUMS) as $n) $c[$k][$n] = (int)$r[$p . $n];
        $c[$k] += rank_calc($r, $p);
    }
    $clubs[] = $c;
}
$club_of = rank_club_name_finder($clubs);
$titles = [];
foreach (rank_titles() as $r)
    $titles[] = ['date' => $r['started'] ? date('d/m/Y', strtotime($r['started'])) : '', 'comp' => $r['comp'], 'fam' => rank_family($r['comp']),
                 'ed' => (string)$r['edition'], 'champ' => $club_of($r['champion']), 'vice' => $club_of((string)$r['vice']), 'link' => (string)$r['link']];
$fams = RANK_FAMS;
$cab = [];   /* clube => [família => títulos], vices */
foreach ($titles as $t) {
    $cab[$t['champ']]['t'][$t['fam']] = ($cab[$t['champ']]['t'][$t['fam']] ?? 0) + 1;
    $cab[$t['champ']]['n'] = ($cab[$t['champ']]['n'] ?? 0) + 1;
    if ($t['vice'] !== '') $cab[$t['vice']]['v'] = ($cab[$t['vice']]['v'] ?? 0) + 1;
}
$gallery = array_filter($cab, fn($x) => !empty($x['n']));
uksort($gallery, function ($a, $b) use ($gallery, $fams) {
    $ka = [$gallery[$a]['n']]; $kb = [$gallery[$b]['n']];
    foreach ($fams as $f) { $ka[] = $gallery[$a]['t'][$f] ?? 0; $kb[] = $gallery[$b]['t'][$f] ?? 0; }
    return $kb <=> $ka ?: strcmp($a, $b);
});
$fam_ic = RANK_FAM_IC;
$rules = rank_rules();

page_head('Ranking de clubes', current_comp(), 'ranking-wml.php');
$top = array_slice($clubs, 0, 3);
?>
<div class="rk-hero">
  <div>
    <h1>Ranking de Clubes WML</h1>
    <p>Pontuação acumulada de todas as edições: jogos, títulos e fases avançadas. <?= count($clubs) ?> clubes · <?= count($titles) ?> títulos disputados.</p>
  </div>
  <?php if (is_mod()): ?>
    <a class="btn ghost small rk-upd" href="admin/ranking.php">✎ Editar ranking</a>
  <?php endif ?>
</div>

<div class="rk-podium">
  <?php foreach ([1, 0, 2] as $i): if (!isset($top[$i])) continue; $c = $top[$i]; $t = $team_of($c['name'], $c['team_id']); ?>
    <div class="rk-step p<?= $i + 1 ?>">
      <div class="rk-medal"><?= ['🥇', '🥈', '🥉'][$i] ?></div>
      <?= team_logo($t ?? ['name' => $c['name'], 'logo' => ''], $i ? 64 : 84) ?>
      <b><?= h($c['name']) ?></b>
      <small><?= h($c['coach']) ?></small>
      <div class="rk-pts"><?= number_format($c['pg'], 0, ',', '.') ?> <span>pts</span></div>
      <?php if (!empty($cab[$c['name']]['n'])): ?><div class="rk-cups"><?= str_repeat('🏆', min(8, $cab[$c['name']]['n'])) ?></div><?php endif ?>
    </div>
  <?php endforeach ?>
</div>

<div class="grid2">
  <div class="card">
    <div class="rk-head">
      <h2>Ranking geral</h2>
      <div class="btns rk-split">
        <button type="button" class="btn small" data-p="g">Geral</button>
        <button type="button" class="btn ghost small" data-p="c">Casa</button>
        <button type="button" class="btn ghost small" data-p="f">Fora</button>
      </div>
    </div>
    <div class="scroll-x">
    <table class="tbl rk-table">
      <thead><tr><th>#</th><th class="t">Clube</th><th title="Pontos do ranking">PG</th><th title="Jogos">J</th><th title="Vitórias">V</th><th title="Empates">E</th>
        <th title="Derrotas">D</th><th title="Gols pró">GP</th><th title="Gols contra">GC</th><th title="Saldo">S</th><th title="Aproveitamento">%</th><th title="Títulos">🏆</th></tr></thead>
      <tbody>
      <?php foreach ($clubs as $c): $t = $team_of($c['name'], $c['team_id']); $n = $cab[$c['name']]['n'] ?? 0; ?>
        <tr class="<?= $c['pos'] <= 3 ? 'top' . $c['pos'] : '' ?>">
          <td><span class="pos <?= $c['pos'] <= 3 ? 'm' . $c['pos'] : '' ?>"><?= $c['pos'] ?></span></td>
          <td class="t"><?php if ($t): ?><a href="time.php?id=<?= (int)$t['id'] ?>"><?php else: ?><span class="rk-club"><?php endif ?>
            <?= team_logo($t ?? ['name' => $c['name'], 'logo' => ''], 30) ?><span><b><?= h($c['name']) ?></b><br><small><?= h($c['coach']) ?></small></span>
            <?= $t ? '</a>' : '</span>' ?></td>
          <td><b class="pts"><?= number_format($c['pg'], 0, ',', '.') ?></b></td>
          <?php foreach (['j', 'v', 'e', 'd', 'gp', 'gc', 's', 'pct'] as $k): ?>
            <td data-g="<?= h($k === 'pct' ? number_format($c['g'][$k], 1, ',', '') : (int)$c['g'][$k]) ?>"
                data-c="<?= h($k === 'pct' ? number_format($c['c'][$k], 1, ',', '') : (int)$c['c'][$k]) ?>"
                data-f="<?= h($k === 'pct' ? number_format($c['f'][$k], 1, ',', '') : (int)$c['f'][$k]) ?>"
                class="<?= $k === 's' ? ($c['g'][$k] > 0 ? 'pos-s' : ($c['g'][$k] < 0 ? 'neg-s' : '')) : '' ?>"><?= $k === 'pct' ? number_format($c['g'][$k], 1, ',', '') : (int)$c['g'][$k] ?></td>
          <?php endforeach ?>
          <td><?= $n ? '<span class="badge amber">' . $n . '</span>' : '' ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
    </div>
  </div>

  <div>
    <div class="card rk-rules">
      <h2>Como pontua</h2>
      <?php foreach ($rules as $i => $r): $fam = rank_family($r['comp']); ?>
        <div class="rk-rule <?= ['Série A' => 'a', 'Copa' => 'c', 'Série B' => 'b', 'Recopa' => 'r'][$fam] ?>"><b><?= h($r['comp']) ?></b>
          <span>Campeão <em><?= (int)$r['champ'] ?> pts</em> · Vice <em><?= (int)$r['vice'] ?> pts</em></span>
          <?php if ($r['win'] || $r['draw']): ?><span>Vitória <em><?= (int)$r['win'] ?></em> · Empate <em><?= (int)$r['draw'] ?></em></span><?php endif ?>
          <?php if ($r['adv']): ?><span>Fases avançadas <em><?= (int)$r['adv'] ?> pt<?= $r['adv'] > 1 ? 's' : '' ?></em></span><?php endif ?>
        </div>
      <?php endforeach ?>
    </div>

    <div class="card">
      <h2>Galeria de títulos</h2>
      <ul class="list rk-gallery">
        <?php foreach ($gallery as $name => $x): $t = $team_of($name); ?>
          <li><?= team_logo($t ?? ['name' => $name, 'logo' => ''], 34) ?>
            <span class="grow"><b><?= h($name) ?></b><br>
              <small><?php $parts = []; foreach ($fams as $f) if (!empty($x['t'][$f])) $parts[] = $fam_ic[$f] . ' ' . $x['t'][$f] . '× ' . $f; echo h(implode('  ·  ', $parts)) ?><?= !empty($x['v']) ? ' · ' . (int)$x['v'] . ' vice' : '' ?></small></span>
            <span class="num"><?= (int)$x['n'] ?></span></li>
        <?php endforeach ?>
      </ul>
    </div>
  </div>
</div>

<div class="card">
  <div class="rk-head">
    <h2>Campeões de cada edição</h2>
    <div class="btns rk-fam">
      <button type="button" class="btn small" data-fam="">Todos</button>
      <?php foreach ($fams as $f): ?><button type="button" class="btn ghost small" data-fam="<?= h($f) ?>"><?= $fam_ic[$f] ?> <?= h($f) ?></button><?php endforeach ?>
    </div>
  </div>
  <div class="rk-titles">
    <?php foreach (array_reverse($titles) as $t): $ct = $team_of($t['champ']); ?>
      <div class="rk-title f-<?= h(club_key($t['fam'])) ?>" data-fam="<?= h($t['fam']) ?>">
        <div class="rk-tag"><?= $fam_ic[$t['fam']] ?? '🏆' ?> <?= h($t['comp']) ?> · <?= h($t['ed']) ?>ª</div>
        <div class="rk-champ"><?= team_logo($ct ?? ['name' => $t['champ'], 'logo' => ''], 40) ?><span><b><?= h($t['champ']) ?></b><small>Vice: <?= h($t['vice'] ?: '—') ?></small></span></div>
        <div class="rk-foot"><small><?= $t['date'] !== '?' ? h($t['date']) : '' ?></small><?php if ($t['link']): ?><a href="<?= h($t['link']) ?>" target="_blank" rel="noopener">Copa Fácil ↗</a><?php endif ?></div>
      </div>
    <?php endforeach ?>
  </div>
</div>

<script>
(function () {
  document.querySelectorAll('.rk-split [data-p]').forEach(function (b) {
    b.onclick = function () {
      document.querySelectorAll('.rk-split [data-p]').forEach(function (x) { x.classList.toggle('ghost', x !== b); });
      var p = b.dataset.p;
      document.querySelectorAll('.rk-table td[data-g]').forEach(function (td) { td.textContent = td.dataset[p]; });
    };
  });
  document.querySelectorAll('.rk-fam [data-fam]').forEach(function (b) {
    b.onclick = function () {
      document.querySelectorAll('.rk-fam [data-fam]').forEach(function (x) { x.classList.toggle('ghost', x !== b); });
      var f = b.dataset.fam;
      document.querySelectorAll('.rk-title').forEach(function (el) { el.hidden = !!f && el.dataset.fam !== f; });
    };
  });
})();
</script>
<?php page_foot();
