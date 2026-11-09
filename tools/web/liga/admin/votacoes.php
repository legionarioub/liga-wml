<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_mod();
$comp = current_comp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (($_POST['act'] ?? '') === 'create') {
        $opts = array_values(array_filter(array_map('trim', preg_split('/\R/', $_POST['options'] ?? ''))));
        if (trim($_POST['title'] ?? '') === '' || count($opts) < 2) flash('Título e pelo menos 2 opções.', 'err');
        else {
            ins('polls', ['comp_id' => $comp['id'] ?? null, 'title' => trim($_POST['title']), 'options' => json_encode($opts, JSON_UNESCAPED_UNICODE),
                'closes' => $_POST['closes'] ? date('Y-m-d H:i:00', strtotime(str_replace('T', ' ', $_POST['closes']))) : null, 'created' => now()]);
            flash('Votação criada.');
        }
    } elseif (($_POST['act'] ?? '') === 'delete') {
        q('DELETE FROM votes WHERE poll_id = ?', [(int)$_POST['id']]);
        q('DELETE FROM polls WHERE id = ?', [(int)$_POST['id']]);
        flash('Votação apagada.');
    }
    redirect('admin/votacoes.php');
}

/* Sugestão: craque da rodada com os autores de gols da última rodada disputada. */
$sug = [];
if ($comp) {
    $r = one("SELECT r.* FROM rounds r WHERE r.comp_id = ? AND EXISTS (SELECT 1 FROM matches m WHERE m.round_id = r.id AND m.status IN ('preliminary','approved'))
              ORDER BY r.num DESC LIMIT 1", [$comp['id']]);
    if ($r) {
        $tb = teams_by_id();
        foreach (all("SELECT e.player, e.team_id, COUNT(*) n FROM events e JOIN matches m ON m.id = e.match_id WHERE m.round_id = ? AND e.type IN ('goal','pen')
                      GROUP BY e.player, e.team_id ORDER BY n DESC LIMIT 8", [$r['id']]) as $e) $sug[] = $e['player'] . ' (' . ($tb[$e['team_id']]['name'] ?? '') . ')';
        $sugTitle = 'Craque da ' . $r['title'];
    }
}

page_head('Votações', $comp);
admin_nav('votacoes.php');
$polls = all('SELECT p.*, (SELECT COUNT(*) FROM votes WHERE poll_id = p.id) nv FROM polls p ORDER BY id DESC');
?>
<div class="grid2">
  <div class="card"><h2>Votações</h2>
    <ul class="list"><?php foreach ($polls as $p): ?>
      <li><span class="grow"><b><?= h($p['title']) ?></b><br><small><?= (int)$p['nv'] ?> voto(s)<?= $p['closes'] ? ' · encerra ' . h(fmt_dt($p['closes'])) : '' ?></small></span>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn ghost small" name="act" value="delete" data-confirm="Apagar a votação?">Apagar</button></form></li>
    <?php endforeach ?><?php if (!$polls): ?><li class="muted">Nenhuma.</li><?php endif ?></ul>
  </div>
  <div class="card"><h2>Nova votação</h2>
    <form method="post" class="stack"><?= csrf_field() ?>
      <label>Título<input name="title" required value="<?= h($sugTitle ?? '') ?>" placeholder="Craque da rodada, gol mais bonito, seleção..."></label>
      <label>Opções (uma por linha)<textarea name="options" rows="6"><?= h(implode("\n", $sug)) ?></textarea></label>
      <label>Encerra em<input type="datetime-local" name="closes"></label>
      <button class="btn" name="act" value="create">Criar</button>
    </form>
  </div>
</div>
<?php page_foot();
