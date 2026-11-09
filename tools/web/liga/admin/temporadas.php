<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_admin();
$cur = current_season();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    if ($act === 'new') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') { flash('Dê um nome à temporada.', 'err'); redirect('admin/temporadas.php'); }
        q("UPDATE seasons SET status = 'closed', closed = ? WHERE status = 'active'", [now()]);
        q("UPDATE comps SET status = 'finished' WHERE season_id IN (SELECT id FROM seasons WHERE status = 'closed') AND status = 'active'");
        $id = ins('seasons', ['name' => $name, 'status' => 'active', 'save_file' => trim($_POST['save_file'] ?? '') ?: null, 'created' => now()]);
        kv_set('roster_request', (string)$id);
        unset($_SESSION['comp']);
        flash("Temporada \"$name\" criada; a anterior foi encerrada. Crie ou importe as competições dela e os elencos serão lidos do save.");
    } elseif ($act === 'save') {
        upd('seasons', ['name' => trim($_POST['name'] ?? '') ?: $cur['name'], 'save_file' => trim($_POST['save_file'] ?? '') ?: null], 'id = ?', [(int)$_POST['id']]);
        flash('Temporada salva.');
    } elseif ($act === 'close') {
        q("UPDATE seasons SET status = 'closed', closed = ? WHERE id = ?", [now(), (int)$_POST['id']]);
        q("UPDATE comps SET status = 'finished' WHERE season_id = ?", [(int)$_POST['id']]);
        flash('Temporada encerrada: as competições dela ficam como encerradas, com as estatísticas guardadas.');
    } elseif ($act === 'reopen') {
        q("UPDATE seasons SET status = 'active', closed = NULL WHERE id = ?", [(int)$_POST['id']]);
        flash('Temporada reaberta.');
    } elseif ($act === 'roster') {
        kv_set('roster_request', (string)(int)$_POST['id']);
        flash('Pedido enviado: o mediador lê os elencos do save na próxima volta (cerca de 1 minuto, se não houver jogo rodando).');
    }
    redirect('admin/temporadas.php');
}

page_head('Temporadas', current_comp());
admin_nav('temporadas.php');
$seasons = all('SELECT s.*, (SELECT COUNT(*) FROM comps WHERE season_id = s.id) nc, (SELECT COUNT(*) FROM team_players WHERE season_id = s.id) np
                FROM seasons s ORDER BY id DESC');
$pending = kv_get('roster_request');
?>
<div class="grid2">
  <div>
  <?php foreach ($seasons as $s): ?>
    <div class="card">
      <h2><?= h($s['name']) ?> <span class="badge <?= $s['status'] === 'active' ? 'green' : 'gray' ?>"><?= $s['status'] === 'active' ? 'Em andamento' : 'Encerrada' ?></span></h2>
      <p class="muted"><?= (int)$s['nc'] ?> competição(ões) · <?= (int)$s['np'] ?> jogadores nos elencos
        <?= $pending === (string)$s['id'] ? ' · <b>leitura dos elencos pendente</b>' : '' ?></p>
      <ul class="list"><?php foreach (all('SELECT name, slug, format FROM comps WHERE season_id = ? ORDER BY id', [$s['id']]) as $c): ?>
        <li><span class="grow"><?= h($c['name']) ?> <small><?= h(FORMATS[$c['format']] ?? $c['format']) ?></small></span><a class="btn ghost small" href="../index.php?c=<?= h($c['slug']) ?>">Ver</a></li>
      <?php endforeach ?></ul>
      <form method="post" class="stack" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
        <div class="row">
          <label>Nome<input name="name" value="<?= h($s['name']) ?>"></label>
          <label>Save da temporada (arquivo na pasta do GS Mod)<input name="save_file" value="<?= h($s['save_file']) ?>" placeholder="WML ED22 Oficial.sav"></label>
        </div>
        <div class="btns">
          <button class="btn" name="act" value="save">Salvar</button>
          <button class="btn ghost" name="act" value="roster">Atualizar elencos do save</button>
          <?php if ($s['status'] === 'active'): ?>
            <button class="btn red" name="act" value="close" data-confirm="Encerrar esta temporada?">Encerrar temporada</button>
          <?php else: ?>
            <button class="btn ghost" name="act" value="reopen">Reabrir</button>
          <?php endif ?>
        </div>
      </form>
    </div>
  <?php endforeach ?>
  </div>
  <div class="card"><h2>Nova temporada</h2>
    <p>Encerra a temporada atual (as estatísticas dela ficam guardadas) e começa outra, com estatísticas zeradas. Depois crie as
      competições dela (liga, copa, recopa...) em Competições ou Importar. Os elencos vêm do save novo (com os drafts).</p>
    <form method="post" class="stack"><?= csrf_field() ?>
      <label>Nome<input name="name" required placeholder="Temporada 22"></label>
      <label>Save da temporada (arquivo na pasta do GS Mod)<input name="save_file" placeholder="WML ED22 Oficial.sav"></label>
      <button class="btn" name="act" value="new" data-confirm="Encerrar a temporada atual e começar uma nova?">Criar temporada</button>
    </form>
    <p class="muted">O mediador usa o save da temporada da competição de cada jogo. Coloque o arquivo na pasta do GS Mod do servidor.</p>
  </div>
</div>
<?php page_foot();
