/* Leitura dos prints do CM 01/02 (admin/ocr.php): placar, gols, cartões e lesões do Panorama Jogo, os números das
 * Estatísticas Jogo e a tabela de jogadores dos Dados <time>. O OCR é o tesseract.js (assets/ocr/, roda no navegador
 * de quem modera). As telas do jogo têm posições fixas em 800x600: cada informação é lida no seu quadro. O resultado
 * vai para um formulário que a moderação confere e corrige antes de salvar. */
'use strict';
const OCR = (function () {
  const BASE = document.currentScript.src.replace(/[^/]*$/, '') + 'ocr/';
  let worker = null;
  async function getWorker(progress) {
    if (worker) return worker;
    progress && progress('Carregando o leitor de texto (uns 8 MB na primeira vez)…');
    worker = await Tesseract.createWorker('por', 1, {
      workerPath: BASE + 'worker.min.js', corePath: BASE, langPath: BASE, gzip: false, cacheMethod: 'none',
    });
    return worker;
  }

  /* ---- imagem: a janela do jogo em 800x600 ---- */
  function loadImage(src) {
    return new Promise((ok, bad) => { const i = new Image(); i.onload = () => ok(i); i.onerror = bad; i.src = src; });
  }
  /* Um print da janela inteira (800x600, 1024x768, 1600x1200...) vira 800x600. Outro formato: devolve null (a
   * moderação recorta só a janela do jogo). */
  function normalize(img) {
    const w = img.naturalWidth, h = img.naturalHeight, r = w / h;
    if (Math.abs(r - 4 / 3) > 0.04) return null;
    const c = document.createElement('canvas');
    c.width = 800; c.height = 600;
    const x = c.getContext('2d');
    x.imageSmoothingQuality = 'high';
    x.drawImage(img, 0, 0, 800, 600);
    return c;
  }
  function pixels(c) { return c.getContext('2d').getImageData(0, 0, c.width, c.height).data; }
  const px = (d, x, y) => { const i = (y * 800 + x) * 4; return [d[i], d[i + 1], d[i + 2]]; };
  const yellow = ([r, g, b]) => r > 170 && g > 170 && b < 110;

  /* Qual tela: a aba ativa tem borda amarela (em cima: Panorama, Estatísticas, Zonas, Relatório; embaixo: Dados do
   * mandante, Classificações, Dados do visitante). */
  function screenType(c) {
    const d = pixels(c);
    const score = (x0, x1, ys) => { let n = 0; for (const y of ys) for (let x = x0; x < x1; x++) if (yellow(px(d, x, y))) n++; return n; };
    const tabs = [
      ['panorama', 100, 272, [80, 81, 115, 116]], ['estatisticas', 273, 445, [80, 81, 115, 116]], ['zonas', 446, 617, [80, 81, 115, 116]],
      ['relatorio', 618, 790, [80, 81, 115, 116]], ['dados_home', 100, 330, [509, 510, 545, 546]], ['classificacoes', 331, 560, [509, 510, 545, 546]],
      ['dados_away', 561, 790, [509, 510, 545, 546]],
    ];
    let best = null, bn = 40;
    for (const [k, x0, x1, ys] of tabs) { const n = score(x0, x1, ys); if (n > bn) { bn = n; best = k; } }
    return best;
  }

  /* Um quadro da tela, aumentado e em preto e branco (texto preto): keep(r,g,b) diz o que é texto. */
  function crop(c, x0, y0, x1, y1, keep, scale = 3) {
    const w = x1 - x0, h = y1 - y0;
    const o = document.createElement('canvas');
    o.width = w * scale; o.height = h * scale;
    const ctx = o.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.drawImage(c, x0, y0, w, h, 0, 0, w * scale, h * scale);
    const im = ctx.getImageData(0, 0, o.width, o.height), d = im.data;
    for (let i = 0; i < d.length; i += 4) {
      const t = keep(d[i], d[i + 1], d[i + 2]) ? 0 : 255;
      d[i] = d[i + 1] = d[i + 2] = t; d[i + 3] = 255;
    }
    ctx.putImageData(im, 0, 0);
    return o;
  }
  const bright = (r, g, b) => Math.max(r, g, b) > 185 && !(Math.abs(r - g) < 25 && Math.abs(g - b) < 25 && r < 215);  /* texto, não a rede cinza do fundo */
  const light = (r, g, b) => Math.max(r, g, b) > 150;
  const gray = (r, g, b) => Math.max(r, g, b) > 108;
  const white = (r, g, b) => r > 150 && g > 150 && b > 150;   /* números brancos nas caixas azuis */   /* nomes cinza: quem saiu ou não entrou */
  const dark = (r, g, b) => r + g + b < 200;   /* números pretos nas caixas brancas do placar */

  async function read(c, box, keep, params) {
    const w = await getWorker();
    await w.setParameters(Object.assign({ tessedit_pageseg_mode: '7', tessedit_char_whitelist: '' }, params || {}));
    const r = await w.recognize(crop(c, box[0], box[1], box[2], box[3], keep));
    return r.data;
  }
  const digits = { tessedit_char_whitelist: '0123456789%' };
  const num = t => { const m = /\d+/.exec((t || '').replace(/[Oo]/g, '0').replace(/[lI|]/g, '1')); return m ? +m[0] : null; };

  /* Um número numa caixa: recorta justo nos pixels do texto, com margem branca (o tesseract erra dígito sozinho num
   * quadro grande), tenta os modos 8, 7 e 13; sem leitura, um traço fino é 1 e um aro é 0. */
  function pad(cv, p) {
    const o = document.createElement('canvas'); o.width = cv.width + 2 * p; o.height = cv.height + 2 * p;
    const x = o.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, o.width, o.height); x.drawImage(cv, p, p); return o;
  }
  function tight(c, x0, y0, x1, y1, keep) {
    const W = x1 - x0, H = y1 - y0, d = c.getContext('2d').getImageData(x0, y0, W, H).data;
    let a = W, b = -1, t = H, u = -1;
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) { const i = (y * W + x) * 4; if (keep(d[i], d[i + 1], d[i + 2])) { if (x < a) a = x; if (x > b) b = x; if (y < t) t = y; if (y > u) u = y; } }
    return b < 0 || u - t < 4 ? null : [Math.max(0, x0 + a - 1), Math.max(0, y0 + t - 1), Math.min(800, x0 + b + 2), Math.min(600, y0 + u + 2)];
  }
  /* Letras que o tesseract dá no lugar de um dígito sozinho. */
  const asDigits = t => (t || '').replace(/[oOóõòQD°]/g, '0').replace(/[lI|!]/g, '1').replace(/[sS]/g, '5').replace(/[zZ]/g, '2')
    .replace(/[bG]/g, '6').replace(/B/g, '8').replace(/g/g, '9').replace(/[^0-9]/g, '');
  /* Um número numa caixa: recorte justo nos pixels do texto com margem branca. A fonte pequena (tabela de jogadores,
   * uns 10 px) lê melhor ampliada 2x em modo "um caractere" (10), que também pega "99" e "10"; a grande (estatísticas)
   * ampliada 4x em modo linha (7). */
  async function readNum(c, x0, y0, x1, y1, keep) {
    const bb = tight(c, x0, y0, x1, y1, keep);
    if (!bb) return null;
    const bh = bb[3] - bb[1], w = await getWorker();
    const tries = bh <= 13
      ? [[2, '10', 1], [2, '10', 0], [5, '10', 1], [8, '10', 1], [3, '7', 1]]
      : [[4, '7', 1], [4, '10', 1], [4, '13', 1], [3, '10', 0], [4, '8', 1]];
    /* largo demais para um dígito só: procura uma leitura com dois (o "1" fino e o segundo dígito somem às vezes) */
    const bw = bb[2] - bb[0], two = bw > bh * (bh <= 13 ? 1.05 : 1.25);
    let first = null;
    for (const [sc, ps, digitsOnly] of tries.concat(two ? [[3, '10', 1], [6, '7', 1], [2, '7', 1]] : [])) {
      await w.setParameters({ tessedit_pageseg_mode: ps, tessedit_char_whitelist: digitsOnly ? '0123456789%' : '' });
      const t = asDigits((await w.recognize(pad(crop(c, bb[0], bb[1], bb[2], bb[3], keep, sc), 6 * sc))).data.text);
      if (!t) continue;
      if (!two || t.length >= 2) return +t.slice(0, 3);
      if (first === null) first = +t;
    }
    if (first === null && bw <= bh * 0.5) return 1;      /* só um traço fino: o "1", que o tesseract não lê sozinho */
    return first;
  }

  /* ---- telas ---- */
  /* O placar do topo usa uma fonte de segmentos (como um relógio digital), que o tesseract erra muito (o "2"); lê
   * cada dígito pelos sete segmentos acesos. Volta null se não reconhecer, e aí tenta o tesseract. */
  const SEG = { a: [.3, .7, 0, .2], d: [.3, .7, .8, 1], g: [.3, .7, .4, .6], f: [0, .3, .2, .4], b: [.7, 1, .2, .4], e: [0, .3, .6, .8], c: [.7, 1, .6, .8] };
  const SEG_DIGIT = { abcdef: 0, bc: 1, abdeg: 2, abcdg: 3, bcfg: 4, acdfg: 5, acdefg: 6, abc: 7, abcdefg: 8, abcdfg: 9 };
  function readScore(c, x0, y0, x1, y1) {
    const W = x1 - x0, H = y1 - y0, d = c.getContext('2d').getImageData(x0, y0, W, H).data;
    const dk = (x, y) => { const i = (y * W + x) * 4; return d[i] + d[i + 1] + d[i + 2] < 200; };
    let n = 0;
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) if (dk(x, y)) n++;
    if (n === 0 || n > W * H * 0.4) return null;            /* caixa vazia ou não é a caixa do placar */
    const cols = [];
    for (let x = 0; x < W; x++) { for (let y = 0; y < H; y++) if (dk(x, y)) { cols.push(x); break; } }
    const runs = [];
    let s = cols[0], prev = s;
    for (const x of cols.slice(1)) { if (x > prev + 1) { runs.push([s, prev]); s = x; } prev = x; }
    runs.push([s, prev]);
    let out = '';
    for (const [a, b] of runs) {
      let t = -1, u = -1;
      for (let y = 0; y < H; y++) for (let x = a; x <= b; x++) if (dk(x, y)) { if (t < 0) t = y; u = y; break; }
      const w = b - a + 1, h = u - t + 1;
      if (h < 8) continue;
      if (w <= h * 0.5) { out += '1'; continue; }
      let on = '';
      for (const k of Object.keys(SEG).sort()) {
        const [p, q, r, z] = SEG[k];
        const xa = a + Math.floor(p * w), xb = Math.max(xa + 1, a + Math.floor(q * w)), ya = t + Math.floor(r * h), yb = Math.max(ya + 1, t + Math.floor(z * h));
        let m = 0;
        for (let y = ya; y < yb; y++) for (let x = xa; x < xb; x++) if (dk(x, y)) m++;
        if (m / ((xb - xa) * (yb - ya)) > 0.25) on += k;
      }
      if (!(on in SEG_DIGIT)) return null;
      out += SEG_DIGIT[on];
    }
    return out === '' ? null : +out;
  }
  async function header(c) {
    const hg = readScore(c, 396, 18, 438, 64), ag = readScore(c, 454, 18, 496, 64);
    return {
      home: (await read(c, [104, 14, 386, 66], bright)).text.trim(),
      away: (await read(c, [504, 14, 788, 66], bright)).text.trim(),
      hg: hg !== null ? hg : await readNum(c, 396, 18, 438, 64, dark),
      ag: ag !== null ? ag : await readNum(c, 454, 18, 496, 64, dark),
    };
  }

  /* Panorama: em cada lado, uma linha por jogador: "Nome 16, 45" (gols), em verde "Nome lesionado 59", em vermelho
   * a expulsão. A cor da linha diz o tipo. */
  async function panorama(c) {
    const d = pixels(c), out = [];
    for (const [side, x0, x1] of [['home', 112, 448], ['away', 452, 786]]) {
      const w = await getWorker();
      await w.setParameters({ tessedit_pageseg_mode: '6', tessedit_char_whitelist: '' });
      const r = await w.recognize(crop(c, x0, 192, x1, 470, bright));
      for (const line of r.data.lines || []) {
        const text = line.text.replace(/\s+/g, ' ').trim();
        if (!/[A-Za-zÀ-ú]{2}/.test(text) || !/\d/.test(text)) continue;
        /* cor: amostra dos pixels claros da linha */
        const y0 = 192 + Math.floor(line.bbox.y0 / 3), y1 = 192 + Math.ceil(line.bbox.y1 / 3);
        const lx0 = x0 + Math.floor(line.bbox.x0 / 3), lx1 = x0 + Math.ceil(line.bbox.x1 / 3);
        let g = 0, red = 0, n = 0;
        for (let y = y0; y < y1; y++) for (let x = lx0; x < lx1; x++) {
          const [R, G, B] = px(d, x, y);
          if (Math.max(R, G, B) < 150) continue;
          n++;
          if (G > R + 60 && G > B + 60) g++;
          else if (R > G + 80 && R > B + 80) red++;
        }
        const type = g > n * 0.3 ? 'injury' : red > n * 0.3 ? 'red' : 'goal';
        const mins = (text.match(/\d{1,3}/g) || []).map(Number).filter(m => m > 0 && m < 130);
        let name = text.replace(/[\d,()+'’.]+/g, ' ').replace(/\b(lesionado|lesionada|expulso|expulsa|pen|gc|g\.c)\b/gi, ' ').replace(/\s+/g, ' ').trim();
        const pen = /\bpen\b/i.test(text), own = /\bg\.?c\b|contra/i.test(text);
        for (const m of mins.length ? mins : [null])
          out.push({ side, type: type === 'goal' ? (pen ? 'pen' : own ? 'own' : 'goal') : type, minute: m, player: name, raw: text });
      }
    }
    return out;
  }

  /* Estatísticas: 13 linhas de números, mandante à esquerda e visitante à direita. */
  const STAT_KEYS = ['shots', 'on_target', 'off_target', 'corners', 'free_kicks', 'throw_ins', 'fouls', 'offsides',
                     'pass_pct', 'tackle_pct', 'header_pct', 'yellow', 'red'];
  async function estatisticas(c) {
    const t = { home: {}, away: {} };
    for (let i = 0; i < STAT_KEYS.length; i++) {
      const y = Math.round(146 + i * 27.7);
      t.home[STAT_KEYS[i]] = (await readNum(c, 116, y - 10, 202, y + 10, light)) ?? 0;
      t.away[STAT_KEYS[i]] = (await readNum(c, 688, y - 10, 774, y + 10, light)) ?? 0;
    }
    return t;
  }

  /* Dados <time>: até 20 linhas: camisa, nome, entrada/saída e os números (as colunas pelo centro de cada uma). */
  const COLS = [['passes', 377], ['passes_completed', 407], ['key_passes', 435], ['tackles', 466], ['tackles_won', 495],
                ['key_tackles', 523], ['headers', 553], ['headers_won', 583], ['key_headers', 611], ['assists', 641],
                ['shots', 670], ['on_target', 700], ['condition', 729], ['rating', 753], ['goals', 772]];
  async function dados(c) {
    const rows = [], w = await getWorker(), d = pixels(c);
    for (let i = 0; i < 20; i++) {
      const y = Math.round(151 + i * 17.95);
      await w.setParameters({ tessedit_pageseg_mode: '7', tessedit_char_whitelist: '' });
      const name = (await w.recognize(crop(c, 162, y - 9, 300, y + 9, gray))).data.text.replace(/\(c\)/i, '').replace(/[^\p{L} .'\-]/gu, '').trim();
      if (name.length < 2) continue;
      /* o cartão é um retângulo amarelo ou vermelho antes do nome */
      let yl = 0, rd = 0;
      for (let yy = y - 7; yy <= y + 7; yy++) for (let xx = 148; xx < 162; xx++) {
        const [R, G, B] = px(d, xx, yy);
        if (R > 180 && G < 80 && B < 80) rd++; else if (R > 190 && G > 160 && B < 90) yl++;
      }
      const shirt = await readNum(c, 112, y - 8, 148, y + 8, white);
      const sub = (await read(c, [300, y - 9, 358, y + 9], light, { tessedit_char_whitelist: 'subentxpl0123456789 ' })).text.trim();
      const p = { name, shirt, sub, yellow: yl > 12 ? 1 : 0, red: rd > 12 ? 1 : 0 };
      /* cada coluna na sua célula (meio caminho até as vizinhas) */
      for (let k = 0; k < COLS.length; k++) {
        const x = COLS[k][1], l = k ? (x + COLS[k - 1][1]) / 2 : x - 14, rr = k + 1 < COLS.length ? (x + COLS[k + 1][1]) / 2 : x + 12;
        const v = await readNum(c, Math.round(l), y - 8, Math.round(rr), y + 8, light);
        p[COLS[k][0]] = v === null && COLS[k][0] !== 'rating' && COLS[k][0] !== 'goals' ? 0 : v;   /* sem leitura: 0 (o tesseract não lê um 0 sozinho) */
      }
      if (p.goals === null) delete p.goals;
      const minute = k => { const m = new RegExp(k + '\\s*(\\d{1,3})').exec(sub); if (!m) return null; let v = +m[1]; if (v > 130) v = +m[1].slice(0, 2); return v; };
      if (minute('sub') !== null) p.sub_off = minute('sub');
      if (minute('ent') !== null) p.sub_on = minute('ent');
      if (minute('exp') !== null) p.red_min = minute('exp');
      if (p.rating == null && !p.passes && !p.condition) continue;     /* reserva que não entrou */
      rows.push(p);
    }
    return rows;
  }

  async function readShot(src, progress) {
    const img = await loadImage(src);
    const c = normalize(img);
    if (!c) return { error: 'O print não está no formato da janela do jogo (4:3). Recorte só a janela do CM e envie de novo.' };
    const type = screenType(c);
    if (!['panorama', 'estatisticas', 'dados_home', 'dados_away'].includes(type)) return { type, skip: true };
    await getWorker(progress);
    const out = { type, header: await header(c) };
    if (type === 'panorama') out.events = await panorama(c);
    if (type === 'estatisticas') out.teams = await estatisticas(c);
    if (type === 'dados_home' || type === 'dados_away') out.players = await dados(c);
    return out;
  }

  /* ---- nomes: o lido parecido com um do elenco vira o do elenco ---- */
  const fold = s => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z ]/g, '').trim();
  function lev(a, b) {
    const m = a.length, n = b.length, d = Array.from({ length: m + 1 }, (_, i) => [i]);
    for (let j = 1; j <= n; j++) d[0][j] = j;
    for (let i = 1; i <= m; i++) for (let j = 1; j <= n; j++)
      d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    return d[m][n];
  }
  function matchName(read, roster) {
    const a = fold(read);
    if (!a) return read;
    let best = null, bs = 0;
    for (const full of roster) {
      const b = fold(full), last = b.split(' ').pop();
      const s = Math.max(1 - lev(a, b) / Math.max(a.length, b.length), last.length > 3 && a.includes(last) ? 0.8 : 0,
                         1 - lev(a, last) / Math.max(a.length, last.length));
      if (s > bs) { bs = s; best = full; }
    }
    return bs >= 0.62 ? best : read;
  }

  return { readShot, matchName, STAT_KEYS, fold, _dbg: { read, crop, normalize, loadImage, getWorker, num, light, bright, dark, pad, tight } };
})();
