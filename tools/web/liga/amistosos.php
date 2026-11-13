<?php
/* Amistosos: desafiar, aceitar e iniciar (inc/amistosos.php). Não contam para nada. */
require __DIR__ . '/inc/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (($_POST['act'] ?? '') === 'f_prints' && is_admin()) {
        kv_set('friendly_prints', !empty($_POST['on']) ? '1' : '0');
        flash(!empty($_POST['on']) ? 'Prints dos amistosos ligados: o mediador tira, guarda e mostra na página do jogo.' : 'Prints dos amistosos desligados: o mediador não tira nem guarda, e os já guardados não aparecem.');
        redirect('amistosos.php');
    }
    try {
        $msg = friendly_action($_POST['act'] ?? '', $_POST);
        if (!empty($_POST['id'])) copa_sync((int)$_POST['id']);
        flash($msg);
    } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
    redirect('amistosos.php');
}

friendly_expire();
$fc = friendly_comp(false);
$t = my_team();
$tb = teams_by_id();
/* Os amistosos de todas as temporadas; um amistoso = a ida (leg 1) com a volta junto. */
$fcs = [];
foreach (all("SELECT c.*, s.name season FROM comps c LEFT JOIN seasons s ON s.id = c.season_id WHERE c.format = 'amistoso' ORDER BY c.id DESC") as $c) $fcs[(int)$c['id']] = $c;
$in = $fcs ? implode(',', array_keys($fcs)) : '0';
$rows = all("SELECT * FROM matches WHERE comp_id IN ($in) AND leg = 1 ORDER BY id DESC");
$legs = [];
foreach (all("SELECT * FROM matches WHERE comp_id IN ($in) ORDER BY leg, id") as $x) $legs[$x['comp_id'] . '|' . $x['tie']][] = $x;
$lg = fn(array $m) => $legs[$m['comp_id'] . '|' . $m['tie']] ?? [$m];
/* a situação do amistoso: a do primeiro jogo ainda por jogar, ou "done" (jogado) / "cancelled" */
$state = function (array $m) use ($lg): string {
    $played = false;
    foreach ($lg($m) as $l) {
        if (in_array($l['status'], PLAYED, true)) { $played = true; continue; }
        if ($l['status'] !== 'cancelled') return $l['status'];
    }
    return $played ? 'done' : 'cancelled';
};
$mine = array_filter($rows, fn($m) => $t && in_array($t, [(int)$m['home_id'], (int)$m['away_id']], true) && in_array($state($m), ['challenge', 'pending', 'scheduled'], true));
$open = array_filter($rows, fn($m) => $state($m) === 'scheduled');
/* Filtros da lista: time, adversário, situação, temporada. */
$f = ['time' => (int)($_GET['time'] ?? 0), 'vs' => (int)($_GET['vs'] ?? 0), 'st' => (string)($_GET['st'] ?? ''), 'temp' => (int)($_GET['temp'] ?? 0)];
$has = fn(array $m, int $x) => in_array($x, [(int)$m['home_id'], (int)$m['away_id']], true);
$list = array_values(array_filter($rows, function ($m) use ($f, $has, $state, $fcs) {
    if ($f['time'] && !$has($m, $f['time'])) return false;
    if ($f['vs'] && !$has($m, $f['vs'])) return false;
    if ($f['temp'] && (int)($fcs[(int)$m['comp_id']]['season_id'] ?? 0) !== $f['temp']) return false;
    $s = $state($m);
    return match ($f['st']) { 'done' => $s === 'done', 'open' => in_array($s, ['challenge', 'pending', 'scheduled'], true), 'cancelled' => $s === 'cancelled', default => $s !== 'cancelled' };
}));
$teams_fr = [];
foreach ($rows as $m) foreach ([(int)$m['home_id'], (int)$m['away_id']] as $x) $teams_fr[$x] = $tb[$x]['name'] ?? '';
asort($teams_fr);
$seasons_fr = [];
foreach ($fcs as $c) if ($c['season_id']) $seasons_fr[(int)$c['season_id']] = $c['season'];
$coaches = all('SELECT DISTINCT t.id, t.name FROM teams t JOIN users u ON u.team_id = t.id ORDER BY t.name');

page_head('Amistosos', current_comp(), 'amistosos.php');

/* Um amistoso numa linha: os dois jogos, a situação e o que dá para fazer. */
$row = function (array $m) use ($t, $tb, $lg, $fcs): string {
    $ls = $lg($m);
    $fc = $fcs[(int)$m['comp_id']] ?? null;
    $first = null;
    foreach ($ls as $l) if (!in_array($l['status'], PLAYED, true) && $l['status'] !== 'cancelled') { $first = $l; break; }
    $first ??= $m;
    $me_in = $t && in_array($t, [(int)$m['home_id'], (int)$m['away_id']], true);
    $opp = $me_in ? ((int)$m['home_id'] === $t ? (int)$m['away_id'] : (int)$m['home_id']) : 0;
    ob_start(); ?>

  <div class="friendly">
    <div class="fr-legs">
      <?php foreach ($ls as $l): ?><a href="jogo.php?id=<?= (int)$l['id'] ?>"><small><?= (int)$l['leg'] === 1 ? 'Ida' : 'Volta' ?></small>
        <?= team_logo($tb[$l['home_id']] ?? null, 22) ?> <b><?= h($tb[$l['home_id']]['name'] ?? '') ?></b>
        <?= in_array($l['status'], PLAYED, true) && $l['hg'] !== null ? '<b class="sc">' . (int)$l['hg'] . ' x ' . (int)$l['ag'] . '</b>' : ' x ' ?>
        <b><?= h($tb[$l['away_id']]['name'] ?? '') ?></b> <?= team_logo($tb[$l['away_id']] ?? null, 22) ?></a><?php endforeach ?>
      <?php $pl = array_filter($ls, fn($l) => in_array($l['status'], PLAYED, true)); if ($pl): $ag = copa_aggregate($ls); $i = 0; ?>
        <span class="fr-sum muted"><?php if (count($pl) === count($ls)): ?>Agregado: <?php foreach ($ag as $tid => $g): ?><?= $i++ ? ' x ' : '' ?><?= h($tb[$tid]['name'] ?? '') ?> <b><?= (int)$g ?></b><?php endforeach ?> · <?php endif ?>
          <?= h(fmt_dt(max(array_column($pl, 'finished_at')))) ?><?= count($fcs) > 1 && $fc ? ' · ' . h($fc['season'] ?? '') : '' ?></span>
      <?php endif ?>
    </div>
    <div class="fr-act">
      <?php if ($first['status'] === 'challenge'): ?>
        <?php if ($me_in && (int)$first['prop_team'] !== $t): ?>
          <span class="badge amber">Desafio para você</span>
          <form method="post" class="btns"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$first['id'] ?>">
            <button class="btn green small" name="act" value="f_accept">Aceitar</button>
            <button class="btn ghost small" name="act" value="f_cancel" data-confirm="Recusar o desafio?">Recusar</button></form>
        <?php else: ?>
          <span class="badge amber">Esperando aceitar</span>
          <?php if ($me_in): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$first['id'] ?>">
            <button class="btn ghost small" name="act" value="f_cancel" data-confirm="Cancelar o desafio?">Cancelar</button></form><?php endif ?>
        <?php endif ?>
      <?php elseif ($first['status'] === 'pending'): ?>
        <span class="badge gray">Aceito · a iniciar</span>
        <?php if ($me_in): ?><form method="post" class="btns"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$first['id'] ?>">
          <button class="btn green small" name="act" value="f_start" data-confirm="Iniciar o amistoso agora? O jogo abre em instantes e o adversário é avisado no site.">▶ Iniciar</button>
          <button class="btn ghost small" name="act" value="f_cancel" data-confirm="Cancelar o amistoso?">Cancelar</button></form><?php endif ?>
      <?php elseif ($first['status'] === 'scheduled'): $st = match_state($first, $fc); ?>
        <span class="badge blue"><?= $st['phase'] === 'live' ? 'Em andamento' : ($st['phase'] === 'paused' ? 'Pausado' : 'Aberto: entrem!') ?></span>
        <?php if ($me_in): ?><a class="btn small green" href="jogo.php?id=<?= (int)$first['id'] ?>#sala">▶ Entrar no jogo</a>
        <?php else: ?><a class="btn small red" href="aovivo.php?id=<?= (int)$first['id'] ?>">📺 Assistir ao vivo</a><?php endif ?>
      <?php else: ?>
        <span class="badge <?= $first['status'] === 'cancelled' ? 'gray' : 'green' ?>"><?= $first['status'] === 'cancelled' ? 'Cancelado' : 'Jogado' ?></span>
      <?php endif ?>
      <?php if ($me_in && in_array($first['status'], ['challenge', 'pending', 'scheduled'], true) && ($wa = wa_link(team_coach($opp), 'Amistoso no site da liga: ' . base_url() . 'jogo.php?id=' . (int)$first['id']))): ?>
        <a class="btn ghost small" href="<?= h($wa) ?>" target="_blank" rel="noopener">WhatsApp</a>
      <?php endif ?>
    </div>
  </div>
<?php return ob_get_clean();
};
?>
<h1>Amistosos</h1>
<p class="muted">Fora da liga: amistoso não conta para classificação, estatísticas, suspensões nem ranking. São dois jogos (ida e volta) no mesmo save,
  como na copa. Não tem horário: desafie, o outro aceita, e quando os dois estiverem prontos qualquer um clica em <b>Iniciar</b>. O jogo abre na hora
  e os dois veem o aviso no topo do site. Depois de iniciado, vocês têm <b><?= FRIENDLY_MIN ?> minutos</b> para jogar ida e volta: aí o jogo fecha,
  terminado ou não (o que não terminou volta para "a iniciar"). O resultado não passa pela moderação; as estatísticas e os prints ficam na página do jogo.</p>
<?php if (is_admin()): $pon = friendly_prints_on(); ?>
  <form method="post" class="card" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;border:2px solid #f0c040"><?= csrf_field() ?>
    <input type="hidden" name="act" value="f_prints"><input type="hidden" name="on" value="<?= $pon ? '' : '1' ?>">
    <span><b>Prints dos amistosos:</b> <?= $pon ? '<span class="badge green">ligados</span> o mediador tira, guarda e mostra na página do jogo' : '<span class="badge gray">desligados</span> não tira nem guarda (os já guardados ficam escondidos)' ?></span>
    <button class="btn small <?= $pon ? 'ghost' : 'green' ?>"><?= $pon ? 'Desligar' : 'Ligar' ?></button>
    <small class="muted">Só o administrador vê isto.</small>
  </form>
<?php endif ?>

<div class="grid2">
  <div>
    <?php if ($t): ?>
    <div class="card"><h2>Desafiar</h2>
      <form method="post" class="row" style="align-items:end"><?= csrf_field() ?>
        <label>Adversário<select name="team" required><option value="">Escolha o time…</option>
          <?php foreach ($coaches as $c): if ((int)$c['id'] === $t) continue; ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach ?>
        </select></label>
        <button class="btn" name="act" value="f_challenge" style="flex:0 0 auto">Desafiar</button>
      </form>
      <p class="muted">Seu time manda na ida; a volta é na casa do adversário.</p>
    </div>
    <div class="card"><h2>Meus amistosos</h2>
      <?php if (!$mine): ?><p class="muted">Nenhum amistoso em aberto.</p><?php endif ?>
      <?php foreach ($mine as $m) echo $row($m) ?>
    </div>
    <?php elseif (!me()): ?>
      <div class="card"><p><a href="login.php?next=amistosos.php">Entre</a> para desafiar outro time.</p></div>
    <?php else: ?>
      <div class="card"><p class="muted">Sua conta não está ligada a um time.</p></div>
    <?php endif ?>
  </div>
  <div>
    <div class="card"><h2>Abertos agora</h2>
      <?php if (!$open): ?><p class="muted">Nenhum amistoso rolando.</p><?php endif ?>
      <?php foreach ($open as $m) echo $row($m) ?>
    </div>
  </div>
</div>

<div class="card" id="todos"><h2>Todos os amistosos</h2>
  <form method="get" action="amistosos.php#todos" class="row" style="align-items:end;margin-bottom:8px">
    <label>Time<select name="time"><option value="">Todos</option>
      <?php foreach ($teams_fr as $id => $n): ?><option value="<?= $id ?>" <?= $f['time'] === $id ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach ?></select></label>
    <label>Contra<select name="vs"><option value="">Qualquer um</option>
      <?php foreach ($teams_fr as $id => $n): ?><option value="<?= $id ?>" <?= $f['vs'] === $id ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach ?></select></label>
    <label>Situação<select name="st">
      <?php foreach (['' => 'Todos', 'done' => 'Jogados', 'open' => 'Em aberto', 'cancelled' => 'Cancelados/recusados'] as $k => $n): ?><option value="<?= $k ?>" <?= $f['st'] === $k ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach ?></select></label>
    <?php if (count($seasons_fr) > 1): ?><label>Temporada<select name="temp"><option value="">Todas</option>
      <?php foreach ($seasons_fr as $id => $n): ?><option value="<?= $id ?>" <?= $f['temp'] === $id ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach ?></select></label><?php endif ?>
    <button class="btn ghost" style="flex:0 0 auto">Filtrar</button>
    <?php if (array_filter($f)): ?><a class="btn ghost small" href="amistosos.php#todos" style="flex:0 0 auto">Limpar</a><?php endif ?>
  </form>
  <?php $done = array_filter($list, fn($m) => $state($m) === 'done'); if ($f['time'] && $done):
      $w = $d = $l = 0; foreach ($done as $m) { $ag = copa_aggregate($lg($m)); $mine_g = $ag[$f['time']] ?? 0; $oth = array_sum($ag) - $mine_g; $mine_g > $oth ? $w++ : ($mine_g < $oth ? $l++ : $d++); } ?>
    <p class="muted"><?= h($teams_fr[$f['time']] ?? '') ?>: <?= count($done) ?> amistoso(s) jogado(s) · <?= $w ?> vitória(s), <?= $d ?> empate(s), <?= $l ?> derrota(s) no agregado.</p>
  <?php endif ?>
  <?php if (!$list): ?><p class="muted">Nenhum amistoso<?= array_filter($f) ? ' com esses filtros' : ' ainda' ?>.</p><?php endif ?>
  <?php foreach (array_slice($list, 0, 100) as $m) echo $row($m) ?>
  <?php if (count($list) > 100): ?><p class="muted">Mostrando 100 de <?= count($list) ?>. Use os filtros para achar os outros.</p><?php endif ?>
</div>
<?php page_foot();
