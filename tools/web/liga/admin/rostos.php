<?php
/* Painel → Rostos: as fotos dos jogadores que a liga envia (inc/equipe.php, face_*). O nome do arquivo é o nome do
 * jogador como no jogo ("Dave Barnett.png"); pode ser um .zip com todas. Sem foto, o site mostra o escudo do time. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_mod();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    if ($act === 'upload') {
        $ok = $bad = 0;
        $files = $_FILES['files'] ?? null;
        $n = $files ? count((array)$files['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            $tmp = (string)($files['tmp_name'][$i] ?? '');
            $name = (string)($files['name'][$i] ?? '');
            if (!$tmp || !is_file($tmp)) continue;
            if (preg_match('/\.zip$/i', $name) && class_exists('ZipArchive')) {
                $z = new ZipArchive();
                if ($z->open($tmp) !== true) { $bad++; continue; }
                for ($j = 0; $j < $z->numFiles && $j < 20000; $j++) {
                    $st = $z->statIndex($j);
                    $fn = basename(str_replace('\\', '/', (string)$st['name']));
                    if ($fn === '' || str_ends_with((string)$st['name'], '/') || $st['size'] > 2 * 1024 * 1024) continue;
                    if (!in_array(strtolower(pathinfo($fn, PATHINFO_EXTENSION)), FACE_EXT, true)) continue;
                    $t = tempnam(sys_get_temp_dir(), 'face');
                    file_put_contents($t, $z->getFromIndex($j));
                    face_save($t, $fn) ? $ok++ : $bad++;
                    @unlink($t);
                }
                $z->close();
            } else face_save($tmp, $name) ? $ok++ : $bad++;
        }
        flash("$ok rosto(s) salvo(s)" . ($bad ? "; $bad arquivo(s) recusado(s) (não é imagem png/jpg/webp de até 2 MB)" : '') . '.', $bad ? 'warn' : 'ok');
    } elseif ($act === 'delete') {
        $k = face_key((string)($_POST['key'] ?? ''));
        foreach (FACE_EXT as $e) @unlink(face_dir() . "/$k.$e");
        flash('Rosto apagado.');
    }
    redirect('admin/rostos.php' . (isset($_GET['q']) ? '?q=' . urlencode((string)$_GET['q']) : ''));
}

page_head('Rostos', current_comp());
admin_nav('rostos.php');
$season = current_season();
$players = all('SELECT p.player, p.team_id, p.position FROM team_players p WHERE p.season_id = ? ORDER BY p.player', [(int)($season['id'] ?? 0)]);
$with = array_filter($players, fn($p) => face_url($p['player']));
$q = trim((string)($_GET['q'] ?? ''));
$show = $q === '' ? array_slice($with, 0, 60) : array_filter($players, fn($p) => str_contains(face_key($p['player']), face_key($q)));
$tb = teams_by_id();
$files = count(glob(face_dir() . '/*.*') ?: []);
?>
<h1>Rostos dos jogadores</h1>
<div class="grid2">
  <div class="card"><h2>Enviar fotos</h2>
    <p class="muted">Cada arquivo com o <b>nome do jogador como no jogo</b>: <code>Dave Barnett.png</code>, <code>Romário.jpg</code> (acentos e maiúsculas não importam).
      Pode mandar várias de uma vez ou um <code>.zip</code> com todas. Uma foto nova com o mesmo nome substitui a antiga.
      As fotos aparecem na Equipe da rodada; quem não tiver foto fica com o escudo do time. Use só fotos que a liga tem direito de usar.</p>
    <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?>
      <input type="file" name="files[]" accept=".png,.jpg,.jpeg,.webp,.zip" multiple required>
      <button class="btn" name="act" value="upload">Enviar</button>
    </form>
  </div>
  <div class="card"><h2>Situação</h2>
    <p><b><?= count($with) ?></b> de <?= count($players) ?> jogadores dos elencos da temporada têm foto · <?= $files ?> arquivo(s) de rosto no site.</p>
    <form method="get" class="row" style="align-items:end"><label>Procurar jogador<input name="q" value="<?= h($q) ?>"></label><button class="btn ghost" style="flex:0 0 auto">Procurar</button></form>
  </div>
</div>
<div class="card"><h2><?= $q === '' ? 'Com foto (primeiros 60)' : 'Resultado' ?></h2>
  <div class="faces">
    <?php foreach (array_slice($show, 0, 120) as $p): $u = face_url($p['player']); ?>
      <div class="face-it"><?= face_or_logo($p['player'], $tb[(int)$p['team_id']] ?? null, 64) ?><b><?= h($p['player']) ?></b><small><?= h($tb[(int)$p['team_id']]['name'] ?? '') ?></small>
        <?php if ($u): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="key" value="<?= h($p['player']) ?>"><button class="btn ghost small" name="act" value="delete" data-confirm="Apagar a foto de <?= h($p['player']) ?>?">✕</button></form>
        <?php else: ?><small class="muted">sem foto</small><?php endif ?></div>
    <?php endforeach ?>
    <?php if (!$show): ?><p class="muted"><?= $q === '' ? 'Nenhuma foto ainda.' : 'Nenhum jogador com esse nome nos elencos.' ?></p><?php endif ?>
  </div>
</div>
<?php page_foot();
