<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $u = require_login();
    $p = one('SELECT * FROM polls WHERE id = ?', [(int)($_POST['poll'] ?? 0)]);
    $opts = $p ? json_decode($p['options'], true) : [];
    $c = (int)($_POST['choice'] ?? -1);
    if (!$p || !isset($opts[$c])) flash('Opção inválida.', 'err');
    elseif ($p['closes'] && ts($p['closes']) < time()) flash('Votação encerrada.', 'err');
    else {
        q('DELETE FROM votes WHERE poll_id = ? AND user_id = ?', [$p['id'], $u['id']]);
        ins('votes', ['poll_id' => $p['id'], 'user_id' => $u['id'], 'choice' => $c]);
        flash('Voto registrado.');
    }
    redirect('rankings.php#v' . (int)($p['id'] ?? 0));
}

page_head('Rankings e votações', $comp, 'rankings.php');
$tb = teams_by_id();
$cid = $comp['id'];
$rank = fn(string $types) => all("SELECT e.player, e.team_id, COUNT(*) n FROM events e JOIN matches m ON m.id = e.match_id
    WHERE m.comp_id = ? AND e.type IN ($types) AND m.status IN ('preliminary','approved') GROUP BY e.player, e.team_id ORDER BY n DESC, e.player LIMIT 20", [$cid]);
$scorers = $rank("'goal','pen'");
$assists = [];
foreach (player_stats([$cid]) as $tid => $ps) foreach ($ps as $pl => $x) if ($x['a']) $assists[] = ['player' => $pl, 'team_id' => $tid, 'n' => $x['a']];
usort($assists, fn($a, $b) => [$b['n'], $a['player']] <=> [$a['n'], $b['player']]);
$assists = array_slice($assists, 0, 20);
$yellows = $rank("'yellow'");
$reds = $rank("'red'");
$injured = all("SELECT e.*, m.finished_at FROM events e JOIN matches m ON m.id = e.match_id WHERE m.comp_id = ? AND e.type = 'injury'
                AND m.status IN ('preliminary','approved') ORDER BY m.finished_at DESC LIMIT 15", [$cid]);
$sus = suspensions($comp);
$polls = all('SELECT * FROM polls WHERE comp_id = ? OR comp_id IS NULL ORDER BY id DESC', [$cid]);
$attack = $defense = [];
foreach (standings($comp) as $rows) foreach ($rows as $r) { $attack[] = $r; $defense[] = $r; }
usort($attack, fn($a, $b) => $b['gp'] <=> $a['gp']);
usort($defense, fn($a, $b) => [$a['gc'], -$a['j']] <=> [$b['gc'], -$b['j']]);

function rank_list(array $rows, array $tb, string $unit, string $empty): void
{
    echo '<ul class="list">';
    foreach ($rows as $i => $r) {
        $t = $tb[$r['team_id']] ?? null;
        echo '<li><span class="n">' . ($i + 1) . '</span>' . team_logo($t, 28) . '<span class="grow">' . h($r['player']) . '<br><small>' . h($t['name'] ?? '') .
             '</small></span><span class="num">' . (int)$r['n'] . '</span><small>' . h($unit) . '</small></li>';
    }
    if (!$rows) echo '<li class="muted">' . h($empty) . '</li>';
    echo '</ul>';
}
?>
<h1>Rankings e votações</h1>
<div class="grid-auto">
  <div class="card"><h2>Suspensos</h2>
    <ul class="list">
    <?php $any = false; foreach ($sus as $tid => $x) foreach ($x['suspended'] ?? [] as $p): $any = true; ?>
      <li><?= team_logo($tb[$tid] ?? null, 28) ?><span class="grow"><?= h($p['player']) ?><br><small><?= h($tb[$tid]['name'] ?? '') ?> · <?= h($p['why']) ?></small></span><span class="badge red"><?= $p['games'] ?> jogo(s)</span></li>
    <?php endforeach ?>
    <?php if (!$any): ?><li class="muted">Ninguém suspenso.</li><?php endif ?>
    </ul>
  </div>
  <div class="card"><h2>Pendurados</h2>
    <p class="muted">Mais um amarelo e o jogador cumpre suspensão (<?= (int)comp_settings($comp)['yellow_limit'] ?> amarelos = 1 jogo).</p>
    <ul class="list">
    <?php $lim = (int)comp_settings($comp)['yellow_limit']; $any = false;
      foreach ($sus as $tid => $x) foreach ($x['yellows'] ?? [] as $p): if ($p['yellow'] + 1 < $lim) continue; $any = true; ?>
      <li><?= team_logo($tb[$tid] ?? null, 28) ?><span class="grow"><?= h($p['player']) ?><br><small><?= h($tb[$tid]['name'] ?? '') ?></small></span><span class="badge amber"><?= (int)$p['yellow'] ?> 🟨</span></li>
    <?php endforeach ?>
    <?php if (!$any): ?><li class="muted">Ninguém pendurado.</li><?php endif ?>
    </ul>
  </div>
  <div class="card"><h2>Artilharia</h2><?php rank_list($scorers, $tb, 'gols', 'Sem gols registrados ainda.') ?></div>
  <div class="card"><h2>Assistências</h2><?php rank_list($assists, $tb, 'assist.', 'Sem assistências registradas.') ?></div>
  <div class="card"><h2>Cartões amarelos</h2><?php rank_list($yellows, $tb, '🟨', 'Sem cartões.') ?></div>
  <div class="card"><h2>Cartões vermelhos</h2><?php rank_list($reds, $tb, '🟥', 'Sem expulsões.') ?></div>
  <div class="card"><h2>Lesionados</h2>
    <ul class="list"><?php foreach ($injured as $e): ?>
      <li><?= team_logo($tb[$e['team_id']] ?? null, 28) ?><span class="grow"><?= h($e['player']) ?><br><small><?= h($tb[$e['team_id']]['name'] ?? '') ?><?= $e['info'] ? ' · ' . h($e['info']) : '' ?></small></span><small><?= h(fmt_d($e['finished_at'])) ?></small></li>
    <?php endforeach ?><?php if (!$injured): ?><li class="muted">Sem lesões registradas.</li><?php endif ?></ul>
  </div>
  <div class="card"><h2>Melhor ataque</h2>
    <ul class="list"><?php foreach (array_slice($attack, 0, 5) as $i => $r): ?><li><span class="n"><?= $i + 1 ?></span><?= team_logo($tb[$r['team_id']], 28) ?><span class="grow"><?= h($tb[$r['team_id']]['name']) ?></span><span class="num"><?= $r['gp'] ?></span><small>gols</small></li><?php endforeach ?></ul>
  </div>
  <div class="card"><h2>Melhor defesa</h2>
    <ul class="list"><?php foreach (array_slice($defense, 0, 5) as $i => $r): ?><li><span class="n"><?= $i + 1 ?></span><?= team_logo($tb[$r['team_id']], 28) ?><span class="grow"><?= h($tb[$r['team_id']]['name']) ?></span><span class="num"><?= $r['gc'] ?></span><small>sofridos</small></li><?php endforeach ?></ul>
  </div>
</div>

<h1 style="margin-top:10px">Votações</h1>
<?php if (!$polls): ?><p class="muted">Nenhuma votação aberta. A moderação cria em Painel → Votações.</p><?php endif ?>
<div class="grid-auto">
<?php foreach ($polls as $p):
    $opts = json_decode($p['options'], true) ?: [];
    $counts = array_fill(0, count($opts), 0);
    foreach (all('SELECT choice, COUNT(*) n FROM votes WHERE poll_id = ? GROUP BY choice', [$p['id']]) as $v) $counts[$v['choice']] = (int)$v['n'];
    $total = max(1, array_sum($counts));
    $mine = me() ? val('SELECT choice FROM votes WHERE poll_id = ? AND user_id = ?', [$p['id'], me()['id']]) : null;
    $open = !$p['closes'] || ts($p['closes']) >= time(); ?>
  <div class="card" id="v<?= (int)$p['id'] ?>"><h2><?= h($p['title']) ?></h2>
    <p class="muted"><?= $open ? ($p['closes'] ? 'Encerra ' . h(fmt_dt($p['closes'])) : 'Aberta') : 'Encerrada' ?> · <?= array_sum($counts) ?> voto(s)</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="poll" value="<?= (int)$p['id'] ?>">
      <?php foreach ($opts as $i => $o): ?>
        <div class="poll-opt">
          <?php if ($open && me()): ?><input type="radio" name="choice" value="<?= $i ?>" <?= $mine !== null && (int)$mine === $i ? 'checked' : '' ?> onchange="this.form.submit()"><?php endif ?>
          <span style="flex:0 0 40%"><?= h($o) ?></span><span class="bar"><i style="width:<?= round(100 * $counts[$i] / $total) ?>%"></i></span><small><?= round(100 * $counts[$i] / $total) ?>%</small>
        </div>
      <?php endforeach ?>
    </form>
    <?php if ($open && !me()): ?><p class="muted"><a href="login.php">Entre</a> para votar.</p><?php endif ?>
  </div>
<?php endforeach ?>
</div>
<?php page_foot();
