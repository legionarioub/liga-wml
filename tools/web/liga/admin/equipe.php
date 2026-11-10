<?php
/* Painel → Equipe da rodada: monta e publica a equipe da rodada (inc/equipe.php). A sugestão usa as notas que o
 * mediador mandou (ou que a moderação leu dos prints); tudo pode ser trocado à mão antes de publicar. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/_nav.php';

require_mod();
$comp = current_comp();
if (!$comp) redirect('admin/');
$rounds = all('SELECT * FROM rounds WHERE comp_id = ? ORDER BY num', [$comp['id']]);
$rid = (int)($_GET['r'] ?? $_POST['round'] ?? 0);
$round = null;
foreach ($rounds as $r) if ((int)$r['id'] === $rid) $round = $r;
if (!$round) {   /* a última rodada com jogo jogado */
    $last = val("SELECT r.id FROM rounds r JOIN matches m ON m.round_id = r.id WHERE r.comp_id = ? AND m.status IN ('preliminary','approved') ORDER BY r.num DESC LIMIT 1", [$comp['id']]);
    foreach ($rounds as $r) if ((int)$r['id'] === (int)$last) $round = $r;
    $round ??= $rounds[0] ?? null;
}

/* Foto de um jogador arrastada na tabela (opcional): vai para Painel → Rostos e aparece na Equipe da rodada. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['act'] ?? '', ['face', 'face_del'], true)) {
    check_csrf();
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') json_out(['error' => 'Escreva o nome do jogador antes.'], 400);
    if ($_POST['act'] === 'face_del') { foreach (FACE_EXT as $e) @unlink(face_dir() . '/' . face_key($name) . ".$e"); json_out(['ok' => true, 'url' => null]); }
    $f = $_FILES['file'] ?? null;
    $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
    if (!$f || !is_file((string)$f['tmp_name']) || !face_save((string)$f['tmp_name'], $name . '.' . $ext)) json_out(['error' => 'Use uma imagem png, jpg ou webp de até 2 MB.'], 400);
    json_out(['ok' => true, 'url' => face_url($name)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $round) {
    check_csrf();
    $act = $_POST['act'] ?? 'save';
    $f = isset(TW_FORMATIONS[$_POST['formation'] ?? '']) ? $_POST['formation'] : '4-4-2';
    $row = tw_get((int)$round['id']);
    if ($act === 'suggest') {
        $data = tw_suggest($round, $f);
        flash('Sugestão pelas notas da rodada. Confira, troque o que quiser e salve.');
    } elseif ($act === 'delete') {
        q('DELETE FROM team_week WHERE round_id = ?', [$round['id']]);
        flash('Equipe da rodada apagada.');
        redirect('admin/equipe.php?r=' . (int)$round['id']);
    } else {
        $in = json_decode((string)($_POST['payload'] ?? ''), true) ?: [];
        $clean = fn(array $p, array $keys) => array_intersect_key($p, array_flip($keys));
        $data = ['slots' => array_map(fn($p) => $clean((array)$p, ['name', 'team_id', 'rating']), array_slice((array)($in['slots'] ?? []), 0, 11)),
                 'bench' => array_values(array_filter(array_map(fn($p) => $clean((array)$p, ['pos', 'name', 'team_id', 'rating']), array_slice((array)($in['bench'] ?? []), 0, 12)), fn($p) => trim((string)($p['name'] ?? '')) !== '')),
                 'star' => $clean((array)($in['star'] ?? []), ['name', 'team_id', 'pos', 'rating', 'stat_label', 'stat_value', 'result']),
                 'coach' => $clean((array)($in['coach'] ?? []), ['team_id', 'text'])];
    }
    $pub = $act === 'save' ? (int)!empty($_POST['published']) : (int)($row['published'] ?? 0);
    $vals = ['formation' => $f, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'published' => $pub, 'updated' => now()];
    if ($row) upd('team_week', $vals, 'id = ?', [$row['id']]);
    else ins('team_week', $vals + ['comp_id' => $comp['id'], 'round_id' => $round['id']]);
    if ($act === 'save') flash($pub ? 'Equipe da rodada publicada.' : 'Salva como rascunho (não aparece no site).');
    redirect('admin/equipe.php?r=' . (int)$round['id']);
}

page_head('Equipe da rodada', $comp);
admin_nav('equipe.php');
$tb = teams_by_id();
$row = $round ? tw_get((int)$round['id']) : null;
$f = $row['formation'] ?? '4-4-2';
$d = $row['data'] ?? ['slots' => [], 'bench' => [], 'star' => [], 'coach' => []];
$cands = $round ? tw_candidates($round) : [];
/* os elencos da temporada (Painel → Temporadas → atualizar elencos): o nome sai da lista do time escolhido */
$roster = [];
foreach (all('SELECT team_id, player, position FROM team_players WHERE season_id = ? ORDER BY ord, player', [(int)val('SELECT season_id FROM comps WHERE id = ?', [$comp['id']])]) as $r)
    $roster[(int)$r['team_id']][] = [utf8($r['player']), tw_pos($r['position'])];
/* as fotos que já existem (o rosto volta sozinho ao escrever o nome de novo) */
$faces = [];
foreach (glob(face_dir() . '/*.*') ?: [] as $ff) if (in_array(strtolower(pathinfo($ff, PATHINFO_EXTENSION)), FACE_EXT, true))
    $faces[pathinfo($ff, PATHINFO_FILENAME)] = base_url() . 'uploads/faces/' . rawurlencode(basename($ff)) . '?v=' . filemtime($ff);
$teams = all('SELECT t.id, t.name FROM teams t JOIN comp_teams ct ON ct.team_id = t.id WHERE ct.comp_id = ? ORDER BY t.name', [$comp['id']]) ?: all('SELECT id, name FROM teams ORDER BY name');
?>
<h1>Equipe da rodada</h1>
<?php if (!$round): ?><p class="muted">Esta competição não tem rodadas.</p><?php page_foot(); exit; endif ?>
<form method="get" class="row" style="align-items:end;margin-bottom:12px">
  <label>Rodada<select name="r" onchange="this.form.submit()">
    <?php foreach ($rounds as $r): $tw = tw_get((int)$r['id']); ?><option value="<?= (int)$r['id'] ?>" <?= (int)$r['id'] === (int)$round['id'] ? 'selected' : '' ?>><?= h($r['title']) ?><?= $tw ? ($tw['published'] ? ' ✓ publicada' : ' · rascunho') : '' ?></option><?php endforeach ?>
  </select></label>
  <?php if ($row && $row['published']): ?><a class="btn ghost small" href="../equipe-da-rodada.php?r=<?= (int)$round['id'] ?>" target="_blank" style="flex:0 0 auto">Ver no site ›</a><?php endif ?>
</form>
<p class="muted"><?= count($cands) ?> jogador(es) com nota nesta rodada (das estatísticas dos jogos). "Sugerir pelas notas" monta o time com os melhores de cada posição
  (pela posição do elenco da temporada); depois é só trocar quem quiser. Ao escrever um nome, o time e a nota vêm sozinhos.</p>

<form method="post" id="tw-form"><?= csrf_field() ?><input type="hidden" name="round" value="<?= (int)$round['id'] ?>"><input type="hidden" name="payload" id="tw-payload">
<div class="card">
  <div class="row" style="align-items:end">
    <label>Tática<select name="formation" id="tw-f"><?php foreach (TW_FORMATIONS as $k => $_): ?><option <?= $k === $f ? 'selected' : '' ?>><?= h($k) ?></option><?php endforeach ?></select></label>
    <button class="btn ghost" name="act" value="suggest" style="flex:0 0 auto" <?= $row ? 'data-confirm="Trocar tudo pela sugestão das notas?"' : '' ?>>✨ Sugerir pelas notas</button>
  </div>
</div>
<div class="grid2">
  <div class="card"><h2>Titulares</h2>
    <table class="tbl" id="tw-slots"><tr><th>Pos</th><th title="Arraste uma foto (opcional)">Foto</th><th class="t">Jogador</th><th class="t">Time</th><th>Nota</th></tr>
      <?php foreach (TW_FORMATIONS[$f] as $i => [$p]): $s = $d['slots'][$i] ?? []; ?>
        <tr><td><b><?= h($p) ?></b></td><td><span class="tw-face" title="Arraste uma foto aqui ou clique (opcional)"><?= ($fu = face_url((string)($s['name'] ?? ''))) ? '<img src="' . h($fu) . '" alt="">' : '＋' ?></span></td><td class="t"><input class="tw-name" list="tw-dl-all" value="<?= h($s['name'] ?? '') ?>"></td>
          <td class="t"><select class="tw-team"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($s['team_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></td>
          <td><input class="tw-rating" type="number" min="1" max="10" value="<?= h($s['rating'] ?? '') ?>" style="width:4em"></td></tr>
      <?php endforeach ?>
    </table>
  </div>
  <div class="card"><h2>Banco de suplentes</h2>
    <table class="tbl" id="tw-bench"><tr><th>Pos</th><th title="Arraste uma foto (opcional)">Foto</th><th class="t">Jogador</th><th class="t">Time</th><th>Nota</th></tr>
      <?php for ($i = 0; $i < 9; $i++): $s = $d['bench'][$i] ?? ['pos' => TW_BENCH[$i]]; ?>
        <tr><td><select class="tw-pos"><?php foreach (['GR', 'DR', 'DC', 'DL', 'DMC', 'MR', 'MC', 'ML', 'AMR', 'AMC', 'AML', 'SC'] as $p): ?><option <?= ($s['pos'] ?? '') === $p ? 'selected' : '' ?>><?= $p ?></option><?php endforeach ?></select></td>
          <td><span class="tw-face" title="Arraste uma foto aqui ou clique (opcional)"><?= ($fu = face_url((string)($s['name'] ?? ''))) ? '<img src="' . h($fu) . '" alt="">' : '＋' ?></span></td><td class="t"><input class="tw-name" list="tw-dl-all" value="<?= h($s['name'] ?? '') ?>"></td>
          <td class="t"><select class="tw-team"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($s['team_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></td>
          <td><input class="tw-rating" type="number" min="1" max="10" value="<?= h($s['rating'] ?? '') ?>" style="width:4em"></td></tr>
      <?php endfor ?>
    </table>
  </div>
</div>
<div class="grid2">
  <div class="card"><h2>Jogador da rodada</h2>
    <?php $st = $d['star'] ?? []; ?>
    <div class="stack" id="tw-star">
      <div class="row" style="align-items:center"><span class="tw-face big" title="Arraste uma foto aqui ou clique (opcional)"><?= ($fu = face_url((string)($st['name'] ?? ''))) ? '<img src="' . h($fu) . '" alt="">' : '＋ foto' ?></span>
        <small class="muted">Foto (opcional): arraste uma imagem no quadrado ou clique. Sem foto, aparece o escudo do time.</small></div>
      <label>Jogador<input class="tw-name" list="tw-dl-all" data-k="name" value="<?= h($st['name'] ?? '') ?>"></label>
      <div class="row"><label>Time<select class="tw-team" data-k="team_id"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($st['team_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></label>
        <label>Posição<input data-k="pos" value="<?= h($st['pos'] ?? '') ?>" style="width:5em"></label>
        <label>Nota<input class="tw-rating" data-k="rating" type="number" min="1" max="10" value="<?= h($st['rating'] ?? '') ?>" style="width:4em"></label></div>
      <div class="row"><label>Destaque (ex.: Desarmes ganhos)<input data-k="stat_label" value="<?= h($st['stat_label'] ?? '') ?>"></label>
        <label>Número<input data-k="stat_value" value="<?= h($st['stat_value'] ?? '') ?>" style="width:5em"></label>
        <label>Resultado<input data-k="result" value="<?= h($st['result'] ?? '') ?>" style="width:5em"></label></div>
    </div>
  </div>
  <div class="card"><h2>Treinador da rodada</h2>
    <?php $co = $d['coach'] ?? []; ?>
    <div class="stack" id="tw-coach">
      <label>Time<select data-k="team_id"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($co['team_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach ?></select></label>
      <label>Texto<input data-k="text" value="<?= h($co['text'] ?? '') ?>" placeholder="Ex.: Vitória por 2–0 sobre EC Gabriel"></label>
    </div>
  </div>
</div>
<div class="card row" style="align-items:center">
  <label style="display:flex;gap:6px;align-items:center;flex:0 0 auto"><input type="checkbox" name="published" value="1" <?= !empty($row['published']) ? 'checked' : '' ?>> Publicar no site</label>
  <button class="btn" name="act" value="save" style="flex:0 0 auto">Salvar</button>
  <?php if ($row): ?><button class="btn ghost small" name="act" value="delete" style="flex:0 0 auto" data-confirm="Apagar a equipe desta rodada?">Apagar</button><?php endif ?>
</div>
</form>
<datalist id="tw-dl"><?php foreach ($cands as $c): ?><option value="<?= h($c['name']) ?>"><?= h(($tb[$c['team_id']]['name'] ?? '') . ' · ' . ($c['pos'] ?: '?') . ' · nota ' . $c['rating']) ?></option><?php endforeach ?></datalist>
<script>
(function () {
  var C = <?= json_encode(array_map(fn($c) => ['n' => $c['name'], 't' => $c['team_id'], 'r' => $c['rating'], 'p' => $c['pos']], $cands), JSON_UNESCAPED_UNICODE) ?>;
  var R = <?= json_encode($roster, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>, F = <?= json_encode($faces, JSON_UNESCAPED_UNICODE) ?>;
  var by = {}; C.forEach(function (c) { by[c.n] = by[c.n] || c; });
  var team_of = {}; Object.keys(R).forEach(function (t) { R[t].forEach(function (p) { if (!team_of[p[0]]) team_of[p[0]] = { t: +t, p: p[1] }; }); });
  /* a chave do rosto, como face_key() do PHP */
  var key = function (n) { return n.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); };
  /* uma lista por time, com o elenco da temporada: o nome sai da lista do time escolhido na linha */
  var dls = document.createDocumentFragment();
  Object.keys(R).forEach(function (t) {
    var dl = document.createElement('datalist'); dl.id = 'tw-dl-' + t;
    R[t].forEach(function (p) { var o = document.createElement('option'); o.value = p[0]; o.textContent = p[1] || ''; dl.appendChild(o); });
    dls.appendChild(dl);
  });
  document.body.appendChild(dls);
  var all = document.createElement('datalist'); all.id = 'tw-dl-all';
  C.forEach(function (c) { var o = document.createElement('option'); o.value = c.n; o.textContent = 'nota ' + c.r; all.appendChild(o); });
  Object.keys(team_of).forEach(function (n) { if (!by[n]) { var o = document.createElement('option'); o.value = n; all.appendChild(o); } });
  document.body.appendChild(all);
  function rowOf(i) { return i.closest('tr') || i.closest('.stack'); }
  function setList(i) {
    var box = rowOf(i), t = box && box.querySelector('.tw-team');
    i.setAttribute('list', t && t.value && R[t.value] ? 'tw-dl-' + t.value : 'tw-dl-all');
  }
  function showFace(i) {
    var box = rowOf(i), f = box && box.querySelector('.tw-face');
    if (!f || f.classList.contains('busy')) return;
    var u = F[key(i.value.trim())];
    f.innerHTML = u ? '<img src="' + u + '" alt="">' : (f.classList.contains('big') ? '＋ foto' : '＋');
  }
  document.querySelectorAll('.tw-name').forEach(function (i) {
    setList(i);
    var box = rowOf(i), t = box && box.querySelector('.tw-team');
    if (t) t.addEventListener('change', function () { setList(i); i.focus(); });
    i.addEventListener('focus', function () { setList(i); });
    i.addEventListener('input', function () { showFace(i); });
    /* ao escolher um nome: time, nota e posição (das notas da rodada, ou do elenco) e a foto, se já tiver */
    i.addEventListener('change', function () {
      var c = by[i.value], e = team_of[i.value];
      var t = box.querySelector('.tw-team'), r = box.querySelector('.tw-rating'), p = box.querySelector('[data-k=pos]');
      if (c) { if (t) t.value = c.t; if (r && !r.value) r.value = c.r; if (p && !p.value) p.value = c.p; }
      else if (e) { if (t && !t.value) t.value = e.t; if (p && !p.value) p.value = e.p; }
      showFace(i); setList(i);
    });
  });
  /* fotos (opcional): arrastar ou clicar no quadrado da linha; vai para Painel → Rostos */
  var csrf = document.querySelector('#tw-form input[name=csrf]');
  function sendFace(box, file, del) {
    var row = box.closest('tr') || box.closest('.stack'), name = row.querySelector('.tw-name').value.trim();
    if (!name) { alert('Escreva o nome do jogador antes.'); return; }
    var f = new FormData(); f.append('act', del ? 'face_del' : 'face'); f.append('name', name); if (csrf) f.append(csrf.name, csrf.value); if (file) f.append('file', file);
    box.classList.add('busy');
    fetch(location.href, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      box.classList.remove('busy');
      if (j.error) { alert(j.error); return; }
      box.innerHTML = j.url ? '<img src="' + j.url + '" alt="">' : (box.classList.contains('big') ? '＋ foto' : '＋');
      var nm = (box.closest('tr') || box.closest('.stack')).querySelector('.tw-name').value.trim();
      if (j.url) F[key(nm)] = j.url; else delete F[key(nm)];
    }).catch(function (e) { box.classList.remove('busy'); alert('Falhou: ' + e); });
  }
  document.querySelectorAll('.tw-face').forEach(function (box) {
    var pick = document.createElement('input'); pick.type = 'file'; pick.accept = 'image/png,image/jpeg,image/webp'; pick.hidden = true; box.after(pick);
    pick.addEventListener('change', function () { if (pick.files[0]) sendFace(box, pick.files[0]); pick.value = ''; });
    box.addEventListener('click', function () {
      if (box.querySelector('img') && confirm('Tirar a foto deste jogador? (OK = tirar, Cancelar = trocar)')) { sendFace(box, null, true); return; }
      pick.click();
    });
    ['dragenter', 'dragover'].forEach(function (e) { box.addEventListener(e, function (ev) { ev.preventDefault(); box.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (e) { box.addEventListener(e, function (ev) { ev.preventDefault(); box.classList.remove('over'); }); });
    box.addEventListener('drop', function (ev) { var f = ev.dataTransfer.files[0]; if (f) sendFace(box, f); });
  });
  document.getElementById('tw-f').addEventListener('change', function () {
    var b = document.querySelector('button[value=suggest]');
    if (confirm('Trocar a tática monta o time de novo pela sugestão das notas. Continuar?')) { b.removeAttribute('data-confirm'); b.click(); }
  });
  var rows = function (sel, pos) {
    return Array.prototype.map.call(document.querySelectorAll(sel + ' tr'), function (tr) {
      var n = tr.querySelector('.tw-name'); if (!n) return null;
      var o = { name: n.value.trim(), team_id: +tr.querySelector('.tw-team').value || 0, rating: tr.querySelector('.tw-rating').value };
      if (pos) o.pos = tr.querySelector('.tw-pos').value;
      return o;
    }).filter(Boolean);
  };
  var obj = function (sel) { var o = {}; document.querySelectorAll(sel + ' [data-k]').forEach(function (e) { o[e.dataset.k] = e.value; }); return o; };
  document.getElementById('tw-form').addEventListener('submit', function () {
    document.getElementById('tw-payload').value = JSON.stringify({ slots: rows('#tw-slots'), bench: rows('#tw-bench', true), star: obj('#tw-star'), coach: obj('#tw-coach') });
  });
})();
</script>
<?php page_foot();
