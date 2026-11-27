<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
page_head('Classificação', $comp, 'classificacao.php');
$s = comp_settings($comp);
$tb = teams_by_id();
$q = (int)$s['ko_qualify'];

if ($comp['format'] === 'copa'):
    $br = copa_bracket($comp);
    /* o que mostrar: o playoff ou a copa (como as fases do Copa Fácil); sem escolha, o playoff enquanto ele não acabou */
    $pre_open = $br['pre'] && copa_playoff_qualifiers($comp) === null;   /* o playoff ainda não acabou */
    $view = ($_GET['v'] ?? '') === 'pre' || (($_GET['v'] ?? '') === '' && $pre_open) ? 'pre' : 'ko';
    if (!$br['pre']) $view = 'ko';
    $cols = $br[$view]; ?>
  <h1>Chaveamento</h1>
  <?php if ($br['pre']): ?>
    <div class="br-tabs"><a class="<?= $view === 'pre' ? 'on' : '' ?>" href="?v=pre">Playoff (Fase 1)</a><a class="<?= $view === 'ko' ? 'on' : '' ?>" href="?v=ko">Copa</a></div>
  <?php endif ?>
  <p class="muted"><?= $view === 'pre' ? 'Os piores do ranking jogam o playoff até a final (uma fase por semana). Os 4 semifinalistas entram na Copa: o campeão com a melhor vaga, depois o vice e os outros dois.' : 'Ida e volta no mesmo save (28/12 e 29/12).' ?>
    Vence o agregado; empate passa o mais bem colocado no ranking (número antes do nome). Placar: ida | volta.</p>
  <?php if (!$cols): ?><p class="muted">A tabela ainda não foi gerada.</p><?php else: ?>
  <div class="cbr-wrap"><div class="cbr">
    <?php foreach ($cols as $ci => $col): ?>
      <div class="cbr-col<?= $ci ? '' : ' first' ?><?= $ci === count($cols) - 1 && $view === 'pre' ? ' last' : '' ?>">
        <h3><?= h($col['title']) ?><?php if (!empty($col['when'])): ?><small><?= h($col['when']) ?></small><?php endif ?></h3>
        <div class="cbr-boxes">
        <?php foreach (array_chunk($col['boxes'], empty($col['single']) ? 2 : 1) as $pair): ?>
          <div class="cbr-pair<?= count($pair) === 2 ? '' : ' one' ?>">
          <?php foreach ($pair as $bx): $tag = $bx['href'] ? 'a' : 'div'; ?>
            <<?= $tag ?> class="cbr-box"<?= $bx['href'] ? ' href="' . h($bx['href']) . '"' : '' ?>>
              <small><?= h($bx['label']) ?></small>
              <?php foreach ($bx['rows'] as $r): $t = $r['team'] ? ($tb[$r['team']] ?? null) : null; ?>
                <div class="cbr-row <?= $r['win'] === true ? 'win' : ($r['win'] === false ? 'out' : '') ?>">
                  <?= $t ? team_logo($t, 22) : '<span class="cbr-tbd">🏆</span>' ?>
                  <span class="cbr-name"><?= $r['seed'] ? '<i>' . (int)$r['seed'] . 'º</i>' : '' ?><?= h($t['name'] ?? $r['text']) ?></span>
                  <b><?= $r['g1'] ?? '' ?></b><b><?= $r['g2'] ?? '' ?></b>
                </div>
              <?php endforeach ?>
            </<?= $tag ?>>
          <?php endforeach ?>
          </div>
        <?php endforeach ?>
        </div>
      </div>
    <?php endforeach ?>
    <?php if ($view === 'ko' && ($fin = end($cols)) && count($fin['boxes']) === 1): $champ = null;
        foreach ($fin['boxes'][0]['rows'] as $r) if ($r['win'] === true) $champ = $r['team']; ?>
      <div class="cbr-col cbr-champ"><h3>Campeão</h3><div class="cbr-boxes"><div class="cbr-pair one"><div class="cbr-box">
        <?php if ($champ): ?><?= team_logo($tb[$champ] ?? null, 48) ?><b><?= h($tb[$champ]['name'] ?? '') ?></b><?php else: ?><span class="cbr-tbd big">🏆</span><small>A definir</small><?php endif ?>
      </div></div></div></div>
    <?php endif ?>
  </div></div>
  <?php endif ?>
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
    $multi = count(standings($comp)) > 1;    /* com grupos: "Por grupo" ou "Geral" (todos numa tabela, como no Copa Fácil) */
    $geral = $multi && ($_GET['v'] ?? '') === 'geral';
    $tables = standings($comp, $geral);
    $tab = fn(string $v) => '?' . http_build_query(array_merge($_GET, ['v' => $v])); ?>
  <h1>Classificação</h1>
  <?php if ($multi): ?>
    <div class="br-tabs"><a class="<?= $geral ? '' : 'on' ?>" href="<?= h($tab('grupos')) ?>">Por grupo</a><a class="<?= $geral ? 'on' : '' ?>" href="<?= h($tab('geral')) ?>">Geral</a></div>
  <?php endif ?>
  <?php if (!empty($s['count_preliminary'])): ?><p class="muted">Inclui resultados preliminares (ainda não aprovados pela moderação).</p><?php endif ?>
  <div class="grid-auto" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 540px), 1fr))">
  <?php foreach ($tables as $g => $rows): ?>
    <div class="card scroll-x">
      <?php if ($g !== ''): ?><h2 style="text-align:center">GRUPO <?= h($g) ?></h2><?php endif ?>
      <table class="tbl">
        <tr><th>Pos</th><th class="t">Equipes</th><th>Pts</th><th>J</th><th>V</th><th>E</th><th>D</th><th>GP</th><th>GC</th><th>SG</th><th>%</th><th>Últimos</th></tr>
        <?php foreach ($rows as $i => $r): $t = $tb[$r['team_id']]; ?>
        <tr>
          <td><span class="pos <?= !$geral && $i < $q ? 'q' : '' ?>"><?= $i + 1 ?></span></td>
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
