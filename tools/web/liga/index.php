<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp && !val('SELECT COUNT(*) FROM users')) redirect('login.php');
page_head('Início', $comp, 'index.php');

if (!$comp): ?>
  <div class="card"><h1>Nenhuma competição ainda</h1>
  <p>Entre como administrador e crie uma competição ou importe a Série A do Copa Fácil em <a href="admin/importar.php">Painel → Importar</a>.</p></div>
<?php page_foot(); exit; endif;

$s = comp_settings($comp);
$teams = all('SELECT t.*, ct.grp FROM teams t JOIN comp_teams ct ON ct.team_id = t.id WHERE ct.comp_id = ? ORDER BY t.name', [$comp['id']]);
$rounds = all('SELECT * FROM rounds WHERE comp_id = ? ORDER BY num', [$comp['id']]);
$cur = null;
foreach ($rounds as $r) if (ts($r['ends']) >= time()) { $cur = $r; break; }
$cur ??= end($rounds) ?: null;
$today = all("SELECT m.*, r.title round_title FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND m.status = 'scheduled'
              AND m.sched_at >= ? ORDER BY m.sched_at LIMIT 6", [$comp['id'], date('Y-m-d H:i:s', time() - 3 * 3600)]);
/* Últimos resultados: pela hora em que o jogo acabou, para os jogos entrarem na lista conforme vão sendo jogados, em
 * qualquer competição. Um resultado importado não tem essa hora de verdade: o do Copa Fácil ficou com a hora da
 * importação, e o da importação inicial com uma hora igual para a rodada toda. Importado é o que tem o registro da
 * importação no histórico, o que só tem lances "Copa Fácil" sem moderador, ou o que divide a mesma hora com 3 ou mais
 * jogos; para esses vale o começo da rodada. E nenhum jogo conta como jogado antes do começo da rodada dele (as datas
 * das rodadas podem ter sido acertadas depois). */
$recent = all("SELECT m.*, r.title round_title, r.num round_num, r.starts round_starts,
                      (SELECT COUNT(*) FROM log l WHERE l.match_id = m.id AND l.msg LIKE '%importado do Copa%') imp_log,
                      (SELECT COUNT(*) FROM events e WHERE e.match_id = m.id AND e.info = 'Copa Fácil') imp_ev,
                      (SELECT COUNT(*) FROM matches x WHERE x.comp_id = m.comp_id AND x.finished_at = m.finished_at) same_time
               FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.comp_id = ? AND m.status IN ('preliminary','approved','wo')
               AND m.home_id <> m.away_id", [$comp['id']]);
foreach ($recent as &$rm) {
    $start = substr((string)$rm['round_starts'], 0, 10) . ' 00:00:00';
    $imported = $rm['imp_log'] || ($rm['imp_ev'] && !$rm['approved_by']) || (int)$rm['same_time'] >= 3 || !$rm['finished_at'];
    $rm['when'] = $imported ? $start : max((string)$rm['finished_at'], $start);
}
unset($rm);
usort($recent, fn($a, $b) => [$b['when'], (int)$b['round_num'], (int)$b['id']] <=> [$a['when'], (int)$a['round_num'], (int)$a['id']]);
$recent = array_slice($recent, 0, 6);
$played = (int)val("SELECT COUNT(*) FROM matches WHERE comp_id = ? AND status IN ('preliminary','approved','wo') AND home_id <> away_id", [$comp['id']]);
$total = (int)val('SELECT COUNT(*) FROM matches WHERE comp_id = ? AND home_id <> away_id', [$comp['id']]);
?>
<div class="card hero">
  <?= $comp['logo'] ? '<img class="logo" src="' . h($comp['logo']) . '" alt="">' : '<span class="logo logo-ini" style="width:84px;height:84px;font-size:2rem">⚽</span>' ?>
  <div>
    <h1><?= h($comp['name']) ?></h1>
    <div class="chips">
      <div class="chip"><b>Formato</b><?= h(FORMATS[$comp['format']] ?? $comp['format']) ?></div>
      <div class="chip"><b>Início</b><?= h(fmt_d($s['start'])) ?></div>
      <div class="chip"><b>Rodada atual</b><?= h($cur['title'] ?? '—') ?></div>
      <div class="chip"><b>Jogos</b><?= $played ?> de <?= $total ?></div>
    </div>
  </div>
</div>

<div class="grid2">
  <div>
    <div class="card">
      <h2>Equipes <small>(<?= count($teams) ?> inscritas)</small></h2>
      <div class="teams">
        <?php foreach ($teams as $t): ?>
          <a href="time.php?id=<?= (int)$t['id'] ?>"><?= team_logo($t, 72) ?><span><?= h($t['name']) ?></span></a>
        <?php endforeach ?>
      </div>
    </div>
  </div>
  <div>
    <?php if ($today): ?>
    <div class="card"><h2>Próximos jogos marcados</h2><div class="matches"><?php foreach ($today as $m) echo match_card($m, true) ?></div></div>
    <?php endif ?>
    <?php if ($cur): ?>
    <div class="card">
      <h2><?= h($cur['title']) ?></h2>
      <p class="muted">Prazo: <?= h(fmt_d($cur['starts'])) ?> a <?= h(fmt_d($cur['ends'])) ?><?= $cur['game_date'] ? ' · Data no jogo: ' . h($cur['game_date']) : '' ?></p>
      <a class="btn ghost" href="jogos.php?r=<?= (int)$cur['id'] ?>">Ver jogos da rodada</a>
    </div>
    <?php endif ?>
    <div class="card"><h2>Últimos resultados</h2>
      <div class="matches"><?php foreach ($recent as $m) echo match_card($m, true) ?></div>
      <?php if (!$recent): ?><p class="muted">Nenhum jogo disputado ainda.</p><?php endif ?>
    </div>
  </div>
</div>
<?php page_foot();
