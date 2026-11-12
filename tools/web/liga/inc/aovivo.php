<?php
/* A tela da partida ao vivo para quem assiste (jogo.php), desenhada como a tela de partida do CM 01/02: a coluna da
 * esquerda com o minuto, o placar com os nomes nas cores do uniforme e as caixas dos gols, quatro abas em cima
 * (Panorama, Estatísticas, Zonas de Ação, Relatório), quatro embaixo (Dados dos dois times, Classificações Jogadores,
 * Últimos Resultados) e a faixa de baixo: no Panorama a narração fica no quadro do meio, nas outras abas ela corre na
 * faixa. Os dados vêm de api/aovivo.php (o mediador manda o registro da partida a cada poucos segundos); cada
 * espectador troca de aba à vontade e nada disso chega ao jogo. As linhas novas entram uma a uma, no ritmo em que o jogo
 * as narra (a velocidade de narração dos técnicos), e o placar e os números de cada leva só mudam depois da última linha dela.
 * Espera: $m (jogo), $home, $away (times). */
$cm_id = (int)$m['id'];
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Russo+One&family=Varela+Round&display=swap" rel="stylesheet">
<style>
.cmx { --y: #ffe600; --c: #7fe6ff; --tab1: #2e1a8c; --tab2: #160a5a; --edge: #0d0d3a; --hc: #000; --hf: #fff; --ac: #7ed957; --af: #000;
       position: relative; margin: 0 0 16px; border-radius: 6px; overflow: hidden; color: #fff; font-family: 'Varela Round', 'Trebuchet MS', sans-serif;
       background: #04040e; box-shadow: 0 10px 30px rgba(0, 0, 30, .45); user-select: none; }
.cmx * { box-sizing: border-box; }
.cmx-bg { position: absolute; inset: 0; pointer-events: none;
  background:
    radial-gradient(ellipse 60% 45% at 82% 12%, rgba(255, 255, 255, .16), transparent 60%),
    radial-gradient(ellipse 30% 25% at 18% 30%, rgba(255, 255, 255, .10), transparent 60%),
    repeating-linear-gradient(58deg, rgba(220, 220, 255, .07) 0 1.2px, transparent 1.2px 26px),
    repeating-linear-gradient(-58deg, rgba(220, 220, 255, .07) 0 1.2px, transparent 1.2px 26px),
    radial-gradient(ellipse 120% 70% at 50% 115%, #3a1a0c 0%, #1a0d10 40%, #070712 70%); }
.cmx-grid { position: relative; display: grid; grid-template-columns: 96px 1fr; gap: 8px; padding: 8px; }
/* coluna da esquerda */
.cmx-left { display: flex; flex-direction: column; gap: 4px; }
.cmx-min { background: #000; border: 1px solid #222; color: var(--y); font-family: 'Russo One', sans-serif; font-size: 2rem; text-align: center; padding: 8px 0 6px; line-height: 1; }
.cmx-arr { display: grid; grid-template-columns: 1fr 1fr; gap: 3px; } .cmx-arr span { background: #050530; border: 1px solid #1a1a5a; color: var(--y); text-align: center; padding: 6px 0; font-size: .9rem; }
.cmx-lb { background: rgba(0, 0, 0, .78); border: 1px solid #1e1e1e; text-align: center; font-size: .78rem; padding: 9px 4px; line-height: 1.25; color: #fff; }
.cmx-lb.live { color: #ff5555; } .cmx-lb.live::before { content: '●'; display: block; animation: cmx-blink 1.2s infinite; }
@keyframes cmx-blink { 50% { opacity: .2; } }
/* placar */
.cmx-top { display: grid; grid-template-columns: 1fr 64px 64px 1fr; gap: 6px; height: 72px; }
.cmx-team { display: flex; align-items: center; justify-content: center; font-family: 'Russo One', sans-serif; font-size: clamp(.95rem, 2.5vw, 1.8rem); padding: 0 10px;
            border: 3px solid; border-color: #6a6af0 #1a1a80 #1a1a80 #6a6af0; text-align: center; line-height: 1.05; overflow: hidden; }
.cmx-team.h { background: var(--hc); color: var(--hf); } .cmx-team.a { background: var(--ac); color: var(--af); border-color: #c8f0b8 #3a7a2a #3a7a2a #c8f0b8; }
.cmx-goal { background: linear-gradient(#f4f4f4, #c9c9c9 55%, #b0b0b0); border: 3px solid; border-color: #fff #777 #777 #fff; color: #111;
            font-family: 'Russo One', sans-serif; font-size: 2.3rem; display: flex; align-items: center; justify-content: center; }
.cmx-goal.bump { animation: cmx-bump 1.6s ease-out; }
@keyframes cmx-bump { 0% { background: #ffe600; transform: scale(1.12); } 100% { transform: scale(1); } }
/* abas */
.cmx-tabs { display: grid; grid-template-columns: repeat(4, 1fr); gap: 3px; margin: 8px 0; }
.cmx-tabs button { font: inherit; font-size: clamp(.68rem, 1.35vw, .88rem); color: #fff; padding: 11px 4px; cursor: pointer; border: 1px solid; border-color: #6f5ae8 #12063e #12063e #6f5ae8;
                   background: linear-gradient(var(--tab1), var(--tab2)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cmx-tabs button:hover { filter: brightness(1.2); }
.cmx-tabs button.on { color: var(--y); border: 1px solid var(--y); }
/* quadro do meio */
.cmx-body { min-height: 470px; background: rgba(0, 0, 0, .45); border: 1px solid rgba(255, 255, 255, .05); padding: 10px 14px; position: relative; }
.cmx-pane { display: none; } .cmx-pane.on { display: block; } .cmx-pane[hidden] { display: none !important; }
.cmx-wait { display: none; }
.cmx-empty { text-align: center; color: #b8bce8; padding: 120px 10px; font-size: 1rem; }
.cmx-lb.wait { color: #ffb84a; }
.cmx-yh { color: var(--y); text-align: center; font-family: 'Russo One', sans-serif; font-size: 1.25rem; padding: 6px 0 10px; background: rgba(0, 0, 0, .35); margin: -4px -6px 8px; }
.cmx-info { display: flex; justify-content: space-between; color: var(--c); font-size: .85rem; padding: 4px 6px; background: rgba(0, 0, 0, .35); margin: 0 -6px; }
.cmx-who { display: flex; justify-content: space-between; gap: 18px; padding: 16px 12px 6px; min-height: 70px; font-size: 1.15rem; }
.cmx-who div { flex: 1; } .cmx-who div:last-child { text-align: right; }
.cmx-who p { margin: 0 0 3px; } .cmx-who b { color: var(--y); font-weight: 400; margin-left: 10px; } .cmx-who div:last-child b { margin: 0 10px 0 0; }
.cmx-box { background: #000; border-top: 3px solid #2525c0; border-left: 3px solid #2525c0; margin: 6px 36px; min-height: 110px; display: flex; align-items: center; justify-content: center;
           text-align: center; padding: 14px 18px; font-size: clamp(1.05rem, 2.6vw, 1.65rem); line-height: 1.3; }
.cmx-box.goal { animation: cmx-goal 1s 3; color: var(--y); }
@keyframes cmx-goal { 50% { background: #8a0d0d; } }
.cmx-poss { display: grid; grid-template-columns: 150px 1fr; gap: 0; margin: 46px 50px 0; background: linear-gradient(#cfcfcf, #8f8f8f); padding: 6px; border: 2px solid; border-color: #eee #555 #555 #eee; }
.cmx-poss span { color: #222; display: flex; align-items: center; justify-content: center; font-size: .9rem; }
.cmx-poss div { display: flex; height: 26px; border: 2px solid #333; }
.cmx-poss i { display: flex; align-items: center; justify-content: center; font-style: normal; font-size: .85rem; transition: width 1.5s; }
.cmx-foot { display: flex; justify-content: space-between; color: var(--y); font-size: .9rem; padding: 8px 6px; margin: 22px -6px 0; background: rgba(0, 0, 0, .35); }
/* Estatísticas */
.cmx-st { width: 100%; max-width: 640px; margin: 4px auto 0; border-collapse: separate; border-spacing: 0 5px; }
.cmx-st td { padding: 4px 8px; font-size: 1rem; } .cmx-st td.l { text-align: center; } .cmx-st td.v { color: var(--y); width: 22%; text-align: center; font-size: 1.1rem; }
.cmx-st tr td { background: rgba(0, 0, 0, .4); }
/* listas no estilo do jogo */
.cmx-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 18px; }
.cmx-row { display: grid; grid-template-columns: 34px 14px 1fr auto; align-items: center; gap: 6px; height: 22px; font-size: .98rem; }
.cmx-row .n { background: linear-gradient(#2a2ab0, #10106a); border: 1px solid; border-color: #6a6af0 #05053a #05053a #6a6af0; color: #fff; text-align: center; font-size: .8rem; line-height: 18px; }
.cmx-row .k { width: 9px; height: 15px; border-radius: 1px; } .cmx-row .k.y { background: #ffe600; } .cmx-row .k.r { background: #ff2a2a; }
.cmx-row .t { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; } .cmx-row .v { color: var(--c); min-width: 26px; text-align: right; padding-right: 6px; }
.cmx-row.bench .t { color: #9a9ab0; } .cmx-row.bench .v { color: #7a8aa0; }
.cmx-row .t small { color: var(--y); font-size: .75em; margin-left: 6px; }
.cmx-tbl { width: 100%; border-collapse: collapse; font-size: .86rem; white-space: nowrap; }
.cmx-tbl th { color: var(--c); font-weight: 400; padding: 4px 5px; text-align: center; border-bottom: 1px solid rgba(255, 255, 255, .15); }
.cmx-tbl td { padding: 3px 5px; text-align: center; color: var(--y); } .cmx-tbl td.t { text-align: left; color: #fff; }
.cmx-tbl tr.bench td.t { color: #9a9ab0; } .cmx-tbl td.n { padding: 2px; }
.cmx-tbl td.n span { display: block; background: linear-gradient(#2a2ab0, #10106a); border: 1px solid; border-color: #6a6af0 #05053a #05053a #6a6af0; color: #fff; width: 30px; font-size: .78rem; }
.cmx-scroll { overflow-x: auto; }
.cmx-rep { max-height: 410px; overflow-y: auto; font-size: .95rem; }
.cmx-rep p { margin: 0; padding: 2px 0; display: grid; grid-template-columns: 4.5em 1fr; } .cmx-rep p i { color: var(--c); font-style: normal; }
.cmx-rep p.g { color: #ff7060; } .cmx-rep p.c { color: var(--y); }
.cmx-res p { display: grid; grid-template-columns: 1fr 70px 1fr; gap: 8px; margin: 0; padding: 4px 0; font-size: 1rem; }
.cmx-res p span:first-child { text-align: right; } .cmx-res p b { color: var(--y); text-align: center; font-weight: 400; }
.cmx-res h4 { color: var(--c); font-weight: 400; margin: 10px 0 4px; text-align: center; font-size: .9rem; }
.cmx-zone { max-width: 600px; margin: 20px auto; }
.cmx-zone p { display: grid; grid-template-columns: 70px 1fr 70px; gap: 10px; align-items: center; margin: 14px 0; }
.cmx-zone p b { color: var(--y); font-weight: 400; text-align: center; } .cmx-zone p span { text-align: center; }
.cmx-zone .bar { display: flex; height: 18px; border: 2px solid #333; grid-column: 1 / -1; }
/* faixa de baixo */
.cmx-bot { margin-top: 8px; min-height: 46px; display: flex; align-items: center; justify-content: center; text-align: center; padding: 8px 14px;
           font-size: clamp(1rem, 2.4vw, 1.4rem); border: 2px solid; }
.cmx-bot.grey { background: linear-gradient(#a9a9a9, #7d7d7d); border-color: #ddd #444 #444 #ddd; color: #e8e8e8; text-shadow: 0 1px 0 #444; }
.cmx-bot.black { background: #000; border-color: #2525c0 #000 #000 #2525c0; color: #fff; }
@media (max-width: 640px) {
  .cmx-grid { grid-template-columns: 1fr; padding: 6px; } .cmx-left { flex-direction: row; } .cmx-min { flex: 0 0 76px; font-size: 1.5rem; } .cmx-arr { display: none; }
  .cmx-lb { flex: 1; padding: 6px 2px; } .cmx-top { grid-template-columns: 1fr 46px 46px 1fr; height: 56px; } .cmx-goal { font-size: 1.6rem; }
  .cmx-cols { grid-template-columns: 1fr; } .cmx-tabs { grid-template-columns: 1fr 1fr; } .cmx-tabs button { padding: 9px 4px; } .cmx-box { margin: 6px 0; } .cmx-poss { margin: 26px 0 0; grid-template-columns: 90px 1fr; } .cmx-body { min-height: 340px; padding: 8px; }
}
</style>
<div class="cmx" id="cmx" data-m="<?= $cm_id ?>">
  <div class="cmx-bg"></div>
  <div class="cmx-grid">
    <div class="cmx-left">
      <div class="cmx-min" id="cmx-min">0</div>
      <div class="cmx-arr"><span>◀</span><span>▶</span></div>
      <div class="cmx-lb wait" id="cmx-st">Aguardando</div>
      <div class="cmx-lb" id="cmx-l1">Táticas<br><?= h($home['name']) ?></div>
      <div class="cmx-lb" id="cmx-l2">Táticas<br><?= h($away['name']) ?></div>
    </div>
    <div>
      <div class="cmx-top">
        <div class="cmx-team h"><?= h($home['name']) ?></div><div class="cmx-goal" id="cmx-hg">0</div><div class="cmx-goal" id="cmx-ag">0</div><div class="cmx-team a"><?= h($away['name']) ?></div>
      </div>
      <div class="cmx-tabs" id="cmx-tabs1">
        <button class="on" data-p="pano">Panorama Jogo</button><button data-p="stats">Estatísticas Jogo</button><button data-p="zona">Zonas de Ação</button><button data-p="rep">Relatório Jogo</button>
      </div>
      <div class="cmx-body">
        <div class="cmx-wait" id="cmx-wait">📺 Transmissão ao vivo: a partida ainda não começou. Esta tela se atualiza sozinha quando a bola rolar.</div>
        <div class="cmx-pane on" id="cmx-pano">
          <div class="cmx-yh" id="cmx-half">Antes do Jogo</div>
          <div class="cmx-info"><span id="cmx-date"></span><span id="cmx-comp"></span></div>
          <div class="cmx-who"><div id="cmx-gh"></div><div id="cmx-ga"></div></div>
          <div class="cmx-box" id="cmx-box">A partida começa quando os dois técnicos entrarem no jogo</div>
          <div class="cmx-poss"><span>Posse de bola</span><div><i id="cmx-ph" style="width:50%;background:#000;color:#fff">50%</i><i id="cmx-pa" style="width:50%;background:#7ed957">50%</i></div></div>
          <div class="cmx-foot"><span id="cmx-round"></span><span>Ao vivo pelo mediador da liga</span></div>
        </div>
        <div class="cmx-pane" id="cmx-stats"><div class="cmx-yh">Estatísticas Jogo</div><table class="cmx-st" id="cmx-stt"><tr><td class="cmx-empty">Os números aparecem quando a bola rolar.</td></tr></table></div>
        <div class="cmx-pane" id="cmx-zona"><div class="cmx-yh">Zonas de Ação</div><div class="cmx-zone" id="cmx-zon"><p class="cmx-empty" style="display:block">Os números aparecem quando a bola rolar.</p></div></div>
        <div class="cmx-pane" id="cmx-rep"><div class="cmx-yh">Relatório Jogo</div><div class="cmx-rep" id="cmx-repl"><p class="cmx-empty" style="display:block">A narração aparece aqui quando a bola rolar.</p></div></div>
        <div class="cmx-pane" id="cmx-dh"><div class="cmx-yh">Dados <?= h($home['name']) ?></div><div class="cmx-scroll"><table class="cmx-tbl" id="cmx-th"><tr><td class="cmx-empty">As escalações aparecem quando a bola rolar.</td></tr></table></div></div>
        <div class="cmx-pane" id="cmx-rat"><div class="cmx-cols"><div id="cmx-rh"><p class="cmx-empty">As notas aparecem quando a bola rolar.</p></div><div id="cmx-ra"></div></div></div>
        <div class="cmx-pane" id="cmx-res"><div class="cmx-yh">Últimos Resultados</div><div class="cmx-res" id="cmx-resl"></div></div>
        <div class="cmx-pane" id="cmx-da"><div class="cmx-yh">Dados <?= h($away['name']) ?></div><div class="cmx-scroll"><table class="cmx-tbl" id="cmx-ta"><tr><td class="cmx-empty">As escalações aparecem quando a bola rolar.</td></tr></table></div></div>
      </div>
      <div class="cmx-tabs" id="cmx-tabs2">
        <button data-p="dh">Dados <?= h($home['name']) ?></button><button data-p="rat">Classificações Jogadores</button><button data-p="res">Últimos Resultados</button><button data-p="da">Dados <?= h($away['name']) ?></button>
      </div>
      <div class="cmx-bot grey" id="cmx-bot"><?= h($home['name']) ?> x <?= h($away['name']) ?></div>
    </div>
  </div>
</div>
<script>
(function () {
  const $ = id => document.getElementById(id), root = $('cmx'), M = root.dataset.m;
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  /* ids dos lances no registro do jogo: 140 gol, 183 segundo amarelo, 184 vermelho, 185 amarelo */
  const isGoal = id => id === 140, isCard = id => id === 183 || id === 184 || id === 185;
  let pace = 1500, lastBatch = 0, lines = [], shown = null, queue = [], pending = null, first = true, timer = null, tab = 'pano', info = {}, results = [], lastH = null, lastA = null;

  const tabs = document.querySelectorAll('.cmx-tabs button');
  tabs.forEach(b => b.onclick = () => {
    tab = b.dataset.p;
    tabs.forEach(x => x.classList.toggle('on', x === b));
    document.querySelectorAll('.cmx-pane').forEach(p => p.classList.toggle('on', p.id === 'cmx-' + tab));
    bottom();
  });

  function bottom() {
    const b = $('cmx-bot'), cur = lines[lines.length - 1];
    if (tab === 'pano' || !cur) { b.className = 'cmx-bot grey'; b.textContent = info.competition ? info.competition + (info.round && info.round !== info.competition ? ' · ' + info.round : '') : root.querySelector('.cmx-team.h').textContent + ' x ' + root.querySelector('.cmx-team.a').textContent; }
    else { b.className = 'cmx-bot black'; b.textContent = cur[2]; }
  }
  const ICON = { goal: '', pen: ' (pên.)', own: ' (contra)' };
  const frac = (a, b) => b ? a + '/' + b : '-';

  function render(d) {
    shown = d;
    $('cmx-wait').hidden = true; $('cmx-pano').hidden = false; root.classList.remove('waiting');
    const off = d.offset || 0, min = Math.min(d.minute + off, 120);
    $('cmx-min').textContent = d.over ? 'FIM' : min;
    $('cmx-half').textContent = d.over ? 'Fim de Jogo' : min <= 45 ? 'Primeiro Tempo' : min <= 90 ? 'Segundo Tempo' : 'Prorrogação';
    const st = $('cmx-st'); st.textContent = d.over ? 'Encerrado' : 'Ao vivo'; st.classList.toggle('live', !d.over);
    for (const [id, v, old] of [['cmx-hg', d.hg, lastH], ['cmx-ag', d.ag, lastA]]) {
      const el = $(id); el.textContent = v;
      if (old !== null && old !== v) { el.classList.remove('bump'); void el.offsetWidth; el.classList.add('bump'); }
    }
    lastH = d.hg; lastA = d.ag;
    if (d.colours) {
      const s = root.style;
      if (d.colours.home) { s.setProperty('--hc', d.colours.home.bg); s.setProperty('--hf', d.colours.home.fg); }
      if (d.colours.away) { s.setProperty('--ac', d.colours.away.bg); s.setProperty('--af', d.colours.away.fg); }
    }
    for (const sd of ['home', 'away'])
      $(sd === 'home' ? 'cmx-gh' : 'cmx-ga').innerHTML = d.events.filter(e => e.side === sd && ['goal', 'pen', 'own'].includes(e.type)).sort((a, b) => a.minute - b.minute)
        .map(e => sd === 'home' ? `<p>${esc(e.player)}${ICON[e.type]}<b>${e.minute + off}</b></p>` : `<p><b>${e.minute + off}</b>${esc(e.player)}${ICON[e.type]}</p>`).join('');
    const T = d.teams || {}, h = T.home || {}, a = T.away || {};
    const ph = h.possession > 0 ? h.possession : 50, pa = 100 - ph, hc = getComputedStyle(root).getPropertyValue('--hc'), ac = getComputedStyle(root).getPropertyValue('--ac');
    Object.assign($('cmx-ph').style, { width: ph + '%', background: hc, color: getComputedStyle(root).getPropertyValue('--hf') }); $('cmx-ph').textContent = ph + '%';
    Object.assign($('cmx-pa').style, { width: pa + '%', background: ac, color: getComputedStyle(root).getPropertyValue('--af') }); $('cmx-pa').textContent = pa + '%';
    const f = (v, u) => v === undefined || v < 0 ? '-' : v + (u || '');
    $('cmx-stt').innerHTML = [['Finalizações', 'shots'], ['No alvo', 'on_target'], ['Para fora', 'off_target'], ['Escanteios', 'corners'], ['Tiros livres', 'free_kicks'],
      ['Laterais', 'throw_ins'], ['Faltas', 'fouls'], ['Impedimentos', 'offsides'], ['Cartões amarelos', 'yellow'], ['Cartões vermelhos', 'red'],
      ['Passes certos', 'pass_pct', '%'], ['Desarmes ganhos', 'tackle_pct', '%'], ['Cabeceios ganhos', 'header_pct', '%']]
      .map(([l, k, u]) => `<tr><td class="v">${f(h[k], u)}</td><td class="l">${l}</td><td class="v">${f(a[k], u)}</td></tr>`).join('');
    const bar = (x, y) => { const t = (x || 0) + (y || 0), p = t ? Math.round((x || 0) / t * 100) : 50;
      return `<div class="bar"><i style="width:${p}%;background:${hc}"></i><i style="width:${100 - p}%;background:${ac}"></i></div>`; };
    $('cmx-zon').innerHTML = `<p><b>${ph}%</b><span>Posse de bola</span><b>${pa}%</b>${bar(ph, pa)}</p>
      <p><b>${f(h.shots)}</b><span>Finalizações</span><b>${f(a.shots)}</b>${bar(h.shots, a.shots)}</p>
      <p><b>${f(h.on_target)}</b><span>No alvo</span><b>${f(a.on_target)}</b>${bar(h.on_target, a.on_target)}</p>
      <p><b>${f(h.corners)}</b><span>Escanteios</span><b>${f(a.corners)}</b>${bar(h.corners, a.corners)}</p>`;
    for (const sd of ['home', 'away']) {
      const ps = (d.players || []).filter(p => p.side === sd).sort((x, y) => x.slot - y.slot);
      const out = p => p.sub_off > 0 || p.red_min > 0;
      $(sd === 'home' ? 'cmx-rh' : 'cmx-ra').innerHTML = ps.map(p => `<div class="cmx-row ${p.slot >= 11 && !(p.sub_on > 0) ? 'bench' : ''}">
        <span class="n">${p.shirt}</span><span class="k ${p.red ? 'r' : p.yellow ? 'y' : ''}"></span>
        <span class="t">${esc(p.name)}${p.captain ? ' (c)' : ''}${p.goals ? '<small>' + '⚽'.repeat(Math.min(p.goals, 3)) + '</small>' : ''}${out(p) ? '<small>▼</small>' : ''}${p.slot >= 11 && p.sub_on > 0 ? '<small>▲</small>' : ''}</span>
        <span class="v">${p.rating || ''}</span></div>`).join('');
      $(sd === 'home' ? 'cmx-th' : 'cmx-ta').innerHTML = '<tr><th></th><th style="text-align:left">Jogador</th><th>Cl</th><th>Gls</th><th>Ass</th><th>Fin</th><th>Passes</th><th>Desarmes</th><th>Cabeç.</th><th>Int</th><th>Fts</th><th>Cond</th></tr>' +
        ps.map(p => `<tr class="${p.slot >= 11 && !(p.sub_on > 0) ? 'bench' : ''}"><td class="n"><span>${p.shirt}</span></td><td class="t">${esc(p.name)}${p.yellow ? ' 🟨' : ''}${p.red ? ' 🟥' : ''}</td>
          <td>${p.rating || '-'}</td><td>${p.goals || '-'}</td><td>${p.assists || '-'}</td><td>${p.shots ? p.shots + ' (' + p.on_target + ')' : '-'}</td>
          <td>${frac(p.passes_completed, p.passes)}</td><td>${frac(p.tackles_won, p.tackles)}</td><td>${frac(p.headers_won, p.headers)}</td><td>${p.interceptions || '-'}</td><td>${p.fouls || '-'}</td><td>${p.condition > 0 ? p.condition + '%' : '-'}</td></tr>`).join('');
    }
  }

  /* o que não estraga o lance segue o jogo na hora: minuto, situação, estatísticas e notas; o placar e os gols mudam
   * quando a linha do gol aparece (render ao fim da leva) */
  function renderNow(d) {
    const keepH = lastH, keepA = lastA, ev = shown ? shown.events : d.events;
    render(Object.assign({}, d, { hg: shown ? shown.hg : d.hg, ag: shown ? shown.ag : d.ag, events: ev }));
    lastH = keepH; lastA = keepA;
    shown = Object.assign({}, d, { hg: (shown || d).hg, ag: (shown || d).ag, events: ev });
  }
  function drawResults() {
    let html = '', last = '';
    for (const r of results) {
      if (r.round !== last) { html += `<h4>${esc(r.round)}</h4>`; last = r.round; }
      html += `<p><span>${esc(r.home)}</span><b>${r.hg} - ${r.ag}</b><span>${esc(r.away)}</span></p>`;
    }
    $('cmx-resl').innerHTML = html || '<p style="display:block;text-align:center;color:#9a9ab0">Nenhum outro resultado ainda.</p>';
  }
  function drawLines(off) {
    let prev = -1, html = '';
    for (const l of lines) { const m = l[0] + (off || 0); html += `<p class="${isGoal(l[1]) || l[1] === 184 ? 'g' : isCard(l[1]) ? 'c' : ''}"><i>${m !== prev ? m + ' min' : ''}</i><span>${esc(l[2])}</span></p>`; prev = m; }
    const box = $('cmx-repl'), stick = box.scrollTop + box.clientHeight >= box.scrollHeight - 30;
    box.innerHTML = html;
    if (stick) box.scrollTop = box.scrollHeight;
    const cur = lines[lines.length - 1];
    if (cur) $('cmx-box').textContent = cur[2];
    bottom();
  }
  function step() {
    timer = null;
    const off = (pending || shown || {}).offset || 0;
    if (queue.length) {
      const l = queue.shift();
      lines.push(l);
      drawLines(off);
      const bx = $('cmx-box');
      bx.classList.remove('goal');
      if (isGoal(l[1])) { void bx.offsetWidth; bx.classList.add('goal'); }
      if (!pending || !shown) $('cmx-min').textContent = l[0] + off;
    }
    if (!queue.length && pending) { render(pending); pending = null; }
    if (queue.length) timer = setTimeout(step, pace);
  }

  let polls = 0;
  async function poll() {
    try {
      const want = lines.length + queue.length, r = await fetch('api/aovivo.php?m=' + M + '&n=' + want + '&r=' + (polls++ % 10 === 0 ? 1 : 0), { cache: 'no-store' }), j = await r.json();
      info = j;
      $('cmx-date').textContent = j.game_date || '';
      $('cmx-comp').textContent = j.competition || '';
      $('cmx-round').textContent = j.round || '';
      if (j.results && j.results.length) { results = j.results; drawResults(); }
      const d = j.data;
      if (d) {
        if (d.from < want) { lines = []; queue = []; first = true; }       /* o mediador recomeçou a partida */
        const fresh = d.lines; delete d.lines;
        if (first) { lines = lines.concat(fresh); render(d); drawLines(d.offset); first = false; }
        else {
          /* o ritmo do jogo: as linhas novas chegam juntas a cada poucos segundos; mostradas espaçadas pelo tempo entre as
           * duas levas, elas correm na velocidade de narração que os técnicos usam (rápida no jogo, rápida aqui) */
          const now = Date.now(), gap = lastBatch ? now - lastBatch : 2000;
          lastBatch = now;
          queue = queue.concat(fresh); pending = d;
          /* atraso máximo de uma leva: o que ficou para trás aparece de uma vez, e a leva nova corre dentro dos ~2 s até a
           * próxima (o placar e o minuto acompanham o jogo, e não a fila) */
          if (queue.length > fresh.length + 2) { lines = lines.concat(queue.slice(0, queue.length - fresh.length)); queue = queue.slice(-fresh.length); drawLines(d.offset); }
          pace = Math.max(80, Math.min(2000, Math.min(gap, 2500) / Math.max(1, queue.length)));
          renderNow(d);
          if (!timer) step();
        }
      } else {
        /* antes da bola rolar: o que se passa na sala, pelo site */
        const st = $('cmx-st'), live = j.phase === 'live' || j.phase === 'paused';
        st.className = 'cmx-lb ' + (live ? 'live' : 'wait');
        st.textContent = j.status !== 'scheduled' ? 'Sem transmissão' : live ? 'Ao vivo' : j.phase === 'expired' ? 'Sala fechada' : 'Aguardando';
        $('cmx-half').textContent = live ? 'Começando…' : 'Antes do Jogo';
        const pr = j.present || [];
        $('cmx-gh').innerHTML = `<p>${pr.includes('home') ? '✅ Técnico na sala' : '⏳ Esperando o técnico'}</p>`;
        $('cmx-ga').innerHTML = `<p>${pr.includes('away') ? 'Técnico na sala ✅' : 'Esperando o técnico ⏳'}</p>`;
        $('cmx-box').textContent = j.status !== 'scheduled' ? 'Este jogo não está sendo transmitido agora.'
          : live ? 'A bola vai rolar: a narração aparece aqui em instantes.'
          : j.phase === 'wait' ? 'O jogo abre na hora marcada. A partida começa quando os dois técnicos entrarem.'
          : j.phase === 'expired' ? 'Passou o prazo e a partida não começou.'
          : !j.ready ? 'O servidor está preparando o jogo. A partida começa quando os dois técnicos entrarem.'
          : 'A sala está aberta. A partida começa quando os dois técnicos entrarem e derem início.';
      }
      bottom();
      setTimeout(poll, d && d.over ? 30000 : 2000);
    } catch (e) { setTimeout(poll, 6000); }
  }
  drawResults();
  poll();
})();
</script>
