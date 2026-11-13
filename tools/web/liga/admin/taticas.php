<?php
/* Painel → Táticas: as táticas (.tct) de cada time. Em cada jogo o mediador deixa no jogo só as táticas dos dois times
 * do confronto (e nenhuma outra); os jogadores não conseguem gravar táticas novas, e cada jogo começa do zero.
 * Os arquivos ficam em data/tactics/<time>/ (fora do alcance do navegador). */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_mod();   /* moderadores também enviam táticas; o limite por time é do administrador */
$dir = __DIR__ . '/../data/tactics';

function tactic_name(string $file): string
{
    $n = preg_replace('/\.tct$/i', '', basename($file));
    $n = preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '', $n);
    return mb_substr(trim($n), 0, 60) ?: 'tatica';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    $team = (int)($_POST['team_id'] ?? 0);
    if ($act === 'upload') {
        if (!team($team)) { flash('Escolha o time.', 'err'); redirect('admin/taticas.php'); }
        $limit = (int)(kv_get('tactics_limit') ?? 0);
        $have = (int)val('SELECT COUNT(*) FROM tactics WHERE team_id = ? AND friendly_tie IS NULL', [$team]);
        $ok = $bad = 0;
        $files = $_FILES['files'] ?? null;
        $n = $files ? count((array)$files['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            $tmp = $files['tmp_name'][$i] ?? '';
            $orig = (string)($files['name'][$i] ?? '');
            $size = (int)($files['size'][$i] ?? 0);
            $head = is_file($tmp) ? (string)file_get_contents($tmp, false, null, 0, 4) : '';
            /* uma tática do CM 01/02: .tct, poucos KB, começa com 5e ec 98 00 (Formation::save_to_disk 0x5b6900) */
            if (!preg_match('/\.tct$/i', $orig) || $size < 100 || $size > 65536 || $head !== "\x5e\xec\x98\x00") { $bad++; continue; }
            if ($limit && $have >= $limit) { $bad++; continue; }
            $name = tactic_name($orig);
            $d = "$dir/$team";
            if (!is_dir($d)) mkdir($d, 0775, true);
            $file = "$team/" . substr(md5($name . microtime()), 0, 8) . '.tct';
            if (!move_uploaded_file($tmp, "$dir/$file")) { $bad++; continue; }
            foreach (all('SELECT * FROM tactics WHERE team_id = ? AND name = ? AND friendly_tie IS NULL', [$team, $name]) as $old) {   /* mesmo nome: substitui */
                @unlink("$dir/{$old['file']}");
                q('DELETE FROM tactics WHERE id = ?', [$old['id']]);
                $have--;
            }
            ins('tactics', ['team_id' => $team, 'name' => $name, 'file' => $file, 'size' => $size, 'created' => now()]);
            $ok++; $have++;
        }
        flash("$ok tática(s) enviada(s) para " . team($team)['name'] . ($bad ? "; $bad recusada(s) (não é .tct do CM 01/02" . ($limit ? ", ou passou do limite de $limit" : '') . ')' : '') . '.', $bad ? 'warn' : 'ok');
        redirect('admin/taticas.php?team=' . $team);
    }
    $t = one('SELECT * FROM tactics WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
    if ($act === 'delete' && $t) {
        @unlink("$dir/{$t['file']}");
        q('DELETE FROM tactics WHERE id = ?', [$t['id']]);
        flash('Tática apagada.');
    } elseif ($act === 'move' && $t && team($team)) {
        upd('tactics', ['team_id' => $team], 'id = ?', [$t['id']]);
        flash('Tática passou para ' . team($team)['name'] . '.');
    } elseif ($act === 'rename' && $t) {
        upd('tactics', ['name' => tactic_name((string)($_POST['name'] ?? '') . '.tct')], 'id = ?', [$t['id']]);
        flash('Nome salvo.');
    } elseif ($act === 'limit' && is_admin()) {
        kv_set('tactics_limit', (string)max(0, (int)($_POST['limit'] ?? 0)));
        flash('Limite salvo.');
    }
    redirect('admin/taticas.php' . (!empty($_GET['team']) ? '?team=' . (int)$_GET['team'] : ''));
}

page_head('Táticas', current_comp());
admin_nav('taticas.php');
$teams = all('SELECT t.*, (SELECT COUNT(*) FROM tactics WHERE team_id = t.id AND friendly_tie IS NULL) nt FROM teams t ORDER BY name');
$sel = (int)($_GET['team'] ?? 0);
$limit = (int)(kv_get('tactics_limit') ?? 0);
$list = all('SELECT x.*, t.name team FROM tactics x JOIN teams t ON t.id = x.team_id WHERE x.friendly_tie IS NULL' . ($sel ? ' AND x.team_id = ' . $sel : '') . ' ORDER BY t.name, x.name');
?>
<div class="grid2">
  <div class="card">
    <h2>Enviar táticas</h2>
    <?php if (is_admin() && is_file(__DIR__ . '/../data/import-taticas/manifest.json')): ?><p><a class="btn small green" href="importar-taticas.php">📥 Importar o pacote de táticas de todos os times</a></p><?php endif ?>
    <p class="muted">Escolha o time e arraste os arquivos <code>.tct</code> (pode ser vários de uma vez). Em cada jogo o mediador deixa no jogo só as
      táticas dos dois times do confronto; ninguém consegue gravar táticas novas no jogo, e cada jogo começa só com as cadastradas aqui.</p>
    <form method="post" enctype="multipart/form-data" class="stack" id="tct-form"><?= csrf_field() ?>
      <label>Time<select name="team_id" required>
        <option value="">Escolha o time…</option>
        <?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= $sel === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?> (<?= (int)$t['nt'] ?>)</option><?php endforeach ?>
      </select></label>
      <div class="drop" id="drop" tabindex="0">
        <b>Arraste as táticas aqui</b><br><small>ou clique para escolher os arquivos .tct</small>
        <input type="file" name="files[]" id="tct-files" accept=".tct" multiple hidden>
      </div>
      <ul class="list" id="tct-list"></ul>
      <button class="btn" name="act" value="upload" id="tct-send" disabled>Enviar</button>
    </form>
  </div>
  <div>
    <div class="card"><h2>Times</h2>
      <div class="chips">
        <a class="chip<?= $sel ? '' : ' on' ?>" href="taticas.php"><b>Todos</b><?= count($list) && !$sel ? count($list) : (int)val('SELECT COUNT(*) FROM tactics WHERE friendly_tie IS NULL') ?> táticas</a>
        <?php foreach ($teams as $t): if (!$t['nt'] && $sel !== (int)$t['id']) continue; ?>
          <a class="chip<?= $sel === (int)$t['id'] ? ' on' : '' ?>" href="?team=<?= (int)$t['id'] ?>"><b><?= h($t['name']) ?></b><?= (int)$t['nt'] ?> tática(s)</a>
        <?php endforeach ?>
      </div>
      <?php if (is_admin()): ?><form method="post" class="row" style="margin-top:12px;align-items:end"><?= csrf_field() ?>
        <label>Limite de táticas por time (0 = sem limite)<input type="number" min="0" name="limit" value="<?= $limit ?>"></label>
        <button class="btn ghost small" name="act" value="limit" style="flex:0 0 auto">Salvar limite</button>
      </form><?php endif ?>
    </div>
  </div>
</div>

<div class="card">
  <h2>Táticas cadastradas<?= $sel ? ' · ' . h(team($sel)['name'] ?? '') : '' ?></h2>
  <?php if (!$list): ?><p class="muted">Nenhuma tática ainda.</p><?php else: ?>
  <div class="scroll-x"><table class="tbl">
    <tr><th class="t">Time</th><th class="t">Tática</th><th>Tamanho</th><th>Enviada</th><th class="t">Mudar de time</th><th></th></tr>
    <?php foreach ($list as $x): ?>
      <tr>
        <td class="t"><?= team_logo(team((int)$x['team_id']), 22) ?> <?= h($x['team']) ?></td>
        <td class="t"><form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
          <input name="name" value="<?= h($x['name']) ?>" style="min-width:140px"><button class="btn ghost small" name="act" value="rename" style="flex:0 0 auto">✓</button></form></td>
        <td><small><?= round($x['size'] / 1024, 1) ?> KB</small></td>
        <td><small><?= h(fmt_dt($x['created'], false)) ?></small></td>
        <td class="t"><form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
          <select name="team_id"><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === (int)$x['team_id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select>
          <button class="btn ghost small" name="act" value="move" style="flex:0 0 auto">Mover</button></form></td>
        <td><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
          <button class="btn ghost small" name="act" value="delete" data-confirm="Apagar a tática <?= h($x['name']) ?>?">✕</button></form></td>
      </tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>

<script>
(function () {
  var drop = document.getElementById('drop'), input = document.getElementById('tct-files'), list = document.getElementById('tct-list'),
      send = document.getElementById('tct-send'), dt = new DataTransfer();
  function show() {
    list.innerHTML = '';
    Array.prototype.forEach.call(dt.files, function (f, i) {
      var li = document.createElement('li'), ok = /\.tct$/i.test(f.name);
      li.innerHTML = '<span class="grow">' + (ok ? '📋 ' : '⚠ ') + f.name.replace(/</g, '&lt;') + ' <small>' + Math.round(f.size / 102.4) / 10 + ' KB' + (ok ? '' : ' · não é .tct') + '</small></span>';
      var x = document.createElement('button'); x.type = 'button'; x.className = 'btn ghost small'; x.textContent = '✕';
      x.onclick = function () { var n = new DataTransfer(); Array.prototype.forEach.call(dt.files, function (g, j) { if (j !== i) n.items.add(g); }); dt = n; input.files = dt.files; show(); };
      li.appendChild(x); list.appendChild(li);
    });
    input.files = dt.files;
    send.disabled = !dt.files.length;
    send.textContent = dt.files.length ? 'Enviar ' + dt.files.length + ' tática(s)' : 'Enviar';
  }
  function add(files) { Array.prototype.forEach.call(files, function (f) { dt.items.add(f); }); show(); }
  drop.onclick = function () { input.click(); };
  input.onchange = function () { var fs = Array.prototype.slice.call(input.files); input.files = dt.files; add(fs); };
  ['dragenter', 'dragover'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.add('over'); }); });
  ['dragleave', 'drop'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.remove('over'); }); });
  drop.addEventListener('drop', function (ev) { add(ev.dataTransfer.files); });
})();
</script>
<?php page_foot();
