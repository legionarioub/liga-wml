<?php
require __DIR__ . '/inc/layout.php';

$u = require_login();
$comp = current_comp();
page_head('Meus jogos', $comp);
$t = my_team();
?>
<h1>Meus jogos</h1>
<?php if (is_mod()):
    $rev = all("SELECT m.*, r.title round_title FROM matches m JOIN rounds r ON r.id = m.round_id WHERE m.status IN ('preliminary','wo') AND m.approved_at IS NULL
                AND m.home_id <> m.away_id ORDER BY m.finished_at");
    $vars = (int)val("SELECT COUNT(*) FROM vars WHERE status = 'open'"); ?>
  <div class="card"><h2>Para a moderação</h2>
    <p><?= count($rev) ?> resultado(s) aguardando aprovação · <a href="admin/var.php"><?= $vars ?> pedido(s) de VAR em aberto</a></p>
    <div class="grid-auto"><?php foreach ($rev as $m) echo match_card($m, true) ?></div>
  </div>
<?php endif ?>
<?php if (!$t): ?>
  <p class="muted">Sua conta não está ligada a um time. Peça ao administrador.</p>
<?php else:
    $ms = all('SELECT m.*, r.title round_title FROM matches m JOIN rounds r ON r.id = m.round_id WHERE (m.home_id = ? OR m.away_id = ?) AND m.home_id <> m.away_id
               ' . ($comp ? 'AND m.comp_id = ' . (int)$comp['id'] : '') . ' ORDER BY r.num, m.id', [$t, $t]);
    $todo = array_filter($ms, fn($m) => $m['status'] === 'pending' || ($m['status'] === 'proposed' && $m['prop_team'] != $t));
    $next = array_filter($ms, fn($m) => in_array($m['status'], ['proposed', 'scheduled'], true));
    $done = array_filter($ms, fn($m) => in_array($m['status'], PLAYED, true)); ?>
  <?php if ($todo): ?><div class="card"><h2>Precisa de você</h2><p class="muted">Jogos sem horário ou com horário do adversário esperando seu OK.</p>
    <div class="grid-auto"><?php foreach ($todo as $m) echo match_card($m, true) ?></div></div><?php endif ?>
  <div class="card"><h2>Próximos</h2><div class="grid-auto"><?php foreach ($next as $m) echo match_card($m, true) ?></div>
    <?php if (!$next): ?><p class="muted">Nenhum jogo marcado.</p><?php endif ?></div>
  <div class="card"><h2>Disputados</h2><div class="grid-auto"><?php foreach ($done as $m) echo match_card($m, true) ?></div></div>
<?php endif;
page_foot();
