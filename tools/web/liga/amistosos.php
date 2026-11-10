<?php
/* Amistosos: desafiar, aceitar e iniciar (inc/amistosos.php). Não contam para nada. */
require __DIR__ . '/inc/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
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
/* Um amistoso = a ida (leg 1) com a volta junto. */
$rows = $fc ? all('SELECT * FROM matches WHERE comp_id = ? AND leg = 1 ORDER BY id DESC LIMIT 200', [$fc['id']]) : [];
$legs = [];
if ($fc) foreach (all('SELECT * FROM matches WHERE comp_id = ? ORDER BY leg, id', [$fc['id']]) as $x) $legs[$x['tie']][] = $x;
/* a situação do amistoso: a do primeiro jogo ainda por jogar, ou "done" (jogado) / "cancelled" */
$state = function (array $m) use ($legs): string {
    $played = false;
    foreach ($legs[$m['tie']] ?? [$m] as $l) {
        if (in_array($l['status'], PLAYED, true)) { $played = true; continue; }
        if ($l['status'] !== 'cancelled') return $l['status'];
    }
    return $played ? 'done' : 'cancelled';
};
$mine = array_filter($rows, fn($m) => $t && in_array($t, [(int)$m['home_id'], (int)$m['away_id']], true) && in_array($state($m), ['challenge', 'pending', 'scheduled'], true));
$open = array_filter($rows, fn($m) => $state($m) === 'scheduled');
$done = array_filter($rows, fn($m) => $state($m) === 'done');
$coaches = all('SELECT DISTINCT t.id, t.name FROM teams t JOIN users u ON u.team_id = t.id ORDER BY t.name');

page_head('Amistosos', current_comp(), 'amistosos.php');

/* Um amistoso numa linha: os dois jogos, a situação e o que dá para fazer. */
$row = function (array $m) use ($t, $tb, $legs, $fc): string {
    $ls = $legs[$m['tie']] ?? [$m];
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
        <a class="btn small<?= $me_in ? ' green' : ' ghost' ?>" href="jogo.php?id=<?= (int)$first['id'] ?>"><?= $me_in ? 'Entrar no jogo ›' : 'Ver ›' ?></a>
      <?php else: ?>
        <span class="badge <?= $first['status'] === 'cancelled' ? 'gray' : 'green' ?>"><?= h(STATUS[$first['status']] ?? $first['status']) ?></span>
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
  e os dois veem o aviso no topo do site. Se ninguém começar a partida em <?= room_cfg('host_window_min') ?> minutos, o jogo fecha e volta para "a iniciar".</p>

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
    <div class="card"><h2>Últimos resultados</h2>
      <?php if (!$done): ?><p class="muted">Nenhum amistoso jogado ainda.</p><?php endif ?>
      <?php foreach (array_slice($done, 0, 30) as $m) echo $row($m) ?>
    </div>
  </div>
</div>
<?php page_foot();
