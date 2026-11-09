#!/usr/bin/env node
// The league mediator's sidecar (docs/research/2026-11-09-liga-*.md, src/recomp_rt/win/liga_host.c).
//
// Runs on the league's VPS next to the mediator build of the game ("CM0102 GS Mediador.exe", -DRECOMP_LIGA=ON).
// Every 20 s it asks the league site for scheduled matches whose room is open (liga/api/jobs.php). For one match at a
// time (the game's network port 6667 is one per computer) it:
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

const CONF_FILE = process.argv[2] || path.join(__dirname, 'mediador.json');
const conf = JSON.parse(fs.readFileSync(CONF_FILE, 'utf8'));
const SITE = conf.site.replace(/\/?$/, '/');
const log = (...a) => console.log(new Date().toISOString(), ...a);

// The host's click path (verified on the pure GS build, 800x600; docs/research/2026-11-09-liga-network-host.md, 4):
// first start of a fresh user folder (Game Settings), Network Play, Restore, game name, the save's row, Ok,
// then on Manager Status the host takes ABC (first row) and answers Yes.
function restoreScript(gameName) {
  return [
    '1000 click 400 300', 'wait setup',
    '1000 click 612 389', 'wait screen:0x823950', '3200 click 522 272', '4000 click 662 524', 'wait setup',
    '1000 click 277 389', '4000 click 277 242', `6500 type ${gameName}`, '8500 click 705 572', '10000 click 705 572',
    '13000 click 445 257', '15000 click 705 573', 'wait screen:0x81ff10 1800000',
    `2000 click ${conf.hostRow ? conf.hostRow.join(' ') : '150 188'}`, 'wait screen:0x823420', '1500 click 705 572',
  ].join('; ');
}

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

let job = null;   // { match, dir, out, proc, sent: Set, resultSent, started, info }

async function startJob(j) {
  const dir = path.join(conf.work, `jogo-${j.match}-${Date.now()}`);
  const user = path.join(dir, 'user'), out = path.join(dir, 'out');
  fs.mkdirSync(user, { recursive: true });
  fs.mkdirSync(out, { recursive: true });
  fs.copyFileSync(conf.save, path.join(user, path.basename(conf.save)));
  const lines = [`home=${j.home.game_name}`, `away=${j.away.game_name}`, `date=${j.game_date || '28/12/2002'}`, `out=${out}`];
  for (const p of j.home.suspended) lines.push(`suspend=home;${p}`);
  for (const p of j.away.suspended) lines.push(`suspend=away;${p}`);
  for (const l of conf.jobExtra || []) lines.push(l);          // tests: ["test=1"]
  const jobFile = path.join(dir, 'job.txt');
  fs.writeFileSync(jobFile, lines.join('\n') + '\n', 'utf8');
  const env = { ...process.env, RECOMP_USER_DIR: user, CM0102_LIGA_JOB: jobFile, RECOMP_SCRIPT: restoreScript(conf.gameName || 'LigaWML'),
                RECOMP_NO_BOX: '1' };
  const args = conf.args || [];
  const logFile = fs.openSync(path.join(dir, 'jogo.log'), 'a');
  const proc = spawn(conf.exe, args, { cwd: conf.game, env, stdio: ['ignore', logFile, logFile], windowsHide: false });
  job = { match: j.match, dir, out, proc, sent: new Set(), resultSent: false, info: j, started: Date.now(), lastPresence: 0 };
  proc.on('exit', code => { log('jogo', j.match, 'terminou com código', code); if (job && job.proc === proc) job.exited = true; });
  log('jogo', j.match, `${j.home.name} x ${j.away.name}`, 'iniciado em', dir);
}

function stopJob(why) {
  if (!job) return;
  log('jogo', job.match, 'encerrado:', why);
  try { if (!job.exited) job.proc.kill(); } catch (_) { /* gone */ }
  job = null;
}

function resultJson(r) {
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
  const out = { m: job.match, hg: +r.hg, ag: +r.ag, events, report: { ratings, source: 'mediador' } };
  if (r.hp !== undefined) { out.hp = +r.hp; out.ap = +r.ap; }
  return out;
}

const LABELS = {
  '01': 'Panorama Jogo', '02': 'Estatísticas Jogo', '03': 'Zonas de Ação', '04': 'Relatório Jogo', '05': 'Dados {home}',
  '06': 'Classificações Jogadores', '07': 'Dados {away}', '08': 'Tática {home}', '09': 'Tática {away}',
};

async function pump() {
  if (!job) return;
  const out = job.out;
  const status = fs.existsSync(path.join(out, 'status.txt')) ? readKv(path.join(out, 'status.txt')) : null;
  if (status && status.msg && status.msg !== job.lastMsg) { job.lastMsg = status.msg; log('jogo', job.match, '[jogo]', status.msg); }
  // Presence of each club, as the game sees it (desktop players over Radmin and browsers through the relay).
  if (status && Date.now() - job.lastPresence > 30000) {
    job.lastPresence = Date.now();
    for (const side of (status.present || '').split(',').filter(Boolean))
      await api('presence.php', { method: 'POST', body: form({ m: job.match, team: side }) }).catch(e => log(e.message));
  }
  if (!job.resultSent && fs.existsSync(path.join(out, 'result.txt'))) {
    const body = JSON.stringify(resultJson(readKv(path.join(out, 'result.txt'))));
    await api('result.php', { method: 'POST', body, headers: { 'Content-Type': 'application/json' } });
    job.resultSent = true;
    log('jogo', job.match, 'resultado enviado', body.slice(0, 120));
  }
  for (const f of fs.readdirSync(out)) {
    if (job.sent.has(f)) continue;
    const full = path.join(out, f);
    if (/^tatica_(mandante|visitante)\.tct$/.test(f)) {
      await api('tactic.php', { method: 'POST', body: form({ m: job.match, side: f.includes('mandante') ? 'home' : 'away' }, full) });
      job.sent.add(f);
    } else if (/\.png$/.test(f) && job.resultSent) {
      const label = (LABELS[f.slice(0, 2)] || f).replace('{home}', job.info.home.name).replace('{away}', job.info.away.name);
      await api('shot.php', { method: 'POST', body: form({ m: job.match, label }, full, f) });
      job.sent.add(f);
      log('jogo', job.match, 'print enviado:', label);
    }
  }
  if (fs.existsSync(path.join(out, 'done.txt')) && job.resultSent) {
    const pngs = fs.readdirSync(out).filter(f => /\.png$/.test(f));
    if (pngs.every(f => job.sent.has(f))) stopJob('relatório completo');
  }
}

async function tick() {
  try {
    if (job) {
      await pump();
      if (job && job.exited) await pump();                     // what the game wrote before it ended
      if (!job) return;
      // The site gave up on this match (WO, rescheduled, approved), or it is far past its time, or the game ended.
      const { jobs } = await api('jobs.php');
      const still = jobs.find(x => x.match === job.match);
      const tooLong = Date.now() - job.started > (conf.maxHours || 4) * 3600e3;
      if ((!still && !job.resultSent) || tooLong || job.exited) stopJob(!still ? 'o jogo saiu da sala no site' : tooLong ? 'tempo esgotado' : 'o jogo fechou');
      return;
    }
    const { jobs } = await api('jobs.php');
    if (jobs.length) await startJob(jobs[0]);
  } catch (e) {
    log('erro:', e.message);
  }
}

log('mediador da liga: site', SITE, 'jogo', conf.exe);
setInterval(tick, 20000);
tick();
process.on('SIGINT', () => { stopJob('mediador fechado'); process.exit(0); });
