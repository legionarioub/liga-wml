<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../inc/admin_forms.php';

require_mod();
if (!is_admin()) redirect('admin/var.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'delete') {
    check_csrf();
    $c = one('SELECT * FROM comps WHERE id = ?', [(int)$_POST['id']]);
    if (!$c) redirect('admin/');
    if (trim($_POST['confirm'] ?? '') !== $c['slug']) { flash('Para excluir, digite exatamente o endereço curto da competição (' . $c['slug'] . ').', 'err'); redirect('admin/'); }
    delete_comp((int)$c['id']);
    flash('Competição "' . $c['name'] . '" excluída.');
    redirect('admin/');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $name = trim($_POST['name'] ?? '');
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $_POST['slug'] ?: $name) ?: '')), '-');
    if ($name === '' || $slug === '' || !isset(FORMATS[$_POST['format'] ?? ''])) { flash('Preencha nome e formato.', 'err'); redirect('admin/'); }
    if (val('SELECT id FROM comps WHERE slug = ?', [$slug])) $slug .= '-' . date('His');
    $id = ins('comps', ['name' => $name, 'slug' => $slug, 'format' => $_POST['format'], 'logo' => trim($_POST['logo'] ?? '') ?: null,
        'season_id' => current_season()['id'],
        'settings' => json_encode(settings_from_post($_POST)), 'created' => now()]);
    flash('Competição criada. Agora escolha as equipes e gere a tabela.');
    redirect('admin/competicao.php?id=' . $id);
}


page_head('Painel', current_comp());
admin_nav('index.php');
$comps = all('SELECT c.*, (SELECT COUNT(*) FROM comp_teams WHERE comp_id = c.id) nt, (SELECT COUNT(*) FROM matches WHERE comp_id = c.id) nm FROM comps c ORDER BY id DESC');
?>
<div class="grid2">
  <div class="card"><h2>Competições</h2>
    <ul class="list"><?php foreach ($comps as $c): ?>
      <li><span class="grow"><a href="competicao.php?id=<?= (int)$c['id'] ?>"><b><?= h($c['name']) ?></b></a><br>
        <small><?= h(FORMATS[$c['format']] ?? $c['format']) ?> · <?= (int)$c['nt'] ?> equipes · <?= (int)$c['nm'] ?> jogos · <?= $c['status'] === 'finished' ? 'Encerrada' : 'Em andamento' ?></small></span>
        <a class="btn ghost small" href="../index.php?c=<?= h($c['slug']) ?>">Ver</a>
        <details class="danger"><summary>Excluir</summary>
          <form method="post" class="stack" style="margin-top:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <small>Apaga <?= (int)$c['nm'] ?> jogos, súmulas, prints e estatísticas. Digite <code><?= h($c['slug']) ?></code>:</small>
            <input name="confirm" autocomplete="off">
            <button class="btn red small" name="act" value="delete" data-confirm="Excluir de vez &quot;<?= h($c['name']) ?>&quot;? Não dá para desfazer.">Excluir de vez</button>
          </form></details></li>
    <?php endforeach ?><?php if (!$comps): ?><li class="muted">Nenhuma. Crie ao lado ou <a href="importar.php">importe a Série A</a>.</li><?php endif ?></ul>
  </div>
  <div class="card"><h2>Nova competição</h2>
    <form method="post" class="stack"><?= csrf_field() ?>
      <label>Nome<input name="name" required placeholder="Copa WML 2026"></label>
      <div class="row">
        <label>Endereço curto (slug)<input name="slug" placeholder="copa26"></label>
        <label>Escudo da competição (URL)<input name="logo"></label>
      </div>
      <label>Formato<select name="format"><?php foreach (FORMATS as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach ?></select></label>
      <?php settings_fields(comp_settings(['settings' => ''])) ?>
      <button class="btn">Criar</button>
    </form>
  </div>
</div>
<?php page_foot();
