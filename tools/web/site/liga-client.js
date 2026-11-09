/* Barra do cliente da liga (liga.html = index.html + esta barra).
 * Lê o jogo do site da liga (?m=ID&t=CHAVE, o link "Entrar no jogo"), avisa a presença, envia prints da tela,
 * pede VAR e, se preciso, envia o placar. A montagem automática da partida no motor (data, times, suspensões,
 * prints de todas as abas) é a fase 2 do runtime; esta barra já funciona com o jogo normal. */
(function () {
  'use strict';
  const params = new URLSearchParams(location.search);
  const LIGA = (params.get('liga') || '/liga/').replace(/\/?$/, '/');
  const M = params.get('m');
  const T = params.get('t');
  const canvas = document.getElementById('screen');
  const bar = document.createElement('div');
  bar.id = 'liga';
  bar.innerHTML = `
<style>
  #liga { width: min(100%, calc((100vh - 120px) * 4 / 3)); max-width: 1600px; background: #1b2559; color: #fff; border-radius: 8px;
          padding: 8px 12px; box-sizing: border-box; display: grid; gap: 6px; }
  #liga .l1 { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
  #liga .t { font-weight: 700; font-size: 15px; }
  #liga .muted { color: #c9d0f0; }
  #liga .sus { color: #ffb3b3; font-size: 12px; }
  #liga .row { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  #liga input[type=text], #liga input[type=number] { width: auto; }
  #liga input[type=number] { width: 4em; }
  #liga .ok { color: #9be3b5; } #liga .err { color: #ffb3b3; }
  #liga details summary { cursor: pointer; color: #c9d0f0; font-size: 12px; }
  #liga a { color: #9cc1ff; }
</style>
<div class="l1"><span class="t" id="lg-title">Liga: carregando o jogo…</span><span class="muted" id="lg-when"></span>
  <span class="muted" id="lg-pres"></span><a id="lg-site" target="_blank" rel="noopener">abrir no site</a></div>
<div class="muted" id="lg-join"></div>
<div class="sus" id="lg-sus"></div>
<div class="row">
  <select id="lg-label" aria-label="Aba do print"></select>
  <button id="lg-shot" type="button">📸 Enviar print desta tela</button>
  <input id="lg-note" type="text" placeholder="VAR: o que aconteceu?" size="28">
  <button id="lg-var" type="button">Pedir VAR</button>
  <span id="lg-msg" class="muted"></span>
</div>
<details><summary>Enviar placar manualmente (só se o envio automático falhar)</summary>
  <div class="row" style="margin-top:6px"><span id="lg-hn">Casa</span><input id="lg-hg" type="number" min="0">
    x <input id="lg-ag" type="number" min="0"><span id="lg-an">Fora</span><button id="lg-res" type="button">Enviar placar</button></div>
</details>`;
  canvas.parentNode.insertBefore(bar, canvas);
  const $ = id => document.getElementById(id);
  const msg = (t, cls) => { const e = $('lg-msg'); e.textContent = t; e.className = cls || 'muted'; };
  if (!M || !T) { $('lg-title').textContent = 'Liga: abra este cliente pelo botão "Entrar no jogo" do site.'; return; }
  $('lg-site').href = LIGA + 'jogo.php?id=' + encodeURIComponent(M);

  let cfg = null;
  const api = (path, body) => fetch(LIGA + 'api/' + path, body ? { method: 'POST', body, headers: { 'X-Liga-Token': T } } :
                                    { headers: { 'X-Liga-Token': T } }).then(r => r.json());
  function form(extra) {
    const f = new FormData();
    f.append('m', M);
    for (const k in extra) f.append(k, extra[k]);
    return f;
  }
  const shotBlob = () => new Promise(res => canvas.toBlob(res, 'image/png'));

  async function load() {
    try {
      cfg = await api('match.php?m=' + encodeURIComponent(M));
      if (cfg.error) throw new Error(cfg.error);
    } catch (e) {
      $('lg-title').textContent = 'Liga: ' + e.message;
      return;
    }
    $('lg-title').textContent = `${cfg.competition} · ${cfg.round} · ${cfg.home.name} x ${cfg.away.name}`;
    const d = cfg.sched_ts ? new Date(cfg.sched_ts * 1000) : null;
    $('lg-when').textContent = (d ? 'marcado ' + d.toLocaleString('pt-BR', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '') +
      (cfg.game_date ? ' · data no jogo ' + cfg.game_date : '') + (cfg.you === 'home' || cfg.you === 'away' ? ' · você é ' + cfg[cfg.you].name : '');
    if (cfg.mediator_web)
      $('lg-join').innerHTML = 'Para jogar: Jogo em Rede \u2192 Juntar-se a Jogo em Rede \u2192 endere\u00e7o <b>' + cfg.mediator_web +
        '</b> \u2192 Adicionar Treinador \u2192 escolha o seu time (s\u00f3 os dois times do jogo aparecem) \u2192 Assumir Controlo \u2192 Terminar.';
    const sus = [cfg.home, cfg.away].filter(t => t.suspended.length).map(t => t.name + ': ' + t.suspended.map(p => p.player).join(', '));
    $('lg-sus').textContent = sus.length ? 'Suspensos: ' + sus.join(' · ') : '';
    $('lg-label').innerHTML = cfg.shots.map(s => `<option>${s.replace(/</g, '&lt;')}</option>`).join('');
    $('lg-hn').textContent = cfg.home.name;
    $('lg-an').textContent = cfg.away.name;
    ping();
    setInterval(ping, 30000);
  }

  async function ping() {
    try {
      const j = await api('presence.php', form({ src: 'client' }));
      if (j.present) $('lg-pres').textContent = 'Na sala: ' + (j.present.join(', ') || 'ninguém');
    } catch (e) { /* tenta de novo no próximo ciclo */ }
  }

  $('lg-shot').addEventListener('click', async () => {
    const sel = $('lg-label');
    const label = sel.value || 'print';
    msg('Enviando print…');
    try {
      const j = await api('shot.php', form({ label, file: new File([await shotBlob()], 'print.png', { type: 'image/png' }) }));
      if (j.error) throw new Error(j.error);
      sel.options[sel.selectedIndex].textContent = '✓ ' + label.replace(/^✓ /, '');
      if (sel.selectedIndex < sel.options.length - 1) sel.selectedIndex++;
      msg('Print "' + label + '" enviado.', 'ok');
    } catch (e) { msg('Falhou: ' + e.message, 'err'); }
  });

  $('lg-var').addEventListener('click', async () => {
    const note = $('lg-note').value.trim();
    if (!note) { msg('Escreva o motivo do VAR.', 'err'); $('lg-note').focus(); return; }
    msg('Pedindo VAR…');
    try {
      /* Por enquanto vai a tela atual (ex.: a tática do adversário com "*"); a cópia do arquivo da tática vem com a fase 2. */
      const j = await api('var.php', form({ note, file: new File([await shotBlob()], 'tela-var.png', { type: 'image/png' }) }));
      if (j.error) throw new Error(j.error);
      $('lg-note').value = '';
      msg('VAR pedido. A moderação vai analisar.', 'ok');
    } catch (e) { msg('Falhou: ' + e.message, 'err'); }
  });

  $('lg-res').addEventListener('click', async () => {
    const hg = $('lg-hg').value, ag = $('lg-ag').value;
    if (hg === '' || ag === '') { msg('Preencha o placar.', 'err'); return; }
    try {
      const r = await fetch(LIGA + 'api/result.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Liga-Token': T },
                                                    body: JSON.stringify({ m: +M, hg: +hg, ag: +ag, events: [] }) });
      const j = await r.json();
      if (j.error) throw new Error(j.error);
      msg('Placar enviado (preliminar).', 'ok');
    } catch (e) { msg('Falhou: ' + e.message, 'err'); }
  });

  load();
})();
