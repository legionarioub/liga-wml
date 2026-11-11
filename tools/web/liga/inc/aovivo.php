<?php
/* A tela da partida ao vivo, no estilo da tela de partida do CM 01/02, para quem assiste (jogo.php). Os dados vêm de
 * api/aovivo.php (o mediador manda o registro da partida a cada poucos segundos). Cada espectador troca de aba à
 * vontade; nada disso chega ao jogo. As linhas de narração novas entram uma a uma, no ritmo de leitura, e o placar e
 * as estatísticas de cada leva só aparecem depois da última linha dela (sem estragar o lance).
 * Espera: $m (jogo), $home, $away (times). */
$cm_id = (int)$m['id'];
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Michroma&family=Varela+Round&display=swap" rel="stylesheet">
<style>
.cm { --cm-y: #ffe81a; --cm-c: #8be9ff; --cm-line: #2a2ad8; background: #00000c; border-radius: 10px; overflow: hidden; margin: 0 0 16px;
      font-family: 'Varela Round', 'Trebuchet MS', sans-serif; color: #fff; box-shadow: 0 8px 28px rgba(0, 0, 40, .35); position: relative; }
.cm * { box-sizing: border-box; }
.cm-title { background: #000; border-top: 3px solid var(--cm-line); border-bottom: 1px solid #10104a; padding: 14px 12px 12px; display: grid;
            grid-template-columns: 1fr auto 1fr; gap: 14px; align-items: center; font-family: 'Michroma', 'Varela Round', sans-serif; }
.cm-title .cm-h { text-align: right; } .cm-title .cm-a { text-align: left; }
.cm-title b { font-weight: 400; font-size: clamp(.8rem, 2.4vw, 1.35rem); letter-spacing: .02em; text-transform: none; }
.cm-score { font-size: clamp(1.3rem, 4.4vw, 2.3rem); color: var(--cm-y); white-space: nowrap; min-width: 3.2em; text-align: center; transition: transform .25s; }
.cm-score.bump { animation: cm-bump 1.6s ease-out; }
@keyframes cm-bump { 0% { transform: scale(1.9); color: #fff; } 60% { transform: scale(1.15); } 100% { transform: scale(1); } }
.cm-status { position: absolute; top: 6px; left: 10px; font-size: .68rem; letter-spacing: .08em; text-transform: uppercase; color: #9aa; font-family: 'Varela Round', sans-serif; }
.cm-status.live { color: #ff5a5a; } .cm-status.live::before { content: '●'; margin-right: 5px; animation: cm-blink 1.2s infinite; }
@keyframes cm-blink { 50% { opacity: .25; } }
.cm-clock { position: absolute; top: 6px; right: 10px; font-size: .78rem; color: var(--cm-c); }
.cm-tabs { display: flex; gap: 2px; background: #000; padding: 6px 6px 0; overflow-x: auto; scrollbar-width: none; }
.cm-tabs::-webkit-scrollbar { display: none; }
.cm-tabs button { flex: 1 0 auto; font: inherit; font-size: .78rem; color: #fff; background: linear-gradient(#2d1596, #1b0a66); border: 1px solid #4a3ad0; border-bottom: 0;
                  padding: 8px 12px; cursor: pointer; white-space: nowrap; border-radius: 3px 3px 0 0; }
.cm-tabs button:hover { background: linear-gradient(#3a20b4, #24107e); }
.cm-tabs button.on { border-color: var(--cm-y); color: var(--cm-y); background: linear-gradient(#1a0a5e, #0d0438); }
.cm-body { min-height: 330px; padding: 14px; background:
    repeating-linear-gradient(60deg, rgba(255, 255, 255, .035) 0 1px, transparent 1px 22px),
    repeating-linear-gradient(-60deg, rgba(255, 255, 255, .035) 0 1px, transparent 1px 22px),
    radial-gradient(ellipse at 50% 120%, #2a1410 0%, #0a0a1e 55%, #02020c 100%); }
.cm-pane { display: none; } .cm-pane.on { display: block; }
.cm-h2 { color: var(--cm-y); text-align: center; font-size: 1.05rem; margin: 0 0 10px; font-family: 'Michroma', sans-serif; font-weight: 400; }
.cm-wait { text-align: center; color: #cfd3ff; padding: 60px 10px; }
/* Panorama */
.cm-pano { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.cm-side h3 { margin: 0 0 6px; color: var(--cm-y); font-size: 1rem; font-weight: 400; border-bottom: 1px solid #23237a; padding-bottom: 4px; }
.cm-side.a h3, .cm-side.a { text-align: right; }
.cm-ev { list-style: none; margin: 0; padding: 0; font-size: .9rem; min-height: 54px; }
.cm-ev li { padding: 2px 0; } .cm-ev small { color: var(--cm-c); margin: 0 4px; }
.cm-last { margin-top: 14px; background: rgba(0, 0, 0, .55); border: 1px solid #1c1c6a; padding: 8px 10px; grid-column: 1 / -1; min-height: 150px; }
.cm-last p { margin: 0; padding: 3px 0; font-size: .92rem; color: #dfe2ff; display: grid; grid-template-columns: 4.2em 1fr; }
.cm-last p i { color: var(--cm-c); font-style: normal; } .cm-last p.goal { color: #ff6a5a; } .cm-last p:last-child { color: #fff; }
.cm-bar { grid-column: 1 / -1; height: 5px; background: #12124a; border-radius: 3px; overflow: hidden; }
.cm-bar i { display: block; height: 100%; background: linear-gradient(90deg, #2a2ad8, var(--cm-c)); width: 0; transition: width 1s linear; }
/* Estatísticas */
.cm-stats { width: 100%; max-width: 620px; margin: 0 auto; border-collapse: collapse; }
.cm-stats td { padding: 5px 6px; font-size: .92rem; }
.cm-stats td.l { text-align: center; color: #fff; width: 44%; }
.cm-stats td.v { color: var(--cm-y); width: 28%; font-size: 1rem; } .cm-stats td.v.h { text-align: right; }
.cm-stats tr:nth-child(odd) td { background: rgba(20, 20, 90, .35); }
.cm-stats th { color: var(--cm-c); font-weight: 400; padding: 4px 6px 8px; font-size: .95rem; } .cm-stats th.h { text-align: right; } .cm-stats th.a { text-align: left; }
.cm-meter { display: flex; height: 4px; margin-top: 3px; background: #101040; } .cm-meter i { background: var(--cm-y); } .cm-meter b { background: var(--cm-c); margin-left: auto; }
/* Relatório */
.cm-rep { max-height: 420px; overflow-y: auto; background: rgba(0, 0, 0, .5); border: 1px solid #1c1c6a; padding: 8px 10px; }
.cm-rep p { margin: 0; padding: 2px 0; font-size: .9rem; display: grid; grid-template-columns: 4.2em 1fr; color: #e8eaff; }
.cm-rep p i { color: var(--cm-c); font-style: normal; } .cm-rep p.goal { color: #ff6a5a; } .cm-rep p.card { color: var(--cm-y); }
/* Dados / Classificações */
.cm-scroll { overflow-x: auto; }
.cm-tbl { width: 100%; border-collapse: collapse; font-size: .84rem; white-space: nowrap; }
.cm-tbl th { color: var(--cm-c); font-weight: 400; text-align: center; padding: 4px 6px; border-bottom: 1px solid #23237a; }
.cm-tbl td { padding: 4px 6px; text-align: center; color: var(--cm-y); } .cm-tbl td.n { text-align: left; color: #fff; } .cm-tbl td.num { color: #9aa0d8; }
.cm-tbl tr:nth-child(even) td { background: rgba(20, 20, 90, .35); } .cm-tbl tr.off td.n { color: #8d91b8; } .cm-tbl tr.sub td.n::after { content: ' ▲'; color: #5fe07a; font-size: .7em; }
.cm-tbl tr.out td.n::after { content: ' ▼'; color: #ff6a5a; font-size: .7em; }
.cm-rat { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.cm-rat h3 { margin: 0 0 6px; color: var(--cm-y); font-size: .95rem; font-weight: 400; text-align: center; }
.r9 { color: #5fe07a !important; } .r7 { color: var(--cm-y) !important; } .r5 { color: #ffae42 !important; } .r3 { color: #ff6a5a !important; }
/* Narração */
.cm-comm { background: #000; border-top: 1px solid #1c1c6a; padding: 12px 14px; display: grid; grid-template-columns: auto 1fr; gap: 14px; align-items: center; min-height: 58px; }
.cm-comm .cm-min { color: var(--cm-c); font-size: .95rem; white-space: nowrap; }
.cm-comm .cm-text { font-size: clamp(.95rem, 2.6vw, 1.25rem); color: #fff; }
.cm-comm.goal { animation: cm-goal 1.2s 3; } .cm-comm.goal .cm-text { color: var(--cm-y); }
@keyframes cm-goal { 0%, 100% { background: #000; } 50% { background: #7a0f0f; } }
@media (max-width: 640px) { .cm-pano, .cm-rat { grid-template-columns: 1fr; } .cm-side.a h3, .cm-side.a { text-align: left; } .cm-body { padding: 10px; min-height: 260px; } }
</style>
<div class="cm" id="cm" data-m="<?= $cm_id ?>">
  <span class="cm-status" id="cm-status">Ao vivo</span><span class="cm-clock" id="cm-clock"></span>
  <div class="cm-title"><b class="cm-h"><?= h($home['name']) ?></b><span class="cm-score" id="cm-score">– x –</span><b class="cm-a"><?= h($away['name']) ?></b></div>
  <div class="cm-tabs" id="cm-tabs">
    <button class="on" data-p="pano">Panorama Jogo</button><button data-p="stats">Estatísticas Jogo</button><button data-p="rep">Relatório Jogo</button>
    <button data-p="dh">Dados <?= h($home['name']) ?></button><button data-p="da">Dados <?= h($away['name']) ?></button><button data-p="rat">Classificações Jogadores</button>
  </div>
  <div class="cm-body">
    <div class="cm-wait" id="cm-wait">A partida ainda não começou. Esta tela se atualiza sozinha.</div>
    <div class="cm-pane on" id="cm-pano" hidden>
      <div class="cm-pano">
        <div class="cm-bar"><i id="cm-prog"></i></div>
        <div class="cm-side h"><h3><?= h($home['name']) ?></h3><ul class="cm-ev" id="cm-evh"></ul></div>
        <div class="cm-side a"><h3><?= h($away['name']) ?></h3><ul class="cm-ev" id="cm-eva"></ul></div>
        <div class="cm-last" id="cm-last"></div>
      </div>
    </div>
    <div class="cm-pane" id="cm-stats"><h2 class="cm-h2">Estatísticas Jogo</h2><table class="cm-stats" id="cm-st"></table></div>
    <div class="cm-pane" id="cm-rep"><h2 class="cm-h2">Relatório Jogo</h2><div class="cm-rep" id="cm-replist"></div></div>
    <div class="cm-pane" id="cm-dh"><h2 class="cm-h2">Dados <?= h($home['name']) ?></h2><div class="cm-scroll"><table class="cm-tbl" id="cm-th"></table></div></div>
    <div class="cm-pane" id="cm-da"><h2 class="cm-h2">Dados <?= h($away['name']) ?></h2><div class="cm-scroll"><table class="cm-tbl" id="cm-ta"></table></div></div>
    <div class="cm-pane" id="cm-rat"><h2 class="cm-h2">Classificações Jogadores</h2><div class="cm-rat">
      <div><h3><?= h($home['name']) ?></h3><table class="cm-tbl" id="cm-rh"></table></div>
      <div><h3><?= h($away['name']) ?></h3><table class="cm-tbl" id="cm-ra"></table></div></div></div>
  </div>
  <div class="cm-comm" id="cm-comm"><span class="cm-min" id="cm-min"></span><span class="cm-text" id="cm-text">Aguardando o início da partida…</span></div>
</div>
<script>
(function () {
  const $ = id => document.getElementById(id), root = $('cm'), M = root.dataset.m;
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  /* ids dos lances no registro do jogo: 140 gol, 183 segundo amarelo, 184 vermelho, 185 amarelo */
  const isGoal = id => id === 140, isCard = id => id === 183 || id === 184 || id === 185;
  let lines = [], shown = null, queue = [], pending = null, first = true, timer = null, lastScore = '';

  document.querySelectorAll('#cm-tabs button').forEach(b => b.onclick = () => {
    document.querySelectorAll('#cm-tabs button').forEach(x => x.classList.toggle('on', x === b));
    document.querySelectorAll('.cm-pane').forEach(p => p.classList.toggle('on', p.id === 'cm-' + b.dataset.p));
  });

  const ICON = { goal: '⚽', pen: '⚽ (pên.)', own: '⚽ (contra)', yellow: '🟨', red: '🟥', injury: '🚑' };
  const rcls = r => r >= 9 ? 'r9' : r >= 7 ? 'r7' : r >= 5 ? 'r5' : 'r3';
  const frac = (a, b) => b ? a + '/' + b : '-';

  function render(d) {
    shown = d;
    $('cm-wait').hidden = true; $('cm-pano').hidden = false;
    const sc = d.hg + ' x ' + d.ag;
    if (sc !== lastScore) { $('cm-score').textContent = sc; if (lastScore && !first) { $('cm-score').classList.remove('bump'); void $('cm-score').offsetWidth; $('cm-score').classList.add('bump'); } lastScore = sc; }
    const min = Math.min(d.minute + (d.offset || 0), 120);
    $('cm-clock').textContent = d.over ? 'Fim de jogo' : min + ' min';
    $('cm-prog').style.width = Math.min(100, min / 90 * 100) + '%';
    const st = $('cm-status');
    st.textContent = d.over ? 'Encerrado' : 'Ao vivo'; st.classList.toggle('live', !d.over);
    for (const sd of ['home', 'away'])
      $(sd === 'home' ? 'cm-evh' : 'cm-eva').innerHTML = d.events.filter(e => e.side === sd).sort((a, b) => a.minute - b.minute)
        .map(e => `<li>${ICON[e.type] || '•'} ${esc(e.player)}<small>${e.minute + (d.offset || 0)}'</small></li>`).join('') || '<li style="color:#8d91b8">—</li>';
    const T = d.teams || {}, h = T.home || {}, a = T.away || {};
    const rows = [['Finalizações', 'shots'], ['No alvo', 'on_target'], ['Para fora', 'off_target'], ['Escanteios', 'corners'], ['Tiros livres', 'free_kicks'],
      ['Laterais', 'throw_ins'], ['Faltas', 'fouls'], ['Impedimentos', 'offsides'], ['Cartões amarelos', 'yellow'], ['Cartões vermelhos', 'red'],
      ['Passes certos', 'pass_pct', '%'], ['Desarmes certos', 'tackle_pct', '%'], ['Cabeceios ganhos', 'header_pct', '%'], ['Posse de bola', 'possession', '%']];
    $('cm-st').innerHTML = `<tr><th class="h">${esc(root.querySelector('.cm-h').textContent)}</th><th></th><th class="a">${esc(root.querySelector('.cm-a').textContent)}</th></tr>` +
      rows.map(([l, k, u]) => { const x = h[k], y = a[k], f = v => v === undefined || v < 0 ? '-' : v + (u || ''), t = (x > 0 ? x : 0) + (y > 0 ? y : 0);
        return `<tr><td class="v h">${f(x)}</td><td class="l">${l}<div class="cm-meter"><i style="width:${t ? (x > 0 ? x : 0) / t * 50 : 0}%"></i><b style="width:${t ? (y > 0 ? y : 0) / t * 50 : 0}%"></b></div></td><td class="v">${f(y)}</td></tr>`; }).join('');
    for (const sd of ['home', 'away']) {
      const ps = (d.players || []).filter(p => p.side === sd).sort((x, y) => x.slot - y.slot);
      const cls = p => (p.slot >= 11 ? 'sub ' : '') + (p.sub_off > 0 || p.red_min > 0 ? 'out off' : '');
      $(sd === 'home' ? 'cm-th' : 'cm-ta').innerHTML = '<tr><th>Nº</th><th style="text-align:left">Jogador</th><th>Nota</th><th>Gols</th><th>Ass</th><th>Fin (alvo)</th><th>Passes</th><th>Desarmes</th><th>Cabeceios</th><th>Int</th><th>Faltas</th><th>Cond</th></tr>' +
        ps.map(p => `<tr class="${cls(p)}"><td class="num">${p.shirt}</td><td class="n">${esc(p.name)}${p.captain ? ' (C)' : ''}${p.yellow ? ' 🟨' : ''}${p.red ? ' 🟥' : ''}</td>
          <td class="${p.rating ? rcls(p.rating) : ''}">${p.rating || '-'}</td><td>${p.goals || '-'}</td><td>${p.assists || '-'}</td><td>${p.shots ? p.shots + ' (' + p.on_target + ')' : '-'}</td>
          <td>${frac(p.passes_completed, p.passes)}</td><td>${frac(p.tackles_won, p.tackles)}</td><td>${frac(p.headers_won, p.headers)}</td><td>${p.interceptions || '-'}</td><td>${p.fouls || '-'}</td><td>${p.condition > 0 ? p.condition + '%' : '-'}</td></tr>`).join('');
      $(sd === 'home' ? 'cm-rh' : 'cm-ra').innerHTML = ps.map(p => `<tr class="${cls(p)}"><td class="num">${p.shirt}</td><td class="n">${esc(p.name)}</td><td class="${p.rating ? rcls(p.rating) : ''}">${p.rating || '-'}</td></tr>`).join('');
    }
  }

  function lineHtml(l, prevMin, off) {
    const m = l[0] + (off || 0);
    return `<p class="${isGoal(l[1]) || l[1] === 184 ? 'goal' : isCard(l[1]) ? 'card' : ''}"><i>${m !== prevMin ? m + ' min' : ''}</i><span>${esc(l[2])}</span></p>`;
  }
  function drawLines(off) {
    let prev = -1, html = '';
    for (const l of lines) { html += lineHtml(l, prev, off); prev = l[0] + (off || 0); }
    const box = $('cm-replist'), stick = box.scrollTop + box.clientHeight >= box.scrollHeight - 30;
    box.innerHTML = html;
    if (stick) box.scrollTop = box.scrollHeight;
    const tail = lines.slice(-6);
    prev = -1;
    $('cm-last').innerHTML = tail.map(l => { const s = lineHtml(l, prev, off); prev = l[0] + (off || 0); return s; }).join('');
    const cur = lines[lines.length - 1];
    if (cur) { $('cm-min').textContent = (cur[0] + (off || 0)) + ' min'; $('cm-text').textContent = cur[2]; }
  }
  function step() {
    timer = null;
    const off = (pending || shown || {}).offset || 0;
    if (queue.length) {
      const l = queue.shift();
      lines.push(l);
      drawLines(off);
      const c = $('cm-comm');
      c.classList.remove('goal');
      if (isGoal(l[1])) { void c.offsetWidth; c.classList.add('goal'); }
    }
    if (!queue.length && pending) { render(pending); pending = null; }
    if (queue.length) timer = setTimeout(step, Math.max(900, Math.min(2600, 600 + queue[0][2].length * 28)) / (queue.length > 8 ? 3 : 1));
  }

  async function poll() {
    try {
      const r = await fetch('api/aovivo.php?m=' + M + '&n=' + (lines.length + queue.length), { cache: 'no-store' }), j = await r.json();
      const d = j.data;
      if (d) {
        if (d.from < lines.length + queue.length) { lines = []; queue = []; first = true; }       /* o mediador recomeçou a partida */
        const fresh = d.lines; delete d.lines;
        if (first) { lines = lines.concat(fresh); render(d); drawLines(d.offset); first = false; }
        else { queue = queue.concat(fresh); pending = d; if (!timer) step(); }
      } else if (j.status !== 'scheduled') $('cm-wait').textContent = 'Sem transmissão para este jogo.';
      setTimeout(poll, d && d.over ? 30000 : 3000);
    } catch (e) { setTimeout(poll, 6000); }
  }
  poll();
})();
</script>
