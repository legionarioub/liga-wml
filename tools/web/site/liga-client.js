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
  <input id="lg-note" type="text" placeholder="VAR: o que aconteceu? (opcional)" size="32">
  <button id="lg-var" type="button">🚩 Pedir VAR (checar a tática do adversário)</button>
  <span id="lg-msg" class="muted"></span>
</div>`;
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
    ping();
    setInterval(ping, 30000);
  }

  async function ping() {
    try {
      const j = await api('presence.php', form({ src: 'client' }));
      if (j.present) $('lg-pres').textContent = 'Na sala: ' + (j.present.join(', ') || 'ninguém');
    } catch (e) { /* tenta de novo no próximo ciclo */ }
  }

  $('lg-var').addEventListener('click', async () => {
    const note = $('lg-note').value.trim();
    if (!confirm('Pedir VAR? O mediador salva a tática que o adversário está usando agora e manda para a moderação conferir.')) return;
    msg('Pedindo VAR…');
    try {
      /* VAR = checar a tática: o mediador salva as táticas em uso no jogo (api/jobs.php → api/tactic.php). */
      const j = await api('var.php', form({ note }));
      if (j.error) throw new Error(j.error);
      $('lg-note').value = '';
      msg('VAR pedido: o mediador salva a tática do adversário em instantes e a moderação confere.', 'ok');
    } catch (e) { msg('Falhou: ' + e.message, 'err'); }
  });

  load();
})();
