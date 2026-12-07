<?php
/* A tela da partida ao vivo para quem assiste (aovivo.php), desenhada como a tela do CM 01/02 (800x600, escalada): a
 * barra da esquerda, o placar com os nomes nas cores do uniforme, as abas de cima (Panorama, Estatísticas, Zonas de
 * Ação, Relatório) e de baixo (Dados dos dois times, Classificações, Últimos Resultados) e a faixa da narração.
 *
 * O tempo: o host marca quando cada linha da narração apareceu no jogo (liga_host.c, live_note) e a página mostra
 * cada linha nesse mesmo ritmo, uns 2 segundos depois do jogo (o tempo de o mediador mandar e o site entregar). Os
 * dados chegam por espera longa (api/aovivo.php &wait=1): cada atualização vem na hora, sem perguntar a cada x segundos.
 * Com a aba do navegador em segundo plano nada é desenhado; ao voltar, a tela pula direto para o momento atual (sem
 * correr a narração que passou: ela fica no Relatório). Substituições entram na narração e nas listas (▲ entrou, ▼ saiu).
 * Espera: $m (jogo), $home, $away (times). */
$cm_id = (int)$m['id'];
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Russo+One&family=Varela+Round&display=swap" rel="stylesheet">
<style>
.cmx-wrap { margin: 0 0 16px; }
.cmx { --y: #ffe600; --c: #7fe6ff; --hc: #2a2a3a; --hf: #fff; --ac: #2a2a3a; --af: #fff;   /* cores neutras até chegarem as do save */
       /* a tela inteira cabe na janela, sem rolar: a altura é a da janela menos o topo do site, a largura vem dela (4:3) */
       container-type: inline-size; position: relative; width: min(100%, calc((100svh - 200px) * 4 / 3)); margin: 0 auto; aspect-ratio: 4 / 3; overflow: hidden; border-radius: 4px;
       color: #fff; font-family: 'Varela Round', 'Trebuchet MS', sans-serif; font-size: 1.62cqw; background: #000; user-select: none;
       box-shadow: 0 10px 30px rgba(0, 0, 30, .45); }
.cmx * { box-sizing: border-box; }
.cmx > * { position: absolute; }
/* barra da esquerda (0..11.25%) */
.cmx-left { left: 0; top: 0; width: 11.25%; height: 100%; background: linear-gradient(90deg, #0a0a6e, #06064a 70%, #02022a); border-right: .25cqw solid #2a2aa0; }
.cmx-date { margin: 1cqw .9cqw; height: 5.4cqw; border: .2cqw solid #3a3ac8; color: var(--y); text-align: center; font-size: 1.4cqw; line-height: 1.25; padding-top: .5cqw; background: #050538; }
.cmx-arr { display: grid; grid-template-columns: 1fr 1fr; gap: .4cqw; margin: 0 .9cqw; }
.cmx-arr span { border: .2cqw solid #3a3ac8; background: #050538; color: var(--y); text-align: center; font-size: 1.5cqw; padding: .6cqw 0; }
.cmx-min { margin: 1.4cqw .9cqw .6cqw; background: #000; border: .2cqw solid #3a3ac8; color: var(--y); font-family: 'Russo One', sans-serif; font-size: 3.6cqw; text-align: center; padding: .7cqw 0; line-height: 1; }
.cmx-lb { margin: .4cqw .9cqw; text-align: center; font-size: 1.35cqw; padding: .8cqw .2cqw; line-height: 1.25; color: #fff; border-bottom: .15cqw solid #1a1a7a; }
.cmx-lb.y { color: var(--y); }
.cmx-lb.live { color: #ff5555; } .cmx-lb.live::before { content: '● '; animation: cmx-blink 1.2s infinite; }
.cmx-lb.wait { color: #ffb84a; }
@keyframes cmx-blink { 50% { opacity: .2; } }
.cmx-news { left: 0; bottom: 2.5cqw; width: 11.25%; text-align: center; color: #ff2a2a; font-size: 1.35cqw; line-height: 1.2; }
/* placar (12.5% .. 98.75%) */
.cmx-team { top: 1.2cqw; height: 7.4cqw; display: flex; align-items: center; justify-content: center; font-family: 'Russo One', sans-serif; font-size: 3cqw;
            border: .35cqw solid; border-color: #5a5ae8 #10106a #10106a #5a5ae8; padding: 0 1cqw; white-space: nowrap; overflow: hidden; }
.cmx-team.h { left: 12.5%; width: 36.2%; background: var(--hc); color: var(--hf); }
.cmx-team.a { left: 62.5%; width: 36.25%; background: var(--ac); color: var(--af); }
.cmx-goal { top: 1.2cqw; height: 7.4cqw; width: 6.2%; display: flex; align-items: center; justify-content: center; font-family: 'Russo One', sans-serif; font-size: 4.6cqw; color: #111;
            background: linear-gradient(#fafafa, #d0d0d0 55%, #a8a8a8); border: .35cqw solid; border-color: #fff #666 #666 #fff; }
.cmx-goal.h { left: 49%; } .cmx-goal.a { left: 55.9%; }
.cmx-goal.bump { animation: cmx-bump 1.6s ease-out; }
@keyframes cmx-bump { 0% { background: #ffe600; } 100% { background: linear-gradient(#fafafa, #d0d0d0 55%, #a8a8a8); } }
/* abas */
.cmx-tabs { left: 12.5%; width: 86.25%; display: grid; gap: .25cqw; }
.cmx-tabs.t1 { top: 10cqw; height: 4.6cqw; grid-template-columns: repeat(4, 1fr); }
.cmx-tabs.t2 { top: 64cqw; height: 4.6cqw; grid-template-columns: repeat(4, 1fr); }
.cmx-tabs button { font: inherit; font-size: 1.45cqw; color: #fff; cursor: pointer; border: .2cqw solid; border-color: #5a4ae0 #10064a #10064a #5a4ae0;
                   background: linear-gradient(#2c1a8c, #160a5e); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding: 0 .6cqw; }
.cmx-tabs button:hover { filter: brightness(1.25); }
.cmx-tabs button.on { color: var(--y); border-color: var(--y); }
/* quadro do meio, com a rede ao fundo */
.cmx-body { left: 12.5%; width: 86.25%; top: 15.6cqw; height: 47.4cqw; overflow: hidden;
  background:
    radial-gradient(ellipse 22% 14% at 86% 18%, rgba(255, 255, 230, .55), transparent 70%),
    radial-gradient(ellipse 14% 10% at 12% 64%, rgba(255, 255, 230, .25), transparent 70%),
    repeating-linear-gradient(55deg, rgba(225, 225, 240, .16) 0 .18cqw, transparent .18cqw 3.2cqw),
    repeating-linear-gradient(-55deg, rgba(225, 225, 240, .16) 0 .18cqw, transparent .18cqw 3.2cqw),
    radial-gradient(ellipse 120% 60% at 50% 105%, #6a2a10 0%, #2a1410 35%, #0a0a14 65%, #050508 100%); }
.cmx-pane { display: none; position: absolute; inset: 0; padding: 1.2cqw 1.6cqw; } .cmx-pane.on { display: block; } .cmx-pane[hidden] { display: none !important; }
.cmx-yh { color: var(--y); text-align: center; font-size: 2.1cqw; padding: .6cqw 0 1cqw; }
.cmx-info { display: flex; justify-content: space-between; color: var(--c); font-size: 1.4cqw; padding: .5cqw 1cqw; background: rgba(0, 0, 0, .55); }
.cmx-who { display: grid; grid-template-columns: 1fr 1fr; gap: 3cqw; padding: 1.6cqw 1.6cqw .4cqw; min-height: 9cqw; font-size: 2.15cqw; background: rgba(0, 0, 0, .35); }
.cmx-who p { margin: 0 0 .3cqw; display: flex; justify-content: space-between; gap: 1cqw; } .cmx-who b { color: var(--y); font-weight: 400; }
.cmx-subs { display: grid; grid-template-columns: 1fr 1fr; gap: 3cqw; padding: 0 1.6cqw .6cqw; font-size: 1.3cqw; color: #cfd6ff; background: rgba(0, 0, 0, .35); min-height: 1cqw; }
.cmx-subs p { margin: 0; } .cmx-subs i { font-style: normal; color: var(--y); } .cmx-subs .up { color: #7dff8a; } .cmx-subs .dn { color: #ff7a7a; }
.cmx-box { margin: 1.4cqw 3cqw 0; background: rgba(0, 0, 0, .82); border-top: .35cqw solid #2525c0; border-left: .35cqw solid #2525c0; height: 11cqw;
           display: flex; align-items: center; justify-content: center; text-align: center; padding: 1cqw 2cqw; font-size: 2.3cqw; line-height: 1.3; }
.cmx-box.goal { animation: cmx-goal 1s 3; color: var(--y); }
@keyframes cmx-goal { 50% { background: #8a0d0d; } }
.cmx-poss { display: grid; grid-template-columns: 16cqw 1fr; margin: 2cqw 6cqw 0; background: linear-gradient(#d0d0d0, #8c8c8c); padding: .5cqw; border: .2cqw solid; border-color: #eee #555 #555 #eee; }
.cmx-poss span { color: #222; display: flex; align-items: center; justify-content: center; font-size: 1.4cqw; }
.cmx-poss div { display: flex; height: 2.6cqw; border: .2cqw solid #333; }
.cmx-poss i { display: flex; align-items: center; justify-content: center; font-style: normal; font-size: 1.3cqw; transition: width 1.5s; }
.cmx-foot { position: absolute; left: 1.6cqw; right: 1.6cqw; bottom: 1.2cqw; display: flex; justify-content: space-between; color: var(--y); font-size: 1.35cqw; padding: .6cqw 1cqw; background: rgba(0, 0, 0, .55); }
.cmx-foot span:nth-child(2) { color: var(--c); }
.cmx-empty { text-align: center; color: #b8bce8; padding: 12cqw 2cqw; font-size: 1.8cqw; }
/* Estatísticas, zonas */
.cmx-st { width: 80%; margin: 0 auto; border-collapse: separate; border-spacing: 0 .45cqw; font-size: 1.65cqw; }
.cmx-st td { padding: .25cqw 1cqw; background: rgba(0, 0, 0, .55); } .cmx-st td.l { text-align: center; } .cmx-st td.v { color: var(--y); width: 18%; text-align: center; }
.cmx-zone { width: 80%; margin: 1cqw auto; }
.cmx-zone p { display: grid; grid-template-columns: 9cqw 1fr 9cqw; gap: 1cqw; align-items: center; margin: 1.6cqw 0; background: rgba(0, 0, 0, .45); padding: .6cqw; }
.cmx-zone p b { color: var(--y); font-weight: 400; text-align: center; } .cmx-zone p span { text-align: center; }
.cmx-zone .bar { display: flex; height: 2cqw; border: .2cqw solid #333; grid-column: 1 / -1; }
/* listas no estilo do jogo */
.cmx-cols { display: grid; grid-template-columns: 1fr 1fr; gap: .4cqw 2.4cqw; }
.cmx-row { display: grid; grid-template-columns: 4cqw 1.4cqw 1fr auto; align-items: center; gap: .7cqw; height: 2.45cqw; font-size: 1.6cqw; }
.cmx-row .n { background: linear-gradient(#2a2ab0, #10106a); border: .15cqw solid; border-color: #6a6af0 #05053a #05053a #6a6af0; color: #fff; text-align: center; font-size: 1.25cqw; line-height: 2cqw; }
.cmx-row .k { width: 1cqw; height: 1.7cqw; } .cmx-row .k.y { background: #ffe600; } .cmx-row .k.r { background: #ff2a2a; }
.cmx-row .t { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; } .cmx-row .v { color: var(--c); min-width: 3cqw; text-align: right; padding-right: .6cqw; }
.cmx-row.bench .t, .cmx-row.out .t { color: #9a9ab0; } .cmx-row .t small { font-size: .8em; margin-left: .6cqw; } .cmx-row .t .up { color: #7dff8a; } .cmx-row .t .dn { color: #ff7a7a; }
.cmx-tbl { width: 100%; border-collapse: collapse; font-size: 1.35cqw; white-space: nowrap; }
.cmx-tbl th { color: var(--c); font-weight: 400; padding: .4cqw .5cqw; text-align: center; border-bottom: .15cqw solid rgba(255, 255, 255, .2); background: rgba(0, 0, 0, .55); }
.cmx-tbl td { padding: .3cqw .5cqw; text-align: center; color: var(--y); background: rgba(0, 0, 0, .4); } .cmx-tbl td.t { text-align: left; color: #fff; }
.cmx-tbl tr.bench td.t, .cmx-tbl tr.out td.t { color: #9a9ab0; } .cmx-tbl td.n span { display: block; background: linear-gradient(#2a2ab0, #10106a); color: #fff; width: 3.6cqw; font-size: 1.2cqw; }
.cmx-tbl .up { color: #7dff8a; } .cmx-tbl .dn { color: #ff7a7a; }
.cmx-scroll { max-height: 42cqw; overflow: auto; }
.cmx-rep { max-height: 38cqw; overflow-y: auto; font-size: 1.55cqw; background: rgba(0, 0, 0, .55); padding: .6cqw 1cqw; }
.cmx-rep p { margin: 0; padding: .2cqw 0; display: grid; grid-template-columns: 6.5cqw 1fr; } .cmx-rep p i { color: var(--c); font-style: normal; }
.cmx-rep p.g { color: #ff7060; } .cmx-rep p.c { color: var(--y); } .cmx-rep p.s { color: #7dff8a; }
.cmx-res { background: rgba(0, 0, 0, .55); padding: .6cqw 1cqw; max-height: 38cqw; overflow-y: auto; }
.cmx-res p { display: grid; grid-template-columns: 1fr 8cqw 1fr; gap: 1cqw; margin: 0; padding: .4cqw 0; font-size: 1.6cqw; }
.cmx-res p span:first-child { text-align: right; } .cmx-res p b { color: var(--y); text-align: center; font-weight: 400; }
.cmx-res h4 { color: var(--c); font-weight: 400; margin: .8cqw 0 .3cqw; text-align: center; font-size: 1.4cqw; }
/* faixa de baixo: a narração */
.cmx-bot { left: 12.5%; width: 86.25%; top: 69.6cqw; height: 4.6cqw; display: flex; align-items: center; justify-content: center; text-align: center; padding: 0 1.4cqw;
           font-size: 1.9cqw; border: .2cqw solid; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cmx-bot.grey { background: linear-gradient(#b0b0b0, #7d7d7d); border-color: #e4e4e4 #444 #444 #e4e4e4; color: #eee; text-shadow: 0 .15cqw 0 #444; }
.cmx-bot.black { background: #000; border-color: #2525c0 #000 #000 #2525c0; color: #fff; }
.cmx-bot.goal { color: var(--y); }
</style>
<div class="cmx-wrap"><div class="cmx" id="cmx" data-m="<?= $cm_id ?>">
  <div class="cmx-left">
    <div class="cmx-date" id="cmx-date">—</div>
    <div class="cmx-arr"><span>◀</span><span>▶</span></div>
    <div class="cmx-min" id="cmx-min">0</div>
    <div class="cmx-lb wait" id="cmx-st">Aguardando</div>
    <div class="cmx-lb y" id="cmx-l1">Táticas<br><?= h($home['name']) ?></div>
    <div class="cmx-lb y" id="cmx-l2">Táticas<br><?= h($away['name']) ?></div>
  </div>
  <div class="cmx-news">Ao vivo<br>pela liga</div>
  <div class="cmx-team h"><?= h($home['name']) ?></div><div class="cmx-goal h" id="cmx-hg">0</div><div class="cmx-goal a" id="cmx-ag">0</div><div class="cmx-team a"><?= h($away['name']) ?></div>
  <div class="cmx-tabs t1" id="cmx-tabs1">
    <button class="on" data-p="pano">Panorama Jogo</button><button data-p="stats">Estatísticas Jogo</button><button data-p="zona">Zonas Ação</button><button data-p="rep">Relatório Jogo</button>
  </div>
  <div class="cmx-body">
    <div class="cmx-pane on" id="cmx-pano">
      <div class="cmx-yh" id="cmx-half">Antes do Jogo</div>
      <div class="cmx-info"><span id="cmx-date2"></span><span id="cmx-comp"></span></div>
      <div class="cmx-who"><div id="cmx-gh"></div><div id="cmx-ga"></div></div>
      <div class="cmx-subs"><div id="cmx-sh"></div><div id="cmx-sa"></div></div>
      <div class="cmx-box" id="cmx-box">A partida começa quando os dois técnicos entrarem no jogo</div>
      <div class="cmx-poss"><span>Posse de bola</span><div><i id="cmx-ph" style="width:50%">50%</i><i id="cmx-pa" style="width:50%">50%</i></div></div>
      <div class="cmx-foot"><span id="cmx-round"></span><span id="cmx-lag"></span><span>Ao vivo pelo mediador da liga</span></div>
    </div>
    <div class="cmx-pane" id="cmx-stats"><div class="cmx-yh">Estatísticas Jogo</div><table class="cmx-st" id="cmx-stt"><tr><td class="cmx-empty">Os números aparecem quando a bola rolar.</td></tr></table></div>
    <div class="cmx-pane" id="cmx-zona"><div class="cmx-yh">Zonas Ação</div><div class="cmx-zone" id="cmx-zon"><p class="cmx-empty" style="display:block">Os números aparecem quando a bola rolar.</p></div></div>
    <div class="cmx-pane" id="cmx-rep"><div class="cmx-yh">Relatório Jogo</div><div class="cmx-rep" id="cmx-repl"><p class="cmx-empty" style="display:block">A narração aparece aqui quando a bola rolar.</p></div></div>
    <div class="cmx-pane" id="cmx-dh"><div class="cmx-yh">Dados <?= h($home['name']) ?></div><div class="cmx-scroll"><table class="cmx-tbl" id="cmx-th"><tr><td class="cmx-empty">As escalações aparecem quando a bola rolar.</td></tr></table></div></div>
    <div class="cmx-pane" id="cmx-rat"><div class="cmx-yh">Classificações Jogadores</div><div class="cmx-cols"><div id="cmx-rh"><p class="cmx-empty">As notas aparecem quando a bola rolar.</p></div><div id="cmx-ra"></div></div></div>
    <div class="cmx-pane" id="cmx-res"><div class="cmx-yh">Últimos Resultados</div><div class="cmx-res" id="cmx-resl"></div></div>
    <div class="cmx-pane" id="cmx-da"><div class="cmx-yh">Dados <?= h($away['name']) ?></div><div class="cmx-scroll"><table class="cmx-tbl" id="cmx-ta"><tr><td class="cmx-empty">As escalações aparecem quando a bola rolar.</td></tr></table></div></div>
  </div>
  <div class="cmx-tabs t2" id="cmx-tabs2">
    <button data-p="dh">Dados <?= h($home['name']) ?></button><button data-p="rat">Classificações Jogadores</button><button data-p="res">Últimos Resultados</button><button data-p="da">Dados <?= h($away['name']) ?></button>
  </div>
  <div class="cmx-bot grey" id="cmx-bot"><?= h($home['name']) ?> x <?= h($away['name']) ?></div>
</div></div>
<script>
(function () {
  const $ = id => document.getElementById(id), root = $('cmx'), M = root.dataset.m;
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const HOME = root.querySelector('.cmx-team.h').textContent, AWAY = root.querySelector('.cmx-team.a').textContent;
  /* ids dos lances no registro do jogo: 140 gol, 183 segundo amarelo, 184 vermelho, 185 amarelo; -1 substituição (da página) */
  const isGoal = id => id === 140, isCard = id => id === 183 || id === 184 || id === 185;
  /* BUF: quanto a tela fica atrás do jogo do host, para as linhas correrem no ritmo certo mesmo com a rede variando */
  const BUF = 1200;
  let tab = 'pano', info = {}, results = [], lastH = null, lastA = null;
  let got = [], shownN = 0, off = null, ver = 0, latest = null, applied = null, batches = [], subsSeen = new Set(), first = true;

  const tabs = root.querySelectorAll('.cmx-tabs button');
  tabs.forEach(b => b.onclick = () => {
    tab = b.dataset.p;
    tabs.forEach(x => x.classList.toggle('on', x === b));
    root.querySelectorAll('.cmx-pane').forEach(p => p.classList.toggle('on', p.id === 'cmx-' + tab));
    bottom();
  });

  function bottom() {
    const b = $('cmx-bot'), cur = shownN ? got[shownN - 1] : null;
    if (tab === 'pano' || !cur) { b.className = 'cmx-bot grey'; b.textContent = info.competition ? info.competition + (info.round && info.round !== info.competition ? ' · ' + info.round : '') : HOME + ' x ' + AWAY; }
    else { b.className = 'cmx-bot black' + (isGoal(cur[1]) ? ' goal' : ''); b.textContent = cur[2]; }
  }
  const ICON = { goal: '', pen: ' (pên.)', own: ' (contra)' };
  const frac = (a, b) => b ? a + '/' + b : '-';
  const subsOf = (d, sd) => {
    const ps = (d.players || []).filter(p => p.side === sd);
    const ins = ps.filter(p => p.slot >= 11 && p.sub_on > 0), outs = ps.filter(p => p.sub_off > 0);
    return ins.map(p => ({ min: p.sub_on, on: p.name, off: (outs.find(o => o.sub_off === p.sub_on && !o._u && (o._u = 1)) || {}).name || '' }))
      .sort((a, b) => a.min - b.min);
  };

  /* as cores do uniforme de cada time, como no save (as do site, guardadas da última partida do time, ou as que o host
   * manda agora); sem elas a tela fica neutra, nunca com as de outro time */
  function paint(c) {
    if (!c) return;
    const s = root.style;
    if (c.home) { s.setProperty('--hc', c.home.bg); s.setProperty('--hf', c.home.fg); }
    if (c.away) { s.setProperty('--ac', c.away.bg); s.setProperty('--af', c.away.fg); }
  }
  /* placar, gols, estatísticas e listas de um momento do jogo (o da última linha mostrada) */
  function render(d) {
    applied = d;
    const off_ = d.offset || 0;
    for (const [id, v, old] of [['cmx-hg', d.hg, lastH], ['cmx-ag', d.ag, lastA]]) {
      const el = $(id); el.textContent = v;
      if (old !== null && old !== v) { el.classList.remove('bump'); void el.offsetWidth; el.classList.add('bump'); }
    }
    lastH = d.hg; lastA = d.ag;
    paint(d.colours);
    for (const sd of ['home', 'away']) {
      const by = {};
      d.events.filter(e => e.side === sd && ['goal', 'pen', 'own'].includes(e.type)).sort((a, b) => a.minute - b.minute)
        .forEach(e => { const k = e.player + ICON[e.type]; (by[k] = by[k] || []).push(e.minute + off_); });
      $(sd === 'home' ? 'cmx-gh' : 'cmx-ga').innerHTML = Object.entries(by).map(([n, ms]) => `<p><span>${esc(n)}</span><b>${ms.join(', ')}</b></p>`).join('');
      $(sd === 'home' ? 'cmx-sh' : 'cmx-sa').innerHTML = subsOf(d, sd).map(s => `<p><i>${s.min + off_}'</i> <span class="up">▲</span> ${esc(s.on)}${s.off ? ' <span class="dn">▼</span> ' + esc(s.off) : ''}</p>`).join('');
    }
    const T = d.teams || {}, h = T.home || {}, a = T.away || {};
    const ph = h.possession > 0 ? h.possession : 50, pa = 100 - ph, cs = getComputedStyle(root), hc = cs.getPropertyValue('--hc'), ac = cs.getPropertyValue('--ac');
    Object.assign($('cmx-ph').style, { width: ph + '%', background: hc, color: cs.getPropertyValue('--hf') }); $('cmx-ph').textContent = ph + '%';
    Object.assign($('cmx-pa').style, { width: pa + '%', background: ac, color: cs.getPropertyValue('--af') }); $('cmx-pa').textContent = pa + '%';
    const f = (v, u) => v === undefined || v < 0 ? '-' : v + (u || '');
    $('cmx-stt').innerHTML = [['Remates', 'shots'], ['No alvo', 'on_target'], ['Ao lado', 'off_target'], ['Cantos', 'corners'], ['Livres', 'free_kicks'],
      ['Lançamentos', 'throw_ins'], ['Faltas', 'fouls'], ['Foras de jogo', 'offsides'], ['Cartões amarelos', 'yellow'], ['Cartões vermelhos', 'red'],
      ['Passes certos', 'pass_pct', '%'], ['Desarmes ganhos', 'tackle_pct', '%'], ['Cabeceamentos ganhos', 'header_pct', '%']]
      .map(([l, k, u]) => `<tr><td class="v">${f(h[k], u)}</td><td class="l">${l}</td><td class="v">${f(a[k], u)}</td></tr>`).join('');
    const bar = (x, y) => { const t = (x || 0) + (y || 0), p = t ? Math.round((x || 0) / t * 100) : 50;
      return `<div class="bar"><i style="width:${p}%;background:${hc}"></i><i style="width:${100 - p}%;background:${ac}"></i></div>`; };
    $('cmx-zon').innerHTML = `<p><b>${ph}%</b><span>Posse de bola</span><b>${pa}%</b>${bar(ph, pa)}</p>
      <p><b>${f(h.shots)}</b><span>Remates</span><b>${f(a.shots)}</b>${bar(h.shots, a.shots)}</p>
      <p><b>${f(h.on_target)}</b><span>No alvo</span><b>${f(a.on_target)}</b>${bar(h.on_target, a.on_target)}</p>
      <p><b>${f(h.corners)}</b><span>Cantos</span><b>${f(a.corners)}</b>${bar(h.corners, a.corners)}</p>`;
    for (const sd of ['home', 'away']) {
      const ps = (d.players || []).filter(p => p.side === sd).sort((x, y) => x.slot - y.slot);
      const left = p => p.sub_off > 0 || p.red_min > 0 || p.injury_min > 0;
      const tag = p => (p.slot >= 11 && p.sub_on > 0 ? `<small class="up">▲${p.sub_on + (d.offset || 0)}'</small>` : '') +
                       (p.sub_off > 0 ? `<small class="dn">▼${p.sub_off + (d.offset || 0)}'</small>` : '');
      const cls = p => p.slot >= 11 && !(p.sub_on > 0) ? 'bench' : left(p) ? 'out' : '';
      $(sd === 'home' ? 'cmx-rh' : 'cmx-ra').innerHTML = `<p style="color:var(--y);text-align:center;margin:0 0 .6cqw">${esc(sd === 'home' ? HOME : AWAY)}</p>` + ps.map(p => `<div class="cmx-row ${cls(p)}">
        <span class="n">${p.shirt}</span><span class="k ${p.red ? 'r' : p.yellow ? 'y' : ''}"></span>
        <span class="t">${esc(p.name)}${p.captain ? ' (c)' : ''}${p.goals ? '<small>' + '⚽'.repeat(Math.min(p.goals, 3)) + '</small>' : ''}${tag(p)}</span>
        <span class="v">${p.rating || ''}</span></div>`).join('');
      $(sd === 'home' ? 'cmx-th' : 'cmx-ta').innerHTML = '<tr><th></th><th style="text-align:left">Jogador</th><th>Cl</th><th>Gls</th><th>Ass</th><th>Rem</th><th>Passes</th><th>Desarmes</th><th>Cabeç.</th><th>Int</th><th>Fts</th><th>Cond</th></tr>' +
        ps.map(p => `<tr class="${cls(p)}"><td class="n"><span>${p.shirt}</span></td><td class="t">${esc(p.name)}${p.yellow ? ' 🟨' : ''}${p.red ? ' 🟥' : ''} ${tag(p)}</td>
          <td>${p.rating || '-'}</td><td>${p.goals || '-'}</td><td>${p.assists || '-'}</td><td>${p.shots ? p.shots + ' (' + p.on_target + ')' : '-'}</td>
          <td>${frac(p.passes_completed, p.passes)}</td><td>${frac(p.tackles_won, p.tackles)}</td><td>${frac(p.headers_won, p.headers)}</td><td>${p.interceptions || '-'}</td><td>${p.fouls || '-'}</td><td>${p.condition > 0 ? p.condition + '%' : '-'}</td></tr>`).join('');
    }
  }
  function drawResults() {
    let html = '', last = '';
    for (const r of results) {
      if (r.round !== last) { html += `<h4>${esc(r.round)}</h4>`; last = r.round; }
      html += `<p><span>${esc(r.home)}</span><b>${r.hg} - ${r.ag}</b><span>${esc(r.away)}</span></p>`;
    }
    $('cmx-resl').innerHTML = html || '<p style="display:block;text-align:center;color:#9a9ab0">Nenhum outro resultado ainda.</p>';
  }
  function drawLines() {
    const o = (applied || latest || {}).offset || 0;
    let prev = -1, html = '';
    for (const l of got.slice(0, shownN)) { const m = l[0] + o; html += `<p class="${isGoal(l[1]) || l[1] === 184 ? 'g' : isCard(l[1]) ? 'c' : l[1] === -1 ? 's' : ''}"><i>${m !== prev ? m + ' min' : ''}</i><span>${esc(l[2])}</span></p>`; prev = m; }
    const box = $('cmx-repl'), stick = box.scrollTop + box.clientHeight >= box.scrollHeight - 30;
    box.innerHTML = html || '<p class="cmx-empty" style="display:block">A narração aparece aqui quando a bola rolar.</p>';
    if (stick) box.scrollTop = box.scrollHeight;
    const cur = shownN ? got[shownN - 1] : null;
    if (cur) { const bx = $('cmx-box'); bx.textContent = cur[2]; bx.classList.remove('goal'); if (isGoal(cur[1])) { void bx.offsetWidth; bx.classList.add('goal'); } }
    bottom();
  }
  function state(d) {
    const o = d.offset || 0, cur = shownN ? got[shownN - 1] : null, min = Math.min((cur ? cur[0] : d.minute) + o, 120);
    const over = d.over && shownN >= got.length;
    $('cmx-min').textContent = over ? 'FIM' : min;
    $('cmx-half').textContent = over ? 'Fim de Jogo' : min <= 45 ? 'Primeiro Tempo' : min <= 90 ? 'Segundo Tempo' : 'Prorrogação';
    const st = $('cmx-st'); st.textContent = over ? 'Encerrado' : 'Ao vivo'; st.className = 'cmx-lb ' + (over ? '' : 'live');
  }

  /* O relógio: a linha i aparece em got[i][3] (ms do host) + off + BUF. off liga o relógio do host ao daqui pela
   * chegada: sobe na hora se a rede atrasou, desce devagar quando volta ao normal. Cada leva traz o estado do jogo,
   * aplicado quando a última linha dela aparece (o placar muda com a linha do gol). */
  function arrived(d, fresh) {
    const now = Date.now(), ts = fresh.map(l => l[3]).filter(t => t >= 0);
    if (ts.length) {
      const cand = now - Math.max(...ts);
      off = off === null ? cand : cand > off ? cand : off + (cand - off) * 0.1;
    }
    for (const l of fresh) got.push(l);
    batches.push({ upto: got.length, d });
  }
  function dueAt(l) { return l[3] >= 0 && off !== null ? l[3] + off + BUF : 0; }
  function tick() {
    if (document.hidden) return;                     /* em segundo plano não desenha; ao voltar, pula para o agora */
    const now = Date.now();
    let n = shownN;
    while (n < got.length && dueAt(got[n]) <= now) n++;
    let changed = n !== shownN;
    shownN = n;
    while (batches.length && batches[0].upto <= shownN) { render(batches.shift().d); changed = true; }
    if (changed) drawLines();
    if (latest) state(applied || latest);
  }
  setInterval(tick, 100);
  document.addEventListener('visibilitychange', tick);

  /* substituições: o jogo não as narra; a página põe uma linha na narração quando aparecem nos dados */
  function subLines(d, at) {
    const out = [];
    for (const sd of ['home', 'away'])
      for (const s of subsOf(d, sd)) {
        const k = sd + s.min + s.on;
        if (subsSeen.has(k)) continue;
        subsSeen.add(k);
        out.push([s.min, -1, `Substituição no ${sd === 'home' ? HOME : AWAY}: entra ${s.on}${s.off ? ', sai ' + s.off : ''}`, at]);
      }
    return out;
  }

  async function poll() {
    let wait = 0;
    try {
      const r = await fetch('api/aovivo.php?m=' + M + '&n=' + got.filter(l => l[1] !== -1).length + '&wait=' + (ver ? 1 : 0) + '&v=' + ver + '&r=' + (results.length ? 0 : 1), { cache: 'no-store' });
      const j = await r.json();
      info = j;
      paint(j.colours);
      $('cmx-date').innerHTML = esc(j.game_date || '');
      $('cmx-date2').textContent = j.game_date || '';
      $('cmx-comp').textContent = j.competition || '';
      $('cmx-round').textContent = j.round || '';
      if (j.results && j.results.length) { results = j.results; drawResults(); }
      const d = j.data;
      if (d) {
        if (d.v) ver = d.v;
        if (d.from < got.filter(l => l[1] !== -1).length) { got = []; shownN = 0; batches = []; subsSeen = new Set(); off = null; first = true; }   /* o mediador recomeçou */
        const fresh = d.lines; delete d.lines;
        latest = d;
        const lastT = fresh.length ? fresh[fresh.length - 1][3] : (got.length ? got[got.length - 1][3] : -1);
        const subs = subLines(d, lastT);
        if (first) {
          /* quem chega no meio do jogo: tudo até agora de uma vez */
          arrived(d, fresh.concat(subs));
          shownN = got.length;
          while (batches.length) render(batches.shift().d);
          drawLines();
          first = false;
        } else arrived(d, fresh.concat(subs));
        state(applied || d);
        if (off !== null) $('cmx-lag').textContent = '';
        wait = d.over ? 30000 : 0;
      } else {
        /* antes da bola rolar: o que se passa na sala, pelo site */
        const st = $('cmx-st'), live = j.phase === 'live' || j.phase === 'paused';
        st.className = 'cmx-lb ' + (live ? 'live' : 'wait');
        st.textContent = j.status !== 'scheduled' ? 'Sem transmissão' : live ? 'Ao vivo' : j.phase === 'expired' ? 'Sala fechada' : 'Aguardando';
        $('cmx-half').textContent = live ? 'Começando…' : 'Antes do Jogo';
        const pr = j.present || [];
        $('cmx-gh').innerHTML = `<p>${pr.includes('home') ? '✅ Técnico na sala' : '⏳ Esperando o técnico'}</p>`;
        $('cmx-ga').innerHTML = `<p>${pr.includes('away') ? '✅ Técnico na sala' : '⏳ Esperando o técnico'}</p>`;
        $('cmx-box').textContent = j.status !== 'scheduled' ? 'Este jogo não está sendo transmitido agora.'
          : live ? 'A bola vai rolar: a narração aparece aqui em instantes.'
          : j.phase === 'wait' ? 'O jogo abre na hora marcada. A partida começa quando os dois técnicos entrarem.'
          : j.phase === 'expired' ? 'Passou o prazo e a partida não começou.'
          : !j.ready ? 'O servidor está preparando o jogo. A partida começa quando os dois técnicos entrarem.'
          : 'A sala está aberta. A partida começa quando os dois técnicos entrarem e derem início.';
        wait = 3000;
      }
      bottom();
    } catch (e) { wait = 4000; }
    setTimeout(poll, wait);
  }
  drawResults();
  poll();
})();
</script>
