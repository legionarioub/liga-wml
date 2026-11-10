<?php
/* Equipe da rodada (montada e publicada pela moderação em Painel → Equipe da rodada; inc/equipe.php). */
require __DIR__ . '/inc/layout.php';

$comp = current_comp();
if (!$comp) redirect('index.php');
$list = all('SELECT w.*, r.title, r.num FROM team_week w JOIN rounds r ON r.id = w.round_id WHERE w.comp_id = ? AND w.published = 1 ORDER BY r.num DESC', [$comp['id']]);
$rid = (int)($_GET['r'] ?? 0);
$w = null;
foreach ($list as $x) if ((int)$x['round_id'] === $rid) $w = $x;
if (!$w && is_mod() && $rid) {   /* a moderação vê o rascunho */
    $w = one('SELECT w.*, r.title, r.num FROM team_week w JOIN rounds r ON r.id = w.round_id WHERE w.round_id = ?', [$rid]);
}
$w ??= $list[0] ?? null;
page_head('Equipe da rodada', $comp, 'equipe-da-rodada.php');
$tb = teams_by_id();
$short = function (string $n): string {   /* "Dave Barnett" → "BARNETT", "Luis Boa Morte" → "BOA MORTE"; um nome só fica inteiro */
    $p = preg_split('/\s+/', trim($n));
    return mb_strtoupper(count($p) > 1 ? implode(' ', array_slice($p, 1)) : $n);
};
$tname = fn($id) => $tb[(int)$id]['name'] ?? '';
?>
<?php if (!$w): ?>
  <h1>Equipe da rodada</h1>
  <p class="muted">Ainda não foi publicada nenhuma equipe da rodada<?= is_mod() ? ' (Painel → Equipe da rodada)' : '' ?>.</p>
<?php page_foot(); exit; endif;
$d = json_decode($w['data'] ?? '', true) ?: [];
$pos = TW_FORMATIONS[$w['formation']] ?? TW_FORMATIONS['4-4-2'];
?>
<form method="get" class="row tw-pick" style="align-items:end">
  <label>Rodada<select name="r" onchange="this.form.submit()">
    <?php foreach ($list as $x): ?><option value="<?= (int)$x['round_id'] ?>" <?= (int)$x['round_id'] === (int)$w['round_id'] ? 'selected' : '' ?>><?= h($x['title']) ?></option><?php endforeach ?>
  </select></label>
  <?php if (!$w['published']): ?><span class="badge amber" style="flex:0 0 auto">Rascunho (só a moderação vê)</span><?php endif ?>
</form>
<div class="tw">
  <div class="tw-head">
    <span class="tw-ed"><?= h($comp['name']) ?></span>
    <h1>EQUIPE DA <?= h(mb_strtoupper(preg_replace('/^\d+[ºª°]?\s*/u', '', $w['title']) ?: 'RODADA')) ?> <b><?= (int)$w['num'] ?></b></h1>
  </div>
  <div class="tw-body">
    <div class="tw-pitch">
      <div class="tw-lines"><i class="mid"></i><i class="circle"></i><i class="pbox pt"></i><i class="pbox pb"></i></div>
      <?php foreach ($pos as $i => [$p, $x, $y]): $s = $d['slots'][$i] ?? []; if (trim((string)($s['name'] ?? '')) === '') continue; ?>
        <div class="tw-pl" style="left:<?= $x ?>%;top:<?= $y ?>%">
          <?= face_or_logo((string)$s['name'], $tb[(int)($s['team_id'] ?? 0)] ?? null, 56) ?>
          <div class="tw-card"><b><?= h($short($s['name'])) ?></b><small><?= h($tname($s['team_id'] ?? 0)) ?></small><em><?= h($s['rating'] ?? '') ?></em></div>
        </div>
      <?php endforeach ?>
      <div class="tw-tac">TÁTICA <b><?= h($w['formation']) ?></b></div>
    </div>
    <div class="tw-side">
      <?php $st = $d['star'] ?? []; if (!empty($st['name'])): ?>
        <div class="tw-box tw-star"><h3>🏆 Jogador da rodada</h3>
          <div class="tw-star-top"><?= face_or_logo((string)$st['name'], $tb[(int)($st['team_id'] ?? 0)] ?? null, 84) ?>
            <div><b><?= h(mb_strtoupper($st['name'])) ?></b><span><?= h($tname($st['team_id'] ?? 0)) ?></span><?php if (!empty($st['pos'])): ?><i><?= h($st['pos']) ?></i><?php endif ?></div></div>
          <div class="tw-nums"><div><small>Nota</small><b><?= h($st['rating'] ?? '') ?></b></div>
            <?php if (($st['stat_label'] ?? '') !== ''): ?><div><small><?= h($st['stat_label']) ?></small><b><?= h($st['stat_value'] ?? '') ?></b></div><?php endif ?>
            <?php if (($st['result'] ?? '') !== ''): ?><div><small>Resultado</small><b><?= h($st['result']) ?></b></div><?php endif ?></div>
        </div>
      <?php endif ?>
      <?php $co = $d['coach'] ?? []; if (!empty($co['team_id'])): $cu = one('SELECT name FROM users WHERE team_id = ? ORDER BY id LIMIT 1', [(int)$co['team_id']]); ?>
        <div class="tw-box tw-coach"><h3>📋 Treinador da rodada</h3>
          <div class="tw-star-top"><?= team_logo($tb[(int)$co['team_id']] ?? null, 56) ?>
            <div><b><?= h($cu['name'] ?? 'Treinador') ?></b><span><?= h($tname($co['team_id'])) ?></span><?php if (($co['text'] ?? '') !== ''): ?><small><?= h($co['text']) ?></small><?php endif ?></div></div>
        </div>
      <?php endif ?>
      <?php if (!empty($d['bench'])): ?>
        <div class="tw-box"><h3>🪑 Banco de suplentes</h3>
          <ul class="tw-bench"><?php foreach ($d['bench'] as $b): ?>
            <li><i><?= h($b['pos'] ?? '') ?></i><b><?= h($short($b['name'] ?? '')) ?></b><span><?= h($tname($b['team_id'] ?? 0)) ?></span><em><?= h($b['rating'] ?? '') ?></em></li>
          <?php endforeach ?></ul>
        </div>
      <?php endif ?>
    </div>
  </div>
</div>
<?php page_foot();
