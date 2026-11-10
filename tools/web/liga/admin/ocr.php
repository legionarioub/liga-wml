<?php
/* Jogo feito fora do mediador (host manual): a moderação envia os prints do jogo, o site lê placar, gols, cartões,
 * lesões, estatísticas e a tabela de jogadores (assets/ocr.js, no navegador), e a moderação confere, corrige e salva.
 * Os prints ficam na página do jogo como os do mediador. */
require __DIR__ . '/../inc/layout.php';
require __DIR__ . '/../inc/match_actions.php';

require_mod();
$m = one('SELECT * FROM matches WHERE id = ?', [(int)($_GET['m'] ?? 0)]);
if (!$m) redirect('admin/');
$comp = one('SELECT * FROM comps WHERE id = ?', [$m['comp_id']]);
$home = team((int)$m['home_id']);
$away = team((int)$m['away_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (($_POST['act'] ?? '') === 'upload') {
        $n = 0;
        $f = $_FILES['shots'] ?? null;
        for ($i = 0; $f && $i < count((array)$f['name']); $i++) {
            if (!is_uploaded_file($f['tmp_name'][$i] ?? '')) continue;
            try {
                $label = 'Print ' . preg_replace('/\.[a-z]+$/i', '', (string)$f['name'][$i]);
                ins('shots', ['match_id' => $m['id'], 'label' => mb_substr($label, 0, 80), 'file' => save_shot((int)$m['id'], $f['tmp_name'][$i], $label), 'created' => now()]);
                $n++;
            } catch (RuntimeException $e) { flash($e->getMessage(), 'err'); }
        }
        if ($n) flash("$n print(s) enviado(s). Marque os que quer ler e clique em Ler prints.");
        redirect('admin/ocr.php?m=' . $m['id']);
    }
    /* salvar o que a moderação conferiu (JSON) */
    $in = json_decode($_POST['payload'] ?? '', true) ?: [];
    try {
        $events = [];
        foreach ($in['events'] ?? [] as $e)
            if (trim((string)($e['player'] ?? '')) !== '' && isset(EVENT_TYPES[$e['type'] ?? '']))
                $events[] = ['side' => $e['side'] === 'away' ? 'away' : 'home', 'type' => $e['type'], 'minute' => ($e['minute'] ?? '') === '' ? null : (int)$e['minute'],
                             'player' => trim($e['player']), 'info' => ''];
        $ratings = [];
        foreach ($in['players'] ?? [] as $p) if (!empty($p['rating'])) $ratings[] = ['side' => $p['side'], 'player' => $p['name'], 'rating' => (int)$p['rating']];
        save_result($m, ['hg' => (int)($in['hg'] ?? -1), 'ag' => (int)($in['ag'] ?? -1), 'events' => $events,
                         'report' => ['ratings' => $ratings, 'source' => 'prints']], 'leitura dos prints, conferida por ' . (me()['name'] ?? 'moderação'));
        $m = one('SELECT * FROM matches WHERE id = ?', [$m['id']]);
        if (!empty($in['players']) || !empty($in['teams'])) save_stats($m, ['teams' => $in['teams'] ?? [], 'players' => $in['players'] ?? [], 'lines' => []]);
        if (!empty($in['approve'])) {
            upd('matches', ['status' => 'approved', 'approved_by' => me()['id'], 'approved_at' => now()], 'id = ?', [$m['id']]);
            logmsg((int)$m['id'], 'Resultado aprovado (lido dos prints)');
        }
        flash('Resultado salvo' . (!empty($in['approve']) ? ' e aprovado' : ' como preliminar') . '.');
        redirect('jogo.php?id=' . $m['id']);
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'err');
        redirect('admin/ocr.php?m=' . $m['id']);
    }
}

$shots = all('SELECT * FROM shots WHERE match_id = ? ORDER BY id', [$m['id']]);
$season = (int)($comp['season_id'] ?? 0);
$roster = function (int $tid) use ($season) {
    $names = array_column(all('SELECT player FROM team_players WHERE team_id = ? AND season_id = ? ORDER BY ord', [$tid, $season]), 'player');
    $names = array_merge($names, array_column(all('SELECT DISTINCT player FROM match_players WHERE team_id = ?', [$tid]), 'player'));
    return array_values(array_unique($names));
};
$info = ['home' => ['name' => $home['name'], 'game' => $home['game_name'] ?: $home['name'], 'roster' => $roster((int)$home['id'])],
         'away' => ['name' => $away['name'], 'game' => $away['game_name'] ?: $away['name'], 'roster' => $roster((int)$away['id'])],
         'types' => EVENT_TYPES];
page_head('Ler prints · ' . $home['name'] . ' x ' . $away['name'], $comp);
?>
<p><a href="../jogo.php?id=<?= (int)$m['id'] ?>">‹ <?= h($home['name']) ?> x <?= h($away['name']) ?></a></p>
<h1>Resultado pelos prints</h1>
<p class="muted">Para jogo feito fora do mediador (host manual). Envie os prints da janela do jogo: <b>Panorama Jogo</b> (placar, gols, lesões,
  expulsões), <b>Estatísticas Jogo</b> e <b>Dados</b> de cada time (notas e números dos jogadores). O site lê e preenche o formulário; confira tudo,
  corrija o que estiver errado e salve. Cartões amarelos: os prints só mostram quantos cada time levou, então escolha os jogadores.</p>

<div class="grid2">
  <div class="card">
    <h2>1. Prints do jogo</h2>
    <form method="post" enctype="multipart/form-data" class="row" style="align-items:end"><?= csrf_field() ?>
      <label>Enviar prints (PNG/JPG, vários de uma vez)<input type="file" name="shots[]" accept="image/png,image/jpeg,image/webp" multiple></label>
      <button class="btn ghost" name="act" value="upload" style="flex:0 0 auto">Enviar</button>
    </form>
    <div class="ocr-shots">
      <?php foreach ($shots as $s): ?>
        <label class="ocr-shot"><input type="checkbox" value="<?= h($s['file']) ?>" checked>
          <img src="../<?= h($s['file']) ?>" alt=""><small><?= h($s['label']) ?></small></label>
      <?php endforeach ?>
      <?php if (!$shots): ?><p class="muted">Nenhum print ainda.</p><?php endif ?>
    </div>
    <p><button class="btn" id="ocr-go" <?= $shots ? '' : 'disabled' ?>>2. Ler prints marcados</button></p>
    <p class="muted" id="ocr-status"></p>
  </div>
  <div class="card" id="ocr-log-card" hidden><h2>O que foi lido</h2><ul class="list" id="ocr-log"></ul></div>
</div>

<form class="card" id="ocr-form" hidden>
  <h2>3. Confira e salve</h2>
  <div class="row" style="align-items:end;max-width:520px">
    <label><?= h($home['name']) ?><input type="number" min="0" id="f-hg"></label>
    <label><?= h($away['name']) ?><input type="number" min="0" id="f-ag"></label>
  </div>
  <h3>Súmula</h3>
  <div class="scroll-x"><table class="tbl" id="f-events"><tr><th class="t">Time</th><th class="t">Evento</th><th>Min</th><th class="t">Jogador</th><th class="t">Lido</th><th></th></tr></table></div>
  <p><button type="button" class="btn ghost small" id="f-add">+ evento</button></p>
  <h3>Estatísticas dos times</h3>
  <div class="scroll-x"><table class="tbl" id="f-teams"></table></div>
  <h3>Jogadores</h3>
  <div id="f-players"></div>
  <datalist id="dl-home"><?php foreach ($info['home']['roster'] as $n) echo '<option value="' . h($n) . '">' ?></datalist>
  <datalist id="dl-away"><?php foreach ($info['away']['roster'] as $n) echo '<option value="' . h($n) . '">' ?></datalist>
  <p><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="f-approve"> Aprovar já (senão fica como resultado preliminar)</label></p>
  <p><button class="btn green" id="f-save">Salvar resultado</button></p>
</form>
<form method="post" id="ocr-post" hidden><?= csrf_field() ?><input type="hidden" name="payload"></form>

<script src="../assets/ocr/tesseract.min.js"></script>
<script src="../assets/ocr.js?v=2"></script>
<script>
(function () {
  const INFO = <?= json_encode($info, JSON_UNESCAPED_UNICODE) ?>;
  const $ = id => document.getElementById(id);
  const st = t => { $('ocr-status').textContent = t; };
  const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => '&#' + c.charCodeAt(0) + ';');
  const sim = (a, b) => { a = OCR.fold(a); b = OCR.fold(b); if (!a || !b) return 0; return a.includes(b) || b.includes(a) ? 1 : 0; };
  const R = { hg: null, ag: null, events: [], teams: { home: {}, away: {} }, players: { home: [], away: [] } };

  $('ocr-go').onclick = async () => {
    const files = [...document.querySelectorAll('.ocr-shot input:checked')].map(i => i.value);
    $('ocr-go').disabled = true;
    $('ocr-log-card').hidden = false;
    const log = (t, cls) => { const li = document.createElement('li'); li.innerHTML = t; if (cls) li.className = cls; $('ocr-log').appendChild(li); };
    let swapped = null, yellows = { home: 0, away: 0 }, votes = {};
    R.hg = R.ag = null; R.events = []; R.teams = { home: {}, away: {} }; R.players = { home: [], away: [] };
    for (let i = 0; i < files.length; i++) {
      st(`Lendo print ${i + 1} de ${files.length}…`);
      let r;
      try { r = await OCR.readShot('../' + files[i], st); } catch (e) { log('⚠ ' + esc(files[i]) + ': ' + esc(e.message || e)); continue; }
      if (r.error) { log('⚠ ' + esc(r.error)); continue; }
      if (r.skip) { log('· ' + esc(files[i].split('/').pop()) + ': tela ' + esc(r.type || 'não reconhecida') + ' (não usada)'); continue; }
      /* o mandante do print é o do jogo? (host manual pode ter montado ao contrário) */
      if (swapped === null && r.header) {
        const a = Math.max(sim(r.header.home, INFO.home.name), sim(r.header.home, INFO.home.game)),
              b = Math.max(sim(r.header.home, INFO.away.name), sim(r.header.home, INFO.away.game));
        swapped = b > a;
      }
      const side = s => swapped ? (s === 'home' ? 'away' : 'home') : s;
      /* placar: o que mais aparece no topo dos prints (o Panorama vale 2) */
      if (r.header && Number.isInteger(r.header.hg) && Number.isInteger(r.header.ag)) {
        const k = swapped ? r.header.ag + 'x' + r.header.hg : r.header.hg + 'x' + r.header.ag;
        votes[k] = (votes[k] || 0) + (r.type === 'panorama' ? 2 : 1);
        const best = Object.keys(votes).sort((x, y) => votes[y] - votes[x])[0].split('x');
        R.hg = +best[0]; R.ag = +best[1];
      }
      if (r.type === 'panorama') {
        for (const e of r.events) R.events.push({ side: side(e.side), type: e.type, minute: e.minute, player: OCR.matchName(e.player, INFO[side(e.side)].roster), raw: e.raw });
        log('✔ Panorama: ' + r.events.length + ' lance(s)');
      }
      if (r.type === 'estatisticas') {
        R.teams[side('home')] = r.teams.home; R.teams[side('away')] = r.teams.away;
        yellows = { home: R.teams.home.yellow || 0, away: R.teams.away.yellow || 0 };
        log('✔ Estatísticas Jogo');
      }
      if (r.type === 'dados_home' || r.type === 'dados_away') {
        const s = side(r.type === 'dados_home' ? 'home' : 'away');
        R.players[s] = r.players.map(p => Object.assign({}, p, { name: OCR.matchName(p.name, INFO[s].roster), raw: p.name }));
        log('✔ Dados ' + esc(INFO[s].name) + ': ' + r.players.length + ' jogador(es)');
      }
    }
    /* cartões da tabela dos Dados (o ícone antes do nome); a expulsão do Panorama já tem o minuto */
    for (const s of ['home', 'away']) for (const p of R.players[s]) {
      if (p.yellow) R.events.push({ side: s, type: 'yellow', minute: '', player: p.name, raw: 'Dados: cartão amarelo' });
      if (p.red && !R.events.some(e => e.side === s && e.type === 'red' && e.player === p.name))
        R.events.push({ side: s, type: 'red', minute: p.red_min || '', player: p.name, raw: 'Dados: cartão vermelho' });
    }
    /* amarelos que os Dados não mostraram: pela quantidade das Estatísticas, uma linha por cartão para escolher o jogador */
    for (const s of ['home', 'away']) {
      const have = R.events.filter(e => e.side === s && e.type === 'yellow').length;
      for (let k = have; k < (yellows[s] || 0); k++) R.events.push({ side: s, type: 'yellow', minute: '', player: '', raw: 'amarelo (escolha o jogador)' });
    }
    /* assistências: dos Dados */
    for (const s of ['home', 'away']) for (const p of R.players[s]) for (let k = 0; k < (p.assists || 0); k++)
      R.events.push({ side: s, type: 'assist', minute: '', player: p.name, raw: 'Dados: assistência' });
    st(swapped ? 'Pronto. O mandante dos prints é o visitante deste jogo: os lados foram trocados.' : 'Pronto. Confira tudo abaixo.');
    render();
  };

  const TYPES = Object.entries(INFO.types).filter(([k]) => !['suspend', 'injury_out', 'clear'].includes(k));
  function evRow(e) {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td class="t"><select data-k="side"><option value="home">${esc(INFO.home.name)}</option><option value="away">${esc(INFO.away.name)}</option></select></td>
      <td class="t"><select data-k="type">${TYPES.map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select></td>
      <td><input data-k="minute" type="number" min="0" style="width:64px"></td>
      <td class="t"><input data-k="player" style="min-width:170px"></td><td class="t"><small class="muted">${esc(e.raw || '')}</small></td>
      <td><button type="button" class="btn ghost small">✕</button></td>`;
    tr.querySelector('[data-k=side]').value = e.side; tr.querySelector('[data-k=type]').value = e.type;
    tr.querySelector('[data-k=minute]').value = e.minute == null ? '' : e.minute; tr.querySelector('[data-k=player]').value = e.player || '';
    const sync = () => tr.querySelector('[data-k=player]').setAttribute('list', 'dl-' + tr.querySelector('[data-k=side]').value);
    tr.querySelector('[data-k=side]').onchange = sync; sync();
    if (!e.player) tr.classList.add('need');
    tr.querySelector('button').onclick = () => tr.remove();
    return tr;
  }
  const STAT_LABELS = { shots: 'Remates', on_target: 'No alvo', off_target: 'Ao lado', corners: 'Cantos', free_kicks: 'Livres', throw_ins: 'Lançamentos',
    fouls: 'Faltas', offsides: 'Foras de jogo', pass_pct: 'Passes certos %', tackle_pct: 'Desarmes %', header_pct: 'Cabeceios %', yellow: 'Amarelos', red: 'Vermelhos', possession: 'Posse %' };
  const PCOLS = [['shirt', 'Nº'], ['rating', 'Nota'], ['goals', 'G'], ['assists', 'Ast'], ['shots', 'Chu'], ['on_target', 'Alv'], ['passes', 'Pas'],
    ['passes_completed', 'PaC'], ['key_passes', 'PChv'], ['tackles', 'Des'], ['tackles_won', 'DGnh'], ['headers', 'Cab'], ['headers_won', 'CGnh'],
    ['condition', 'Con'], ['sub_on', 'Entrou'], ['sub_off', 'Saiu']];
  function render() {
    $('ocr-form').hidden = false;
    $('f-hg').value = R.hg == null ? '' : R.hg; $('f-ag').value = R.ag == null ? '' : R.ag;
    const ev = $('f-events');
    while (ev.rows.length > 1) ev.deleteRow(1);
    for (const e of R.events) ev.appendChild(evRow(e));
    $('f-teams').innerHTML = `<tr><th class="t"></th><th>${esc(INFO.home.name)}</th><th>${esc(INFO.away.name)}</th></tr>` +
      Object.entries(STAT_LABELS).map(([k, l]) => `<tr><td class="t">${l}</td>` + ['home', 'away'].map(s =>
        `<td><input type="number" data-s="${s}" data-k="${k}" value="${R.teams[s][k] == null ? '' : R.teams[s][k]}" style="width:80px"></td>`).join('') + '</tr>').join('');
    $('f-players').innerHTML = ['home', 'away'].map(s => `<h4>${esc(INFO[s].name)}</h4><div class="scroll-x"><table class="tbl ocr-pl" data-s="${s}">
      <tr><th class="t">Jogador</th>${PCOLS.map(([, l]) => `<th>${l}</th>`).join('')}<th></th></tr>
      ${R.players[s].map(p => `<tr><td class="t"><input data-k="name" list="dl-${s}" value="${esc(p.name)}" title="lido: ${esc(p.raw)}" style="min-width:160px"></td>` +
        PCOLS.map(([k]) => `<td><input type="number" data-k="${k}" value="${p[k] == null ? '' : p[k]}" style="width:54px"></td>`).join('') +
        `<td><button type="button" class="btn ghost small" onclick="this.closest('tr').remove()">✕</button></td></tr>`).join('')}
      </table></div>`).join('');
  }
  $('f-add').onclick = () => $('f-events').appendChild(evRow({ side: 'home', type: 'goal', minute: '', player: '' }));
  $('f-save').onclick = ev => {
    ev.preventDefault();
    const out = { hg: $('f-hg').value, ag: $('f-ag').value, events: [], teams: { home: {}, away: {} }, players: [], approve: $('f-approve').checked };
    if (out.hg === '' || out.ag === '') { alert('Informe o placar.'); return; }
    for (const tr of [...$('f-events').rows].slice(1)) {
      const g = k => tr.querySelector(`[data-k=${k}]`).value;
      if (!g('player').trim()) continue;
      out.events.push({ side: g('side'), type: g('type'), minute: g('minute'), player: g('player') });
    }
    for (const i of $('f-teams').querySelectorAll('input')) if (i.value !== '') out.teams[i.dataset.s][i.dataset.k] = +i.value;
    for (const t of document.querySelectorAll('.ocr-pl')) for (const tr of [...t.rows].slice(1)) {
      const p = { side: t.dataset.s };
      for (const i of tr.querySelectorAll('input')) p[i.dataset.k] = i.dataset.k === 'name' ? i.value.trim() : (i.value === '' ? null : +i.value);
      if (p.name) { p.yellow = out.events.filter(e => e.side === p.side && e.type === 'yellow' && e.player === p.name).length;
                    p.red = out.events.filter(e => e.side === p.side && e.type === 'red' && e.player === p.name).length; out.players.push(p); }
    }
    if (!confirm(`Salvar ${INFO.home.name} ${out.hg} x ${out.ag} ${INFO.away.name} com ${out.events.length} evento(s)` + (out.approve ? ' e aprovar' : '') + '?')) return;
    const f = $('ocr-post');
    f.payload.value = JSON.stringify(out);
    f.submit();
  };
})();
</script>
<?php page_foot();
