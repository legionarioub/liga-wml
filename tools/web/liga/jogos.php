<?php
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
$rounds = all('SELECT * FROM rounds WHERE comp_id = ? ORDER BY num', [$comp['id']]);
$rid = (int)($_GET['r'] ?? 0);
$round = null;
foreach ($rounds as $r) if ((int)$r['id'] === $rid) $round = $r;
if (!$round) foreach ($rounds as $r) if (ts($r['ends']) >= time()) { $round = $r; break; }
$round ??= end($rounds) ?: null;
/* A moderação muda a semana da rodada (segunda a domingo) direto daqui. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_admin() && $round) {   /* mudar o calendário: só o administrador */
    check_csrf();
    $w = week_of((string)($_POST['week'] ?? ''));
    if ($w) {
        /* quantos dias a rodada andou; marcadas, as rodadas seguintes e/ou as anteriores andam o mesmo tanto */
        $days = (int)round((strtotime($w['starts']) - strtotime(substr((string)$round['starts'], 0, 10))) / 86400);
        $next = !empty($_POST['next']); $prev = !empty($_POST['prev']);
        $shift = fn(string $d) => (new DateTime($d))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d H:i:s');
        $n = 0;
        if ($days) foreach ($rounds as $r) {
            if ((int)$r['id'] === (int)$round['id'] || !(((int)$r['num'] > (int)$round['num'] && $next) || ((int)$r['num'] < (int)$round['num'] && $prev))) continue;
            upd('rounds', ['starts' => $shift($r['starts']), 'ends' => $shift($r['ends'])], 'id = ?', [$r['id']]);
            $n++;
        }
        upd('rounds', $w, 'id = ?', [$round['id']]);
        if ($prev && $days) {   /* o início da competição anda junto */
            $s = comp_settings($comp);
            $s['start'] = substr($shift($s['start'] . ' 00:00:00'), 0, 10);
            upd('comps', ['settings' => json_encode($s)], 'id = ?', [$comp['id']]);
        }
        $msg = $round['title'] . ': ' . date('d/m', strtotime($w['starts'])) . ' a ' . date('d/m', strtotime($w['ends']))
            . ($n ? " · mais $n rodada(s) " . ($days > 0 ? 'avançaram' : 'recuaram') . ' ' . abs($days) . ' dia(s)' : '');
        logmsg(null, 'Moderação: ' . $comp['name'] . ' · ' . $msg);
        flash($msg . '.');
    } else flash('Escolha um dia.', 'err');
    redirect('jogos.php?r=' . (int)$round['id']);
}
page_head('Jogos', $comp, 'jogos.php');
?>
<h1>Jogos</h1>
<?php if (!$round): ?><p class="muted">Sem rodadas criadas.</p><?php page_foot(); exit; endif ?>
<form class="round-nav" method="get">
  <?php $i = array_search($round, $rounds, true); ?>
  <?php if ($i > 0): ?><a class="btn ghost small" href="?r=<?= (int)$rounds[$i - 1]['id'] ?>">‹</a><?php endif ?>
  <select name="r" onchange="this.form.submit()">
    <?php foreach ($rounds as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $r === $round ? 'selected' : '' ?>><?= h($r['title']) ?></option><?php endforeach ?>
  </select>
  <?php if ($i < count($rounds) - 1): ?><a class="btn ghost small" href="?r=<?= (int)$rounds[$i + 1]['id'] ?>">›</a><?php endif ?>
  <span class="muted">Prazo <?= h(fmt_d($round['starts'])) ?> a <?= h(fmt_d($round['ends'])) ?><?= $round['game_date'] ? ' · data no jogo ' . h($round['game_date']) : '' ?></span>
</form>
<?php if (is_admin()): ?>
  <form method="post" class="row round-week"><?= csrf_field() ?>
    <label>Moderação: semana desta rodada (qualquer dia; vai de segunda a domingo)<input type="date" name="week" value="<?= h(substr((string)$round['starts'], 0, 10)) ?>"></label>
    <div style="display:flex;flex-direction:column;gap:4px;flex:0 0 auto">
    <label style="display:flex;gap:6px;align-items:center;flex:0 0 auto"><input type="checkbox" name="next" value="1"> as rodadas seguintes andam junto</label>
    <label style="display:flex;gap:6px;align-items:center;flex:0 0 auto"><input type="checkbox" name="prev" value="1"> as rodadas anteriores andam junto</label></div>
    <button class="btn ghost small" style="flex:0 0 auto" data-confirm="Mudar a semana desta rodada (e das marcadas)? Jogos já marcados continuam marcados.">Mudar semana</button>
  </form>
<?php endif ?>
<?php $ms = all('SELECT m.* FROM matches m WHERE m.round_id = ? ORDER BY (m.num + 0), m.id', [$round['id']]); ?>
<div class="grid-auto"><?php foreach ($ms as $m) echo match_card($m) ?></div>
<?php page_foot();
