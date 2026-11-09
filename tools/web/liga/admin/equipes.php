<?php
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_admin();

function store_logo(int $tid, string $tmp): string
{
    $info = @getimagesize($tmp);
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
    if (!$ext) throw new RuntimeException('Escudo precisa ser PNG, JPEG, WebP ou GIF.');
    $dir = __DIR__ . '/../uploads/logos';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    foreach (glob("$dir/$tid.*") as $old) @unlink($old);
    $name = "$tid.$ext";
    if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, "$dir/$name") : rename($tmp, "$dir/$name"))) throw new RuntimeException('Falha ao salvar o escudo.');
    return "uploads/logos/$name?v=" . time();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $act = $_POST['act'] ?? '';
        if ($act === 'save') {
            $tid = (int)($_POST['id'] ?? 0);
            $row = ['name' => trim($_POST['name'] ?? ''), 'short' => trim($_POST['short'] ?? '') ?: null, 'game_name' => trim($_POST['game_name'] ?? '') ?: null,
                    'logo' => trim($_POST['logo'] ?? '') ?: null];
            if ($row['name'] === '') throw new RuntimeException('Nome obrigatório.');
            if ($tid) upd('teams', $row, 'id = ?', [$tid]); else $tid = ins('teams', $row);
            if (!empty($_FILES['file']['tmp_name'])) upd('teams', ['logo' => store_logo($tid, $_FILES['file']['tmp_name'])], 'id = ?', [$tid]);
            flash('Equipe salva.');
        } elseif ($act === 'delete') {
            $tid = (int)$_POST['id'];
            if (val('SELECT COUNT(*) FROM matches WHERE home_id = ? OR away_id = ?', [$tid, $tid])) throw new RuntimeException('A equipe tem jogos; tire-a da competição antes.');
            q('DELETE FROM comp_teams WHERE team_id = ?', [$tid]);
            q('DELETE FROM teams WHERE id = ?', [$tid]);
            flash('Equipe apagada.');
        } elseif ($act === 'cache') {
            /* Baixa os escudos externos (Copa Fácil) para o servidor. */
            $n = 0; $fail = 0;
            foreach (all("SELECT * FROM teams WHERE logo LIKE 'http%'") as $t) {
                $ctx = stream_context_create(['http' => ['timeout' => 15, 'user_agent' => 'liga-cm0102']]);
                $data = @file_get_contents($t['logo'], false, $ctx);
                if (!$data) { $fail++; continue; }
                $tmp = tempnam(sys_get_temp_dir(), 'logo');
                file_put_contents($tmp, $data);
                try { upd('teams', ['logo' => store_logo((int)$t['id'], $tmp)], 'id = ?', [$t['id']]); $n++; } catch (RuntimeException $e) { $fail++; @unlink($tmp); }
            }
            flash("$n escudos baixados" . ($fail ? ", $fail falharam" : '') . '.', $fail ? 'warn' : 'ok');
        }
    } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
    redirect('admin/equipes.php');
}

page_head('Equipes', current_comp());
admin_nav('equipes.php');
$edit = isset($_GET['id']) ? team((int)$_GET['id']) : null;
$teams = all('SELECT t.*, (SELECT GROUP_CONCAT(name) FROM users WHERE team_id = t.id) owners FROM teams t ORDER BY name');
?>
<div class="grid2">
  <div class="card"><h2>Equipes (<?= count($teams) ?>)</h2>
    <form method="post" style="margin-bottom:10px"><?= csrf_field() ?><button class="btn ghost small" name="act" value="cache">Baixar escudos externos para o servidor</button></form>
    <ul class="list"><?php foreach ($teams as $t): ?>
      <li><?= team_logo($t, 36) ?><span class="grow"><b><?= h($t['name']) ?></b><br><small><?= h($t['game_name'] ? 'No jogo: ' . $t['game_name'] : 'Clube no jogo não definido') ?> · <?= h($t['owners'] ?: 'sem técnico') ?></small></span>
        <a class="btn ghost small" href="?id=<?= (int)$t['id'] ?>">Editar</a></li>
    <?php endforeach ?></ul>
  </div>
  <div class="card"><h2><?= $edit ? 'Editar ' . h($edit['name']) : 'Nova equipe' ?></h2>
    <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <label>Nome no site<input name="name" required value="<?= h($edit['name'] ?? '') ?>"></label>
      <div class="row">
        <label>Sigla<input name="short" value="<?= h($edit['short'] ?? '') ?>" maxlength="12"></label>
        <label>Nome do clube no save (o cliente usa para achar o time)<input name="game_name" value="<?= h($edit['game_name'] ?? '') ?>"></label>
      </div>
      <label>Escudo (URL)<input name="logo" value="<?= h($edit['logo'] ?? '') ?>"></label>
      <label>ou envie a imagem<input type="file" name="file" accept="image/*"></label>
      <div class="btns"><button class="btn" name="act" value="save">Salvar</button>
        <?php if ($edit): ?><button class="btn red" name="act" value="delete" data-confirm="Apagar esta equipe?">Apagar</button><a class="btn ghost" href="equipes.php">Nova</a><?php endif ?></div>
    </form>
  </div>
</div>
<?php page_foot();
