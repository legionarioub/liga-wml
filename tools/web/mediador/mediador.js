#!/usr/bin/env node
// The league mediator's sidecar (docs/research/2026-11-09-liga-*.md, src/recomp_rt/win/liga_host.c).
//
// Runs on the league's VPS next to the mediator build of the game ("CM0102 GS Mediador.exe", -DRECOMP_LIGA=ON).
// Every 20 s it asks the league site for scheduled matches whose room is open (liga/api/jobs.php). Matches run side by
// side, each in its own folders and on its own "slot": slot 1 listens on the game's port 6667 (desktop players over
// Radmin and browsers at 10.66.0.1), slot N on port 6667 + 10 (N - 1), which only browsers reach (10.66.0.N through
// the relay's bridge). For each match it:
//   1. makes a fresh user folder with a copy of the league save,
//   2. writes the job file and starts the game with a script that restores the save as a network game and takes the
//      host's own manager (ABC) on Manager Status; liga_host.c then waits there for the two clubs' managers, adds the
//      friendly, applies the suspensions, goes on holiday and clicks Finish,
//   3. reports to the site: presence of each club (status.txt), the result (result.txt), the screenshots (*.png)
//      and the tactics the clubs used (*.tct), and ends the game when done.txt appears.
//
// No dependencies (Node 18+). Config: mediador.json next to this file (see mediador.sample.json).
'use strict';
const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');
const net = require('net');
const os = require('os');

const CONF_FILE = process.argv[2] || path.join(__dirname, 'mediador.json');
const conf = JSON.parse(fs.readFileSync(CONF_FILE, 'utf8'));
const SITE = conf.site.replace(/\/?$/, '/');
// The log also goes to a file: C:\\liga-deploy\\resultado\\mediador-log.txt when that folder exists (it comes back to
// Thiago's PC through Syncthing, with the deploy results), else mediador-log.txt next to this file.
const LOG_DIR = conf.logDir || (fs.existsSync('C:\\liga-deploy\\resultado') ? 'C:\\liga-deploy\\resultado' : __dirname);
const LOG_FILE = path.join(LOG_DIR, 'mediador-log.txt');
const log = (...a) => {
  const line = [new Date().toISOString(), ...a].join(' ');
  console.log(line);
  try {
    if (fs.existsSync(LOG_FILE) && fs.statSync(LOG_FILE).size > 2e6) {
      const t = fs.readFileSync(LOG_FILE, 'utf8');
      fs.writeFileSync(LOG_FILE, t.slice(t.length - 1e6));
    }
    fs.appendFileSync(LOG_FILE, line + '\r\n');
  } catch (_) { /* the log file is a help, never a stop */ }
};
// Temporary folders: a match's (or the squads') work folder once its game closed, and the deploy's applied zips.
function removeDir(dir) {
  try { fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5, retryDelay: 2000 }); log('pasta apagada:', dir); }
  catch (e) { log('pasta nao apagada (tento de novo depois):', dir, e.message); }
}
let cleanedAt = 0;
function cleanOld() {
  if (Date.now() - cleanedAt < 3600e3) return;
  cleanedAt = Date.now();
  const busy = new Set([...running.values()].map(j => j.dir));
  if (rosterRun && rosterRun.dir) busy.add(rosterRun.dir);
  try {
    for (const d of fs.readdirSync(conf.work)) {
      const m = /^(jogo|elencos)-.*-(\d{12,})$/.exec(d), dir = path.join(conf.work, d);
      if (!m || busy.has(dir) || Date.now() - +m[2] < 6 * 3600e3) continue;   // a folder of the last 6 h may be a game still open
      if (m[1] === 'jogo') keepGameLog({ dir, match: d.split('-')[1] });
      removeDir(dir);
    }
  } catch (e) { log('limpeza:', e.message); }
  // the deploy's applied zips (older than 3 days) and its leftover work folders
  const dep = 'C:\\liga-deploy';
  for (const [sub, days] of [['aplicados', 3], ['trabalho', 1]]) {
    const d = path.join(dep, sub);
    if (!fs.existsSync(d)) continue;
    for (const f of fs.readdirSync(d)) {
      const full = path.join(d, f);
      try { if (Date.now() - fs.statSync(full).mtimeMs > days * 86400e3) { fs.rmSync(full, { recursive: true, force: true }); log('apagado:', full); } }
      catch (e) { log('nao apagado:', full, e.message); }
    }
  }
}

// The game's own log of a match (jogo.log), its last lines, next to the mediator's log when the match ends.
function keepGameLog(job) {
  try {
    const f = path.join(job.dir, 'jogo.log');
    if (!fs.existsSync(f)) return;
    const lines = fs.readFileSync(f, 'utf8').split(/\r?\n/).filter(l => !/^ALSA|^recomp: script \d+ (up|down|move)/.test(l));
    fs.writeFileSync(path.join(LOG_DIR, `jogo-${job.match}.log.txt`), lines.slice(-400).join('\r\n'));
  } catch (_) { /* help only */ }
}

// The host's click path (verified on the pure GS build, 800x600; docs/research/2026-11-09-liga-network-host.md, 4):
// first start of a fresh user folder (Game Settings), Network Play, Restore, game name, the save's row, Ok,
// then on Manager Status the host takes ABC (first row) and answers Yes.
// The name is typed one character every 100 ms, so Next waits for the whole name; then the Select File screen
// (0x58f7c0) is awaited before the save's row is clicked (a slow server lists the saves of the game folder late).
function restoreScript(gameName) {
  const next = 6500 + 100 * gameName.length + 1500;
  return [
    '1000 click 400 300', 'wait setup',
    '1000 click 612 389', 'wait screen:0x823950', '3200 click 522 272', '4000 click 662 524', 'wait setup',
    '1000 click 277 389', '4000 click 277 242', `6500 type ${gameName}`, `${next} click 705 572`, `${next + 1500} click 705 572`,
    'wait screen:0x58f7c0 120000', '2500 click 445 257', '4500 click 705 573', 'wait screen:0x81ff10 1800000',
    `2000 click ${conf.hostRow ? conf.hostRow.join(' ') : '150 188'}`, 'wait screen:0x823420', '1500 click 705 572',
  ].join('; ');
}

// The screenshots run in single player on the save that the network game wrote after the result (liga-relatorio.sav):
// Game Settings of a fresh user folder, then Restore Saved Game, its row, Ok.
function loadScript() {
  return [
    '1000 click 400 300', 'wait setup',
    '1000 click 612 389', 'wait screen:0x823950', '3200 click 522 272', '4000 click 662 524', 'wait setup',
    '1000 click 277 291', '4000 click 445 257', '6000 click 705 573',
  ].join('; ');
}

const VERSION = '2026-11-30c';

async function api(file, opts = {}) {
  const url = new URL(file, SITE + 'api/');
  const r = await fetch(url, { ...opts, headers: { 'X-Liga-Host': conf.key, ...(opts.headers || {}) } });
  const t = await r.text();
  let j;
  try { j = JSON.parse(t); } catch (_) { throw new Error(`${file}: ${r.status} ${t.slice(0, 200)}`); }
  if (j.error) throw new Error(`${file}: ${j.error}`);
  return j;
}

function form(fields, file, fileName) {
  const f = new FormData();
  for (const [k, v] of Object.entries(fields)) f.append(k, String(v));
  if (file) f.append('file', new Blob([fs.readFileSync(file)]), fileName || path.basename(file));
  return f;
}

function readKv(file) {
  const out = { lines: [] };
  for (const line of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const i = line.indexOf('=');
    if (i < 0) continue;
    const k = line.slice(0, i), v = line.slice(i + 1);
    out.lines.push([k, v]);
    out[k] = v;
  }
  return out;
}

const running = new Map();   // key -> job (several matches side by side, one slot each)   // { match, dir, out, proc, sent: Set, resultSent, started, info }

function findFile(dir, name) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) { const r = findFile(p, name); if (r) return r; }
    else if (e.name.toLowerCase() === name) return p;
  }
  return null;
}

// The season's save named on the site (Painel → Temporadas): a file in the game folder (or a full path); else the
// mediador.json save.
function seasonSave(name) {
  for (const p of name ? [path.resolve(conf.game, name), path.resolve(name)] : [])
    if (fs.existsSync(p)) return p;
  if (name) log('aviso: save da temporada nao encontrado:', name, '- uso', conf.save);
  return conf.save;
}

// The router of the desktop CM (conf.router, on by default): one Radmin IP for every match. It listens on the game's
// port 6667 and sends each connection to the host of the match of the joiner's club, known by the joiner's Radmin IP
// (Minha conta on the site, up to 3 per coach, sent by jobs.php as home.radmin / away.radmin). The hosts then listen
// on other ports: slot 1 on 6660, slot N on 6667 + 10 (N - 1) as before (the browsers' relay bridges 10.66.0.1 to
// 6667, the router, which sends the server's own connections to slot 1; 10.66.0.N to the slot's port).
const ROUTER_PORT = 6667, SLOT1_PORT = 6660;
let routerOn = false;
const slotPort = slot => slot === 1 ? (routerOn ? SLOT1_PORT : 6667) : 6667 + (slot - 1) * 10;
const ownAddrs = () => new Set(['127.0.0.1', ...Object.values(os.networkInterfaces()).flat().filter(a => a && a.family === 'IPv4').map(a => a.address)]);
function routeOf(ip) {
  const open = [...running.values()].filter(j => !j.stopped && !j.preparing && j.proc && !j.exited && !j.reportRun);
  const byIp = open.find(j => ['home', 'away'].some(side => ((j.info && j.info[side] && j.info[side].radmin) || []).includes(ip)));
  if (byIp) return { job: byIp, why: 'IP do Radmin do time' };
  if (ownAddrs().has(ip)) return { job: open.find(j => j.slot === 1), slot: 1, why: 'conexao do proprio servidor (navegador)' };
  if (open.length === 1) return { job: open[0], why: 'unico jogo aberto' };
  // unknown IP with several matches open: the match that still waits for a club, else slot 1
  const waiting = open.find(j => (j.presentCount || 0) < 2);
  return { job: waiting || open.find(j => j.slot === 1) || open[0], why: 'IP nao cadastrado' };
}
let routerServer = null;
// Painel → Temporadas → Roteador (jobs.php "router"): switched only with no match open, since the hosts' ports depend on it
// The Windows firewall rule for the router's port (asked by Thiago, 2026-11-26): TCP 6667 in, once, if it is not there.
// It needs the mediator's window to run as administrator; otherwise the log says so and the rule is made by hand.
const FW_RULE = 'Liga WML roteador';
function firewallRule() {
  if (process.platform !== 'win32') return;
  const show = spawn('netsh', ['advfirewall', 'firewall', 'show', 'rule', `name=${FW_RULE}`], { windowsHide: true });
  show.on('error', e => log('firewall: netsh nao abriu:', e.message));
  show.on('exit', code => {
    if (code === 0) { log('firewall: a regra', FW_RULE, '(TCP 6667) ja existe'); return; }
    const add = spawn('netsh', ['advfirewall', 'firewall', 'add', 'rule', `name=${FW_RULE}`, 'dir=in', 'action=allow', 'protocol=TCP', 'localport=6667'], { windowsHide: true });
    add.on('error', e => log('firewall: netsh nao abriu:', e.message));
    add.on('exit', c => log(c === 0 ? `firewall: regra "${FW_RULE}" criada (TCP 6667 liberada)`
      : `firewall: NAO consegui criar a regra (codigo ${c}): o mediador nao esta como administrador. Crie a regra TCP 6667 a mao.`));
  });
}
firewallRule();

async function routerWanted(want) {
  if (conf.router === false) want = false;
  if (running.size || rosterRun) return;
  if (want && !routerServer) await startRouter();
  if (!want && routerServer) { routerServer.close(); routerServer = null; routerOn = false; log('roteador desligado (o jogo 1 volta para a porta 6667)'); }
}
function startRouter() {
  const server = net.createServer(sock => {
    const ip = (sock.remoteAddress || '').replace(/^::ffff:/, '');
    const r = routeOf(ip);
    const slot = r.job ? r.job.slot : (r.slot || 1);
    const port = slotPort(slot);
    const host = (sock.localAddress || '127.0.0.1').replace(/^::ffff:/, '');
    log('roteador:', ip, '->', r.job ? 'jogo ' + r.job.match : 'nenhum jogo aberto', `(vaga ${slot}, porta ${port}; ${r.why})`);
    const up = net.connect(port, host === '0.0.0.0' ? '127.0.0.1' : host);
    sock.setNoDelay(true); up.setNoDelay(true);
    sock.pipe(up); up.pipe(sock);
    const end = () => { sock.destroy(); up.destroy(); };
    sock.on('error', end); up.on('error', e => { log('roteador:', ip, 'porta', port + ':', e.message); end(); });
    sock.on('close', end); up.on('close', end);
  });
  routerServer = server;
  server.on('error', e => { routerOn = false; routerServer = null; log('roteador NAO abriu na porta', ROUTER_PORT + ':', e.message, '(o jogo 1 fica na 6667, como antes)'); });
  return new Promise(resolve => {
    server.once('error', () => resolve());
    server.listen(ROUTER_PORT, '0.0.0.0', () => { routerOn = true; log('roteador do CM do PC na porta', ROUTER_PORT, '(jogo 1 na porta', SLOT1_PORT + ')'); resolve(); });
  });
}
const slotAddr = slot => slot === 1 ? (conf.webAddr || '10.66.0.1') : `10.66.0.${slot}`;

function runGame(dir, user, jobLines, script, slot = 1) {
  const jobFile = path.join(dir, 'job.txt');
  fs.writeFileSync(jobFile, jobLines.join('\n') + '\n', 'utf8');
  const env = { ...process.env, RECOMP_USER_DIR: user, CM0102_LIGA_JOB: jobFile, RECOMP_SCRIPT: script, RECOMP_NO_BOX: '1',
                // the tactics folder shows only the two clubs' registered tactics (put in the user folder) and takes no new ones
                RECOMP_LOCKED_FOLDER: 'tactics' };
  if (slotPort(slot) !== 6667) env.RECOMP_NET_TCP_PORT = String(slotPort(slot));
  const logFile = fs.openSync(path.join(dir, 'jogo.log'), 'a');
  return spawn(conf.exe, conf.args || [], { cwd: conf.game, env, stdio: ['ignore', logFile, logFile], windowsHide: false });
}

// Preparation: the save goes to the day before the match (27/12) with nobody joined and no offer for the two clubs,
// so that the players join on the eve and one Continue brings the match day. Returns the save to use.
function prepare(job, j, dir, base, official) {
  return new Promise(resolve => {
    const user = path.join(dir, 'prep-user'), out = path.join(dir, 'prep-out');
    fs.mkdirSync(user, { recursive: true });
    fs.mkdirSync(out, { recursive: true });
    fs.copyFileSync(official, path.join(user, path.basename(official)));
    log('jogo', j.match, 'preparando o save (indo para a vespera do jogo)...');
    const proc = runGame(dir, user, [...base, `out=${out}`, 'prep=1'], restoreScript(job.gameName), job.slot);
    job.proc = proc;
    const timer = setTimeout(() => { try { proc.kill(); } catch (_) {} }, (conf.prepMinutes || 15) * 60e3);
    proc.on('exit', code => {
      clearTimeout(timer);
      const saved = findFile(user, 'samesave.sav');
      const skip = fs.existsSync(path.join(out, 'prep.txt')) && /skip/.test(fs.readFileSync(path.join(out, 'prep.txt'), 'utf8'));
      if (saved) log('jogo', j.match, 'save preparado:', saved);
      else log('jogo', j.match, skip ? 'o save ja esta na vespera' : `preparo falhou (codigo ${code}): uso o save oficial`);
      resolve(saved || official);
    });
  });
}

// The network game's name: "TeamA-x-TeamB" (the script types one word), so the players see which match it is.
function gameName(j) {
  const w = n => (n || '').normalize('NFD').replace(/[^A-Za-z0-9]/g, '').slice(0, 10) || 'Time';
  return `${w(j.home.name)}-x-${w(j.away.name)}`;
}

// The two clubs' registered tactics (Painel → Táticas) into the game's tactics folder of this match only.
async function putTactics(j, user) {
  const dir = path.join(user, 'tactics');
  fs.mkdirSync(dir, { recursive: true });
  let n = 0;
  for (const side of ['home', 'away'])
    for (const t of j[side].tactics || []) {
      const r = await fetch(new URL('tactics.php?id=' + t.id, SITE + 'api/'), { headers: { 'X-Liga-Host': conf.key } });
      if (!r.ok) { log('jogo', j.match, 'tatica nao baixou:', t.name); continue; }
      const name = `${j[side].name} - ${t.name}`.replace(/[\\/:*?"<>|]/g, '').slice(0, 80) + '.tct';
      fs.writeFileSync(path.join(dir, name), Buffer.from(await r.arrayBuffer()));
      n++;
    }
  log('jogo', j.match, `${n} tatica(s) no jogo`);
}

async function startJob(j, slot) {
  const dir = path.join(conf.work, `jogo-${j.match}-${Date.now()}`);
  const user = path.join(dir, 'user'), out = path.join(dir, 'out');
  fs.mkdirSync(user, { recursive: true });
  fs.mkdirSync(out, { recursive: true });
  const base = [`home=${j.home.game_name}`, `away=${j.away.game_name}`, `date=${j.game_date || '28/12/2002'}`];
  // A cup tie is one job with both legs (leg 2 the next day, home and away swapped); its files have "_2" / "2_".
  const legs = (j.legs && j.legs.length ? j.legs : [{ match: j.match, offset: j.offset || 0, limit: j.limit || 0 }])
    .map((l, i) => ({ ...l, home: i ? j.away : j.home, away: i ? j.home : j.away, file: i ? '_2' : '', png: i ? '2_' : '',
                      resultSent: false, statsSent: false, interrupted: 0 }));
  const job = { key: j.key || 'm-' + j.match, match: j.match, legs, dir, out, proc: null, sent: new Set(), resultSent: false, info: j,
                started: Date.now(), lastPresence: 0, preparing: true, slot, gameName: gameName(j) };
  running.set(job.key, job);
  log('jogo', j.match, `vaga ${slot}: endereco ${slotAddr(slot)}, jogo de rede "${job.gameName}"`);
  const official = seasonSave(j.save);
  const save = conf.prepare === false ? official : await prepare(job, j, dir, base, official);
  if (job.stopped) return;
  // The save is ready a few minutes early; the host opens at the scheduled time.
  const wait = (j.sched_ts || 0) * 1000 - Date.now();
  if (wait > 0) {
    log('jogo', j.match, `save pronto; o host abre na hora marcada (em ${Math.round(wait / 1000)} s)`);
    await new Promise(r => setTimeout(r, wait));
    if (job.stopped) return;
  }
  fs.copyFileSync(save, path.join(user, path.basename(official)));
  await putTactics(j, user).catch(e => log('jogo', j.match, 'taticas:', e.message));
  if (job.stopped) return;
  job.preparing = false;
  const lines = [...base, `out=${out}`];
  for (const side of ['home', 'away']) {
    const t = j[side];
    if (t.suspended_games) for (const [p, n] of t.suspended_games) lines.push(`suspend=${side};${p};${n}`);
    else for (const p of t.suspended) lines.push(`suspend=${side};${p}`);
    if (t.injured_games) for (const [p, n] of t.injured_games) lines.push(`injured=${side};${p};${n}`);
    else for (const p of t.injured || []) lines.push(`injured=${side};${p}`);
    if (legs.length === 2) for (const p of t.hanging || []) lines.push(`pendurado=${side};${p}`);
  }
  if (legs.length === 2) lines.push('pernas=2');               // ida 28/12, volta 29/12 no mesmo save
  if (conf.healAll === false) lines.push('heal_all=0');      // default: the save's injuries end for the match
  if (legs[0].limit > 0) lines.push(`limite=${legs[0].limit}`);           // the rest of an interrupted match: ends at this minute
  for (const l of conf.jobExtra || []) lines.push(l);          // tests: ["test=1"]
  const proc = runGame(dir, user, lines, restoreScript(job.gameName), slot);
  job.proc = proc;
  proc.on('exit', code => {
    log('jogo', j.match, 'terminou com código', code);
    if (job.stopped || job.proc !== proc) return;
    const rep = path.join(out, 'report.txt');
    const save = findFile(user, 'liga-relatorio.sav');
    if (fs.existsSync(rep) && save && !job.reportRun && j.prints !== false) { const r = readKv(rep); startReport(job, j, dir, base, out, save, r.record, r.record2); }
    else {
      log('jogo', j.match, 'sem segunda abertura para os prints:', !fs.existsSync(rep) ? 'sem report.txt' : !save ? 'sem liga-relatorio.sav' : job.reportRun ? 'ja aberta' : 'prints desligados');
      job.exited = true;
    }
  });
  log('jogo', j.match, `${j.home.name} x ${j.away.name}`, 'aberto para os tecnicos em', dir);
}

// Second run: the match's save in single player, only the screens (result.txt is already sent).
function startReport(job, j, dir, base, out, save, record, record2) {
  const user = path.join(dir, 'report-user');
  fs.mkdirSync(user, { recursive: true });
  fs.copyFileSync(save, path.join(user, 'liga-relatorio.sav'));
  log('jogo', j.match, 'abrindo o jogo de novo para os prints (registro', record + (record2 ? ', volta ' + record2 : ', sem a volta') + ')');
  const proc = runGame(dir, user, [...base, `out=${out}`, 'report=1', `record=${record}`, ...(record2 ? [`record2=${record2}`] : [])], loadScript());
  job.proc = proc;
  job.reportRun = true;
  proc.on('exit', code => { log('jogo', j.match, 'prints: terminou com código', code, fs.existsSync(path.join(out, 'done.txt')) ? '(relatorio completo)' : '(SEM done.txt: o jogo fechou no meio dos prints)'); if (!job.stopped && job.proc === proc) job.exited = true; });
}

function stopJob(job, why) {
  if (!job || job.stopped) return;
  log('jogo', job.match, 'encerrado:', why);
  job.stopped = true;
  const files = fs.existsSync(job.out) ? fs.readdirSync(job.out).filter(f => /\.png$/.test(f)) : [];
  const unsent = files.filter(f => !job.sent.has(f));
  log('jogo', job.match, `prints: ${files.length} tirados, ${files.length - unsent.length} enviados` + (unsent.length ? ` (nao enviados: ${unsent.join(', ')})` : ''),
      '| resultados enviados:', job.legs.map(l => l.match + '=' + (l.resultSent ? 'sim' : 'nao')).join(' '));
  keepGameLog(job);
  // the match's folder (copies of the season's save, ~900 MB) goes once the game has closed: only the logs stay
  setTimeout(() => removeDir(job.dir), 15000);
  try { if (job.proc && !job.exited) job.proc.kill(); } catch (_) { /* gone */ }
  running.delete(job.key);
}

// The host closed in the middle of the match (the game crashed, or the mediator itself did and took it along): what was
// played is kept on the site (the last live picture: score, goals, cards, stats) and the match opens again with only the
// minutes left (api/retomar.php). True when the game in this folder kicked off and wrote no result.
function midMatch(out) {
  try {
    const st = readKv(path.join(out, 'status.txt'));
    if (st.started !== '1') return false;
    return !fs.readdirSync(out).some(f => /^result.*\.txt$/.test(f) || f === 'retomado.txt');
  } catch (_) { return false; }
}
async function salvage(match, out, why) {
  try { fs.writeFileSync(path.join(out, 'retomado.txt'), why + '\n'); } catch (_) {}
  try {
    const r = await api('retomar.php', { method: 'POST', body: JSON.stringify({ m: +match, why }), headers: { 'Content-Type': 'application/json' } });
    log('jogo', match, 'o host caiu no meio da partida:', r.msg);
  } catch (e) { log('jogo', match, 'o host caiu no meio da partida; nao deu para continuar do minuto em que parou:', e.message); }
}

function resultJson(r, match) {
  const events = [], injured = {};
  for (const [k, v] of r.lines) {
    if (k === 'event') {
      const [side, type, minute, player] = v.split(';');
      events.push({ side, type, minute: minute ? +minute : null, player, info: '' });
    } else if (k === 'injury') {
      const [side, player, days] = v.split(';');
      injured[side + ';' + player] = +days;
    }
  }
  for (const [key, days] of Object.entries(injured)) {
    const [side, player] = key.split(';');
    const info = days > 0 ? `${days} dias fora` : '';
    const e = events.find(x => x.type === 'injury' && x.side === side && x.player === player);
    if (e) e.info = info; else events.push({ side, type: 'injury', minute: null, player, info });
  }
  const ratings = r.lines.filter(([k]) => k === 'rating').map(([, v]) => { const [side, player, n] = v.split(';'); return { side, player, rating: +n }; });
  const drops = r.lines.filter(([k]) => k === 'drop').map(([, v]) => {
    const [side, who, minute, back] = v.split(';');
    return { side, who, minute: +minute, back_s: +back };
  });
  const out = { m: match, hg: +r.hg, ag: +r.ag, events, report: { ratings, drops, source: 'mediador' } };
  if (+r.interrupted > 0) out.interrupted = +r.interrupted;
  if (+r.limit > 0) out.report.limit = +r.limit;
  if (r.hp !== undefined) { out.hp = +r.hp; out.ap = +r.ap; }
  return out;
}

// stats.txt (liga_host.c write_stats): the team blocks, every player who played and the commentary.
const TEAM_KEYS = ['shots', 'on_target', 'off_target', 'corners', 'free_kicks', 'throw_ins', 'fouls', 'offsides', 'yellow', 'red',
  'pass_pct', 'tackle_pct', 'header_pct', 'possession'];
const PLAYER_KEYS = ['slot', 'shirt', 'name', 'captain', 'rating', 'goals', 'assists', 'shots', 'on_target', 'passes', 'passes_completed',
  'key_passes', 'tackles', 'tackles_won', 'key_tackles', 'headers', 'headers_won', 'key_headers', 'interceptions', 'runs', 'fouls',
  'fouled', 'offsides', 'condition', 'yellow', 'red', 'sub_on', 'sub_off', 'injury_min', 'red_min'];
function statsJson(file) {
  const teams = {}, players = [], lines = [];
  for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const i = raw.indexOf('=');
    if (i < 0) continue;
    const k = raw.slice(0, i), v = raw.slice(i + 1);
    if (k === 'team') {
      const f = v.split(';'), t = {};
      TEAM_KEYS.forEach((key, n) => { t[key] = +f[n + 1]; });
      teams[f[0]] = t;
    } else if (k === 'player') {
      const f = v.split(';');
      // the name may hold no ';' but keep it safe: the 30 numbers after the side are fixed, the name is field 3
      const extra = f.length - 31;
      const name = f.slice(3, 4 + extra).join(';');
      const vals = [...f.slice(1, 3), name, ...f.slice(4 + extra)];
      const p = { side: f[0] };
      PLAYER_KEYS.forEach((key, n) => { p[key] = key === 'name' ? vals[n] : +vals[n]; });
      players.push(p);
    } else if (k === 'line') {
      const a = v.indexOf(';'), b = v.indexOf(';', a + 1);
      lines.push([+v.slice(0, a), +v.slice(a + 1, b), v.slice(b + 1).trim()]);
    } else if (k === 'linet') {
      // the live file: minute;id;ms;text, ms = when the line appeared in the host's game (ms since the first line)
      const a = v.indexOf(';'), b = v.indexOf(';', a + 1), c = v.indexOf(';', b + 1);
      lines.push([+v.slice(0, a), +v.slice(a + 1, b), v.slice(c + 1).trim(), +v.slice(b + 1, c)]);
    }
  }
  return { m: 0, teams, players, lines };
}

const LABELS = {
  '01': 'Panorama Jogo', '02': 'Estatísticas Jogo', '03': 'Zonas de Ação', '04': 'Relatório Jogo', '05': 'Dados {home}',
  '06': 'Classificações Jogadores', '07': 'Dados {away}', '08': 'Tática {home} (início do jogo)', '09': 'Tática {away} (início do jogo)',
};

async function pump(job) {
  if (!job || job.stopped || job.preparing) return;
  const out = job.out;
  const status = fs.existsSync(path.join(out, 'status.txt')) ? readKv(path.join(out, 'status.txt')) : null;
  if (status && status.msg && status.msg !== job.lastMsg) { job.lastMsg = status.msg; log('jogo', job.match, '[jogo]', status.msg); }
  // Presence of each club, as the game sees it (desktop players over Radmin and browsers through the relay).
  if (status && Date.now() - job.lastPresence > 30000) {
    job.lastPresence = Date.now();
    job.presentCount = (status.present || '').split(',').filter(Boolean).length;
    for (const side of (status.present || '').split(',').filter(Boolean))
      await api('presence.php', { method: 'POST', body: form({ m: job.match, team: side }) }).catch(e => log(e.message));
  }
  // The match as the host sees it (started, minute, paused, who dropped), to the site at once on a change and every 30 s.
  // The site answers whether a coach asked to reschedule a paused match: then the host ends it at the current minute.
  if (status && !job.legs.every(l => l.resultSent)) {
    const drops = [];
    const dfile = path.join(out, 'desconexoes.txt');
    if (fs.existsSync(dfile))
      for (const ln of fs.readFileSync(dfile, 'utf8').split(/\r?\n/)) {
        const [k, v] = [ln.slice(0, ln.indexOf('=')), ln.slice(ln.indexOf('=') + 1)];
        const [side, who, n] = v.split(';');
        if (k === 'drop') drops.push({ side, who, minute: +n, back_s: -1 });
        else if (k === 'back') { const d = [...drops].reverse().find(x => x.side === side && x.back_s < 0); if (d) d.back_s = +n; }
      }
    job.curLeg = +status.leg || 1;
    const cur = job.legs[(+status.leg || 1) - 1] || job.legs[0];
    const live = { m: cur.match, slot: job.slot, addr: slotAddr(job.slot), started: status.started === '1', minute: +status.minute || 0, paused: status.paused === '1',
                   absent: (status.absent || '').split(',').filter(Boolean), drops };
    const key = JSON.stringify(live);
    if (key !== job.lastLive || Date.now() - (job.liveAt || 0) > 30000) {
      job.lastLive = key; job.liveAt = Date.now();
      const res = await api('live.php', { method: 'POST', body: key, headers: { 'Content-Type': 'application/json' } }).catch(e => { log(e.message); return null; });
      if (res && res.interrupt && job.interruptSent !== cur.match) {
        job.interruptSent = cur.match;
        fs.appendFileSync(path.join(out, 'cmd.txt'), 'interromper=1\n');
        log('jogo', job.match, 'remarcacao pedida: encerrando a partida no minuto em que parou');
      }
    }
  }
  await postLive(job);
  if (fs.existsSync(path.join(out, 'cancelado.txt')) && !job.resultSent) { stopJob(job, 'partida nao iniciada; host encerrado'); return; }
  for (const leg of job.legs) {
    const rfile = path.join(out, `result${leg.file}.txt`), sfile = path.join(out, `stats${leg.file}.txt`);
    if (!leg.resultSent && fs.existsSync(rfile)) {
      const body = JSON.stringify(resultJson(readKv(rfile), leg.match));
      await api('result.php', { method: 'POST', body, headers: { 'Content-Type': 'application/json' } });
      leg.resultSent = job.resultSent = true;
      leg.interrupted = JSON.parse(body).interrupted || 0;
      log('jogo', leg.match, 'resultado enviado', body.slice(0, 120));
    }
    if (leg.resultSent && !leg.statsSent && fs.existsSync(sfile)) {
      leg.statsSent = true;
      const s = statsJson(sfile);
      s.m = leg.match;
      s.offset = leg.offset || 0;                              // minutes played before this part (interrupted match)
      s.to = leg.interrupted ? s.offset + leg.interrupted : leg.limit > 0 ? s.offset + leg.limit : 90;   // a continuation runs to 90 + 3 of added time
      await api('stats.php', { method: 'POST', body: JSON.stringify(s), headers: { 'Content-Type': 'application/json' } })
        .then(() => log('jogo', leg.match, `estatisticas enviadas (${s.players.length} jogadores, ${s.lines.length} lances)`))
        .catch(e => log('jogo', leg.match, 'estatisticas:', e.message));
    }
  }
  for (const f of fs.readdirSync(out)) {
    if (job.sent.has(f)) continue;
    const full = path.join(out, f);
    const t = /^tatica_(mandante|visitante)(_2)?\.tct$/.exec(f);
    const v = /^var_(\d+)_(mandante|visitante|sem_partida)\.(tct|txt)$/.exec(f);
    if (v) {
      // VAR: the tactics in use when it was asked; "mandante" is the home club of the leg being played
      const leg = job.legs[(job.curLeg || 1) - 1] || job.legs[0];
      const fields = { m: leg.match, var: v[1], side: v[2] === 'visitante' ? 'away' : 'home' };
      if (v[2] === 'sem_partida') fields.nomatch = 1;
      await api('tactic.php', { method: 'POST', body: form(fields, v[2] === 'sem_partida' ? null : full) })
        .then(() => log('jogo', job.match, 'VAR', v[1] + ':', v[2] === 'sem_partida' ? 'partida nao estava em andamento' : 'tatica ' + v[2] + ' enviada'))
        .catch(e => log('jogo', job.match, 'VAR', v[1] + ':', e.message));
      job.sent.add(f);
    } else if (t) {
      const leg = job.legs[t[2] ? 1 : 0];
      if (!leg) { job.sent.add(f); continue; }
      await api('tactic.php', { method: 'POST', body: form({ m: leg.match, side: t[1] === 'mandante' ? 'home' : 'away' }, full) });
      job.sent.add(f);
    } else if (/\.png$/.test(f)) {
      const leg = f.startsWith('2_') ? job.legs[1] : job.legs[0];
      if (!leg) { job.sent.add(f); continue; }
      if (!leg.resultSent) continue;
      const name = leg.png ? f.slice(2) : f;
      let label = (LABELS[name.slice(0, 2)] || name).replace('{home}', leg.home.name).replace('{away}', leg.away.name);
      const off = leg.offset || 0;
      if (off || leg.interrupted) label = `Min ${off + 1}-${leg.interrupted ? off + leg.interrupted : 90} · ${label}`;
      try {
        await api('shot.php', { method: 'POST', body: form({ m: leg.match, label }, full, f) });
        job.sent.add(f);
        log('jogo', leg.match, 'print enviado:', label);
      } catch (e) {
        // one print the site refuses does not hold the others (nor the end of the job): 3 tries, then it is left out
        job.shotFails = job.shotFails || {};
        job.shotFails[f] = (job.shotFails[f] || 0) + 1;
        log('jogo', leg.match, `print ${f} recusado (${job.shotFails[f]}/3):`, e.message);
        if (job.shotFails[f] >= 3) job.sent.add(f);
      }
    }
  }
  if (fs.existsSync(path.join(out, 'done.txt')) && job.resultSent) {
    const pngs = fs.readdirSync(out).filter(f => /\.png$/.test(f));
    if (pngs.every(f => job.sent.has(f))) stopJob(job, 'relatório completo');
  }
}

// Squads of the season's save for the team pages (Painel → Temporadas → Atualizar elencos), when no match runs.
let rosterRun = null, rosterFailed = 0;
function startRoster(r) {
  const dir = path.join(conf.work, `elencos-${r.season}-${Date.now()}`);
  const user = path.join(dir, 'user'), out = path.join(dir, 'out');
  fs.mkdirSync(user, { recursive: true });
  fs.mkdirSync(out, { recursive: true });
  const save = seasonSave(r.save);
  fs.copyFileSync(save, path.join(user, path.basename(save)));
  log('elencos: lendo', r.teams.length, 'times do save', save);
  const lines = ['roster=1', `out=${out}`, ...r.teams.map(t => `team=${t.game_name}`)];
  const proc = runGame(dir, user, lines, loadScript());
  rosterRun = { proc, started: Date.now(), dir };
  const timer = setTimeout(() => { try { proc.kill(); } catch (_) {} }, 10 * 60e3);
  proc.on('exit', async code => {
    clearTimeout(timer);
    try {
      const file = path.join(out, 'roster.txt');
      if (!fs.existsSync(file)) throw new Error(`o jogo terminou (codigo ${code}) sem roster.txt`);
      const clubs = [];
      let cur = null;
      for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
        if (raw.startsWith('club=')) {
          const [site, game] = raw.slice(5).split(';');
          const t = r.teams.find(x => x.game_name === site);
          cur = t ? { team_id: t.id, game, players: [] } : null;
          if (cur) clubs.push(cur);
          if (!game) log('elencos: clube nao encontrado no save:', site);
        } else if (raw.startsWith('p=') && cur) {
          const v = raw.slice(2), i = v.lastIndexOf(';');
          cur.players.push([v.slice(0, i), v.slice(i + 1)]);
        }
      }
      const res = await api('roster.php', { method: 'POST', body: JSON.stringify({ season: r.season, clubs: clubs.filter(c => c.game) }),
        headers: { 'Content-Type': 'application/json' } });
      log('elencos enviados:', res.clubs, 'times');
    } catch (e) {
      log('elencos: erro:', e.message, '(tento de novo em 10 min)');
      rosterFailed = Date.now();
      await api('roster.php', { method: 'POST', body: JSON.stringify({ season: r.season, error: e.message }),
        headers: { 'Content-Type': 'application/json' } }).catch(() => {});
    }
    rosterRun = null;
    setTimeout(() => removeDir(dir), 15000);   // the squads run's folder (a copy of the save)
  });
}

// The live match screen of the site: aovivo.txt (liga_host.c, every 0.6 s while the match runs) as JSON to aovivo.php.
// Sent from its own fast loop (every 2 s), not only from the 20 s tick, so the spectators follow the match as it goes.
async function postLive(job) {
  if (!job || job.stopped || job.preparing || !job.out || job.livePosting) return;
  const afile = path.join(job.out, 'aovivo.txt');
  let mt;
  try { mt = fs.statSync(afile).mtimeMs; } catch { return; }   // o host troca o arquivo a cada 0,6 s: pode sumir entre uma olhada e outra
  if (mt === job.aovivoAt) return;
  job.aovivoAt = mt;
  job.livePosting = true;
  try {
    const s = statsJson(afile), kv = readKv(afile);
    const leg = job.legs[(+kv.leg || 1) - 1] || job.legs[0];
    const [hg, ag] = (kv.score || '0;0').split(';').map(Number);
    const events = fs.readFileSync(afile, 'utf8').split(/\r?\n/).filter(l => l.startsWith('event=')).map(l => {
      const f = l.slice(6).split(';');
      return { side: f[0], type: f[1], minute: +f[2], player: f.slice(3).join(';') };
    });
    const colours = {};
    for (const [k, v] of kv.lines) if (k === 'colours') { const [sd, fg, bg] = v.split(';'); colours[sd] = { fg: '#' + fg, bg: '#' + bg }; }
    const body = JSON.stringify({ m: leg.match, minute: +kv.minute || 0, over: kv.over === '1', hg, ag, offset: leg.offset || 0,
                                  events, colours, teams: s.teams, players: s.players, lines: s.lines });
    await api('aovivo.php', { method: 'POST', body, headers: { 'Content-Type': 'application/json' } });
  } catch (e) { log('ao vivo:', e.message); }
  job.livePosting = false;
}
// the host writes aovivo.txt a few times a second while the match runs: it goes to the site as soon as it changes
setInterval(() => { for (const job of running.values()) postLive(job).catch(e => { job.livePosting = false; log('ao vivo:', e.message); }); }, 250);

// Um erro solto nunca pode derrubar o mediador: ele cair fecha os jogos que estão rodando.
process.on('uncaughtException', e => log('erro (seguindo):', e && e.stack || e));
process.on('unhandledRejection', e => log('erro (seguindo):', e && e.stack || e));

async function tick() {
  try {
    for (const job of [...running.values()]) {
      if (job.preparing) continue;
      try {
        await pump(job);
        if (job.exited && !job.stopped) await pump(job);          // what the game wrote before it ended
      } catch (e) { log('jogo', job.match, 'erro ao mandar ao site:', e.message); }
    }
    const { jobs, roster, router } = await api('jobs.php?v=' + VERSION + (routerOn ? '&router=1' : '') + (rosterFailed ? '&roster_wait=1' : ''));
    await routerWanted(!!router);
    cleanOld();
    // The site gave up on a match (WO, rescheduled, approved), or it is far past its time, or the game ended.
    for (const job of [...running.values()]) {
      if (job.stopped) continue;
      const still = jobs.find(x => (x.key || 'm-' + x.match) === job.key);
      // cancelled on the site while the save is being prepared: the preparation stops and the host never opens
      if (job.preparing) { if (!still) stopJob(job, 'cancelado no site enquanto o save era preparado'); continue; }
      const tooLong = Date.now() - job.started > (conf.maxHours || 4) * 3600e3;
      // Amistoso ou jogo aberto pelo admin: 1 h desde o inicio para jogar e terminar; com o resultado ja enviado, mais
      // 15 min para a segunda abertura do jogo tirar e mandar os prints.
      const hard = job.info && job.info.hard_end_ts ? job.info.hard_end_ts + (job.resultSent ? 900 : 0) : 0;
      const over = hard && Date.now() / 1000 > hard;
      // The hour is up with a result already sent (a friendly's leg 1): the host is asked to end, so it still takes the
      // prints of what was played (a second opening of the game), within the 15 min above.
      if (job.info && job.info.hard_end_ts && job.resultSent && !job.endAsked && Date.now() / 1000 > job.info.hard_end_ts && !job.reportRun) {
        job.endAsked = true;
        fs.appendFileSync(path.join(job.out, 'cmd.txt'), 'interromper=1\n');
        log('jogo', job.match, 'passou 1 h: encerrando o jogo e tirando os prints do que foi jogado');
      }
      if (job.exited && !job.resultSent && still && !job.salvaged && midMatch(job.out)) {
        job.salvaged = true;
        job.aovivoAt = 0;
        await postLive(job).catch(() => {});                      // the last minutes on the site first
        await salvage(job.match, job.out, 'o jogo fechou no meio da partida');
      }
      if ((!still && !job.resultSent) || tooLong || over || job.exited)
        stopJob(job, over ? 'passou 1 h do inicio (amistoso ou aberto pelo admin)' : !still ? 'o jogo saiu da sala no site (WO, remarcado, ou 1 h sem a partida comecar)' : tooLong ? 'tempo esgotado' : 'o jogo fechou');
      else if (still) {
        job.info = { ...job.info, interrupt: still.interrupt, home: still.home, away: still.away };   // radmin IPs registered meanwhile
        // VAR asked on the site: the host saves the tactics both clubs are using now
        job.varAsked = job.varAsked || new Set();
        const ask = (still.var || []).filter(id => !job.varAsked.has(id));
        if (ask.length) {
          fs.appendFileSync(path.join(job.out, 'cmd.txt'), ask.map(id => `var=${id}\n`).join(''));
          ask.forEach(id => job.varAsked.add(id));
          log('jogo', job.match, 'VAR pedido no site:', ask.join(', '), '- salvando as taticas em uso');
        }
      }
    }
    if (rosterRun) return;
    const slots = conf.slots || 3;
    for (const j of jobs) {
      if (running.has(j.key || 'm-' + j.match)) continue;
      const used = new Set([...running.values()].map(x => x.slot));
      let slot = 1;
      while (used.has(slot)) slot++;
      if (slot > slots) { log('jogo', j.match, `esperando vaga: ${slots} jogos ja abertos`); break; }
      startJob(j, slot).catch(e => log('jogo', j.match, 'erro:', e.message));
    }
    if (!jobs.length && !running.size && roster && roster.teams && roster.teams.length && Date.now() - rosterFailed > 10 * 60e3) startRoster(roster);
  } catch (e) {
    log('erro:', e.message);
  }
}

log('mediador da liga (versao ' + VERSION + '): site', SITE, 'jogo', conf.exe);
// At start: the last matches' folders (files the game wrote, and its log) next to the mediator's log, to see afterwards
// what happened in a match that ended before this version.
try {
  const dirs = fs.readdirSync(conf.work).filter(d => /^jogo-\d+-\d+$/.test(d))
    .sort((a, b) => +b.split('-')[2] - +a.split('-')[2]).slice(0, 3);
  for (const d of dirs) {
    const dir = path.join(conf.work, d), out = path.join(dir, 'out');
    const files = fs.existsSync(out) ? fs.readdirSync(out) : [];
    log('pasta anterior', d, new Date(+d.split('-')[2]).toISOString(), 'arquivos:', files.join(', '));
    for (const k of ['report.txt', 'status.txt']) if (files.includes(k)) log('  ', k + ':', fs.readFileSync(path.join(out, k), 'utf8').replace(/\r?\n/g, ' | '));
    keepGameLog({ dir, match: d.split('-')[1] });
  }
} catch (e) { log('pastas anteriores:', e.message); }
// A match that was being played when the mediator went down (it crashed, or the VPS restarted): the newest folder of
// each match, if it kicked off and has no result, continues from the minute it stopped.
async function salvageOrphans() {
  try {
    const newest = {};
    for (const d of fs.readdirSync(conf.work)) {
      const m = /^jogo-(\d+)-(\d+)$/.exec(d);
      if (!m || Date.now() - +m[2] > 6 * 3600e3) continue;
      if (!newest[m[1]] || +m[2] > newest[m[1]].t) newest[m[1]] = { t: +m[2], out: path.join(conf.work, d, 'out') };
    }
    for (const [match, f] of Object.entries(newest)) if (midMatch(f.out)) await salvage(match, f.out, 'o mediador caiu no meio da partida');
  } catch (e) { log('jogos interrompidos:', e.message); }
}
salvageOrphans().finally(() => { setInterval(tick, 20000); tick(); });
process.on('SIGINT', () => { for (const job of [...running.values()]) stopJob(job, 'mediador fechado'); if (rosterRun) try { rosterRun.proc.kill(); } catch (_) {} process.exit(0); });
