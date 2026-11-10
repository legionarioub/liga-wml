<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_mod();

/* Download da tática salva no pedido de VAR (a pasta uploads/var é fechada para o público). */
if (isset($_GET['dl'])) {
    $v = one('SELECT * FROM vars WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
    $f = $v && $v['file'] ? realpath(__DIR__ . '/../' . $v['file']) : false;
    $root = realpath(__DIR__ . '/../uploads/var');
    if (!$f || !$root || !str_starts_with($f, $root)) { http_response_code(404); exit('Arquivo não encontrado.'); }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="var' . (int)$v['id'] . '-' . basename($f) . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

/* As táticas que o mediador salvou no pontapé inicial (api/tactic.php). */
if (isset($_GET['tct'])) {
    $mid = (int)($_GET['m'] ?? 0);
    $side = ($_GET['side'] ?? '') === 'away' ? 'away' : 'home';
    $f = __DIR__ . "/../uploads/var/$mid/mediador-$side.tct";
    if (!is_file($f)) { http_response_code(404); exit('Arquivo não encontrado.'); }
    $m = one('SELECT * FROM matches WHERE id = ?', [$mid]);
    $t = team((int)($side === 'home' ? $m['home_id'] : $m['away_id']));
    $name = preg_replace('/[^A-Za-z0-9]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', $t['name'] ?? $side)) . "_jogo$mid.tct";
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    readfile($f);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $v = one('SELECT * FROM vars WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
    if ($v) {
        upd('vars', ['status' => $_POST['status'] === 'open' ? 'open' : 'closed', 'decision' => trim($_POST['decision'] ?? '') ?: null], 'id = ?', [$v['id']]);
        logmsg((int)$v['match_id'], 'VAR: ' . (trim($_POST['decision'] ?? '') ?: 'atualizado'));
        flash('VAR atualizado. Para dar WO, ajuste a situação na página do jogo.');
    }
    redirect('admin/var.php');
}

page_head('VAR', current_comp());
admin_nav('var.php');
$tb = teams_by_id();
$vars = all('SELECT v.*, m.home_id, m.away_id FROM vars v JOIN matches m ON m.id = v.match_id ORDER BY v.status = \'open\' DESC, v.id DESC LIMIT 100');
?>
<h1>Pedidos de VAR</h1>
<p class="muted">Quando um técnico pede VAR (no jogo ou na página do jogo), o mediador salva na hora a tática que o adversário está usando na partida
  e manda para cá. Baixe, compare com as táticas cadastradas do time (Painel → Táticas) e decida (ex.: WO por tática modificada).</p>
<div class="grid-auto">
<?php foreach ($vars as $v): ?>
  <div class="card">
    <h3><a href="../jogo.php?id=<?= (int)$v['match_id'] ?>"><?= h($tb[$v['home_id']]['name'] ?? '') ?> x <?= h($tb[$v['away_id']]['name'] ?? '') ?></a></h3>
    <p><span class="badge <?= $v['status'] === 'open' ? 'amber' : 'green' ?>"><?= $v['status'] === 'open' ? 'Em aberto' : 'Decidido' ?></span>
      Pedido por <b><?= h($tb[$v['team_id']]['name'] ?? '') ?></b> · <?= h(fmt_dt($v['created'])) ?></p>
    <?php if ($v['note']): ?><p class="note"><?= nl2br(h($v['note'])) ?></p><?php endif ?>
    <?php if ($v['file']): ?><p><a class="btn ghost small" href="?id=<?= (int)$v['id'] ?>&dl=1">⬇ Tática de <?= h($tb[$v['target_team']]['name'] ?? '?') ?></a></p>
    <?php else: ?><p class="muted"><?= $v['tct_at'] ? 'O mediador não pegou a tática: a partida não estava em andamento.' : '⏳ Esperando o mediador salvar a tática.' ?></p><?php endif ?>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
      <label>Decisão<textarea name="decision" rows="2"><?= h($v['decision']) ?></textarea></label>
      <div class="btns"><button class="btn" name="status" value="closed">Fechar com esta decisão</button><button class="btn ghost" name="status" value="open">Manter aberto</button></div>
    </form>
  </div>
<?php endforeach ?>
<?php if (!$vars): ?><p class="muted">Nenhum pedido.</p><?php endif ?>
</div>
<?php page_foot();
