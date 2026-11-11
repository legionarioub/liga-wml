<?php
/* Sala pública de um jogo aberto agora pelo administrador (jogo.php → Moderação → Abrir agora por 1 hora). Quem tem o
 * link escolhe o time dele e entra no jogo sem login: o cliente da liga recebe a chave "q<CHAVE>-<time>" (quick_guest,
 * inc/match_actions.php), que vale como o técnico desse time só neste jogo. */
require __DIR__ . '/inc/layout.php';

$key = preg_replace('/[^0-9a-f]/', '', (string)($_GET['k'] ?? ''));
$m = strlen($key) === 32 ? one('SELECT * FROM matches WHERE quick_key = ? ORDER BY leg LIMIT 1', [$key]) : null;
$comp = $m ? one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]) : null;
if (!$m || !$comp) {
    page_head('Sala do jogo');
    echo '<div class="card"><h1>Link inválido</h1><p class="muted">Este link de sala não existe. Peça um novo ao administrador.</p></div>';
    page_foot();
    exit;
}
$home = team((int)$m['home_id']);
$away = team((int)$m['away_id']);
$cookie = 'sala_' . substr($key, 0, 12);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $t = (int)($_POST['team'] ?? 0);
    if (in_array($t, [(int)$home['id'], (int)$away['id']], true)) setcookie($cookie, (string)$t, time() + 86400 * 7, base_url());
    elseif (isset($_POST['clear'])) setcookie($cookie, '', time() - 3600, base_url());
    redirect('sala.php?k=' . $key);
}
$mine = (int)($_COOKIE[$cookie] ?? 0);
if (!in_array($mine, [(int)$home['id'], (int)$away['id']], true)) $mine = 0;
$st = match_state($m, $comp);
$until = $m['quick_until'] ? ts($m['quick_until']) : 0;
$played = in_array($m['status'], PLAYED, true);
$active = $m['status'] === 'scheduled' && $until && time() < $until;
page_head('Sala do jogo', $comp);
?>
<div class="card match-head">
  <p class="muted" style="text-align:center"><?= h($comp['name']) ?> · sala aberta pelo administrador</p>
  <h1 style="text-align:center"><?= h($home['name']) ?> <span class="muted">x</span> <?= h($away['name']) ?></h1>
  <?php if ($played): ?><p style="text-align:center;font-size:1.6rem"><b><?= (int)$m['hg'] ?> x <?= (int)$m['ag'] ?></b></p><?php endif ?>
</div>

<?php if ($played): ?>
  <div class="card"><p>Jogo terminado. Placar, súmula e prints da partida: <a class="btn" href="jogo.php?id=<?= (int)$m['id'] ?>">ver o jogo</a></p></div>
<?php elseif (!$active): ?>
  <div class="card"><p class="note warn">Esta sala não está aberta agora<?= $until ? ' (ficou aberta até ' . date('d/m H:i', $until) . ')' : '' ?>. Fale com o administrador.</p>
    <p><a href="jogo.php?id=<?= (int)$m['id'] ?>">Página do jogo</a></p></div>
<?php elseif (!$mine): ?>
  <div class="card"><h2>Qual é o seu time?</h2>
    <form method="post" class="stack">
      <label>Eu sou o técnico do
        <select name="team" required><option value="">— escolha —</option>
          <option value="<?= (int)$home['id'] ?>"><?= h($home['name']) ?></option>
          <option value="<?= (int)$away['id'] ?>"><?= h($away['name']) ?></option>
        </select></label>
      <button class="btn big green">Continuar</button>
    </form>
  </div>
<?php else: ?>
  <div class="card"><h2>Sala do jogo — você é o <?= h(($mine === (int)$home['id'] ? $home : $away)['name']) ?></h2>
    <p class="note warn">⏱ O jogo fica aberto até <b><?= date('H:i', $until) ?></b>
      (<span class="countdown" data-until="<?= $until ?>" data-done="acabou" data-reload="1"></span>). Às <?= date('H:i', $until) ?> o host fecha, terminado ou não.</p>
    <?php if ($m['interrupt_req']): ?>
      <p class="note warn">O mediador está encerrando a partida.</p>
    <?php elseif (!room_ready($m)): ?>
      <p class="note warn">⏳ O mediador está preparando o jogo no servidor (1 a 3 minutos). <b>Ainda não dá para entrar</b>: o botão aparece aqui quando o jogo estiver aberto. Esta página se atualiza sozinha.</p>
      <meta http-equiv="refresh" content="15">
    <?php else: $ra = room_addr($m); ?>
      <?php if ($st['phase'] === 'live'): ?><p class="note ok">⚽ Partida em andamento<?= !empty($st['live']['minute']) ? ' — ' . (int)$st['live']['minute'] . "'" : '' ?>.</p><?php endif ?>
      <p><a class="btn big green" href="<?= h(cfg('client_url')) ?>?m=<?= (int)$m['id'] ?>&t=q<?= h($key) ?>-<?= $mine ?>" target="_blank" rel="noopener">▶ Entrar no jogo</a></p>
      <p class="note">No navegador (botão acima): Jogo em Rede → Juntar-se → digite <b class="addr"><?= h($ra['web']) ?></b>.</p>
      <?php if ($ra['radmin']): ?><p class="note">Pelo CM do seu PC: ligue o Radmin VPN e entre no jogo de rede do endereço <b><?= h($ra['radmin']) ?></b>.
        No jogo: Adicionar Treinador → seu nome → nacionalidade → seu time → Assumir Controlo → Terminar.</p><?php endif ?>
      <meta http-equiv="refresh" content="60">
    <?php endif ?>
    <h3>Presentes</h3>
    <ul class="list">
      <?php foreach ($st['present'] as $tid => $p): ?><li>✅ <?= h(team((int)$tid)['name']) ?></li><?php endforeach ?>
      <?php if (!$st['present']): ?><li class="muted">Ninguém na sala ainda.</li><?php endif ?>
    </ul>
    <form method="post" style="margin-top:10px"><button class="btn ghost small" name="clear" value="1">Não sou deste time</button></form>
    <p class="muted">Depois do jogo, o resultado, a súmula e os prints ficam em <a href="jogo.php?id=<?= (int)$m['id'] ?>">página do jogo</a>.</p>
  </div>
<?php endif ?>
<?php page_foot();
