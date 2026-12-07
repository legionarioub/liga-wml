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
/* Elenco do save da temporada (Painel → Temporadas → Atualizar elencos) e os números da temporada inteira. */
$seasons = all('SELECT * FROM seasons ORDER BY id DESC');
$season = one('SELECT * FROM seasons WHERE id = ?', [(int)($_GET['s'] ?? ($comp['season_id'] ?? 0))]) ?? current_season();
$squad = all('SELECT player, position FROM team_players WHERE season_id = ? AND team_id = ? ORDER BY ord, id', [$season['id'], $t['id']]);
$pst = player_stats(season_comp_ids((int)$season['id']), (int)$t['id'])[$t['id']] ?? [];
$roster = [];
foreach ($squad as $p) $roster[$p['player']] = $p['position'];
foreach ($pst as $pl => $_) if (!isset($roster[$pl])) $roster[$pl] = '';
$goals = [];
if ($comp) {
    foreach (all("SELECT e.player, COUNT(*) n FROM events e JOIN matches m ON m.id = e.match_id WHERE m.comp_id = ? AND e.team_id = ?
                  AND e.type IN ('goal','pen') AND m.status IN ('preliminary','approved') GROUP BY e.player", [$comp['id'], $t['id']]) as $g) {
        $p = canon_player((int)$t['id'], (string)$g['player'], (int)$comp['season_id'] ?: null);
        $goals[$p] = ['player' => $p, 'n' => ($goals[$p]['n'] ?? 0) + (int)$g['n']];
    }
    usort($goals, fn($a, $b) => $b['n'] <=> $a['n']);
    $goals = array_slice($goals, 0, 10);
}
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
<div class="card">
  <div class="row" style="align-items:center;margin-bottom:8px">
    <h2 style="margin:0">Elenco · <?= h($season['name']) ?></h2>
    <?php if (count($seasons) > 1): ?><form style="flex:0 0 auto"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
      <select name="s" onchange="this.form.submit()"><?php foreach ($seasons as $se): ?><option value="<?= (int)$se['id'] ?>" <?= $se['id'] == $season['id'] ? 'selected' : '' ?>><?= h($se['name']) ?></option><?php endforeach ?></select></form><?php endif ?>
  </div>
  <?php if (!$roster): ?><p class="muted">O elenco desta temporada ainda não foi lido do save. A moderação atualiza em Painel → Temporadas → Atualizar elencos.</p>
  <?php else: ?>
  <p class="muted" style="margin-top:0"><?= count($squad) ?> jogadores no save. Números somados em todas as competições da temporada. Clique no título da coluna para ordenar.</p>
  <div class="scroll-x"><table class="tbl sortable squad">
    <thead><tr><th class="t">Jogador</th><th>Pos</th><th title="Gols">G</th><th title="Jogos">J</th><th title="Cartões amarelos">C.AM</th><th title="Cartões vermelhos">C.V</th><th title="Faltas cometidas">FAL</th><th title="Assistências">ASS</th></tr></thead>
    <tbody><?php foreach ($roster as $pl => $pos): $x = $pst[$pl] ?? ['j' => 0, 'g' => 0, 'a' => 0, 'ya' => 0, 'r' => 0, 'f' => 0]; ?>
      <tr<?= $pos === '' ? ' class="gone" title="Não está mais no elenco do save"' : '' ?>><td class="t"><?= h($pl) ?></td><td><small><?= h($pos) ?></small></td>
        <td><?= $x['g'] ?></td><td><?= $x['j'] ?></td><td><?= $x['ya'] ?></td><td><?= $x['r'] ?></td><td><?= $x['f'] ?></td><td><?= $x['a'] ?></td></tr>
    <?php endforeach ?></tbody>
  </table></div>
  <?php endif ?>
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
