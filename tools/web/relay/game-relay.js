#!/usr/bin/env node
// The meeting point of the web build's network games (docs/research/2026-11-08-web-gs-mvp.md, "Network").
//
// A browser cannot accept TCP connections, so the game's LAN network game meets here. Each browser has a network
// address of its own in 10.66.0.0/16 (its "code", chosen and shown by the page). The game's socket layer
// (src/recomp_rt/web/net_web.c and Module.webNet in index.html) uses three kinds of WebSocket, all on /net:
//
//   /net?l=<code>:<port>                 the host's game listens: registers code:port. Text frames to the host:
//                                        "in <id> <joiner code>" for each joiner. Closed with 4409 when another
//                                        browser holds code:port.
//   /net?c=<code>:<port>&from=<code>     a joiner's game connects to code:port. The relay sends the text frame "ok"
//                                        when the host's game accepted it; closes with 4404 when no game listens
//                                        there, 4504 when the host does not accept within 20 s.
//   /net?a=<id>                          the host's game accepts joiner <id>.
//
// After "ok" every binary frame of one side goes to the other unchanged (pieces of the game's TCP stream). Either
// side closing closes the other. Bytes of the joiner that come before the accept wait here.
//
// No dependencies (Node 18+). Apache forwards wss://<site>/cm0102/net to it (tools/web/apache/httpd-cm0102.conf);
// it listens on 127.0.0.1 only.
//
// Bridge to a real game (the league's mediator): with --bridge 10.66.0.1=26.10.20.30 a browser that joins
// 10.66.0.1:<port> is connected over real TCP to 26.10.20.30:<port>, for example the native game hosting on the
// VPS, where the players of the desktop game join through Radmin VPN. Browsers and desktops then meet in the same
// game. The native host does not listen on 127.0.0.1 (docs/research/2026-10-27-network-code-reading.md, section 3),
// so the target is one of the VPS's own adapter addresses. Several bridges: repeat --bridge.
//
//   node game-relay.js [--port 8090] [--host 127.0.0.1] [--max 400] [--bridge CODE=IP[:PORT]]...
'use strict';
const http = require('http');
const net = require('net');
const crypto = require('crypto');

const args = process.argv.slice(2);
const opt = (name, def) => { const i = args.indexOf(name); return i >= 0 && i + 1 < args.length ? args[i + 1] : def; };
const PORT = +opt('--port', process.env.CM0102_NET_PORT || 8090);
const HOST = opt('--host', process.env.CM0102_NET_HOST || '127.0.0.1');
const MAX = +opt('--max', 400);
const MAX_FRAME = 1 << 20;
const MAX_WAITING = 8 << 20;        // bytes of a joiner that wait for the accept
const CODE = /^10\.66\.\d{1,3}\.\d{1,3}$/;
const log = (...a) => console.log(new Date().toISOString(), ...a);
const bridges = new Map();          // code -> { ip, port|null }
args.forEach((a, i) => {
  if (a !== '--bridge' || i + 1 >= args.length) return;
  const m = /^(10\.66\.\d{1,3}\.\d{1,3})=([\d.]+)(?::(\d+))?$/.exec(args[i + 1]);
  if (!m) { console.error('bad --bridge ' + args[i + 1] + ' (want 10.66.x.y=IP[:PORT])'); process.exit(2); }
  bridges.set(m[1], { ip: m[2], port: m[3] ? +m[3] : null });
});
(process.env.CM0102_NET_BRIDGE || '').split(/[,\s]+/).filter(Boolean).forEach(b => {
  const [code, to] = b.split('=');
  const [ip, port] = (to || '').split(':');
  if (code && ip) bridges.set(code, { ip, port: port ? +port : null });
});

// The league's mediator runs matches side by side: slot N listens on port 6667 + 10 (N - 1). A bridge of 10.66.0.1
// with no port also bridges 10.66.0.2..4 to the same address on those ports, unless they are given.
for (const [code, b] of [...bridges]) {
  if (code !== '10.66.0.1' || b.port) continue;
  for (let n = 2; n <= 4; n++) if (!bridges.has('10.66.0.' + n)) bridges.set('10.66.0.' + n, { ip: b.ip, port: 6667 + (n - 1) * 10 });
}

function frame(op, payload) {       // server to client: not masked
  const n = payload.length;
  const head = n < 126 ? Buffer.from([0x80 | op, n])
    : n < 65536 ? Buffer.from([0x80 | op, 126, n >> 8, n & 255])
    : (() => { const b = Buffer.alloc(10); b[0] = 0x80 | op; b[1] = 127; b.writeBigUInt64BE(BigInt(n), 2); return b; })();
  return Buffer.concat([head, payload]);
}
function closeFrame(code, reason) {
  const r = Buffer.from(String(reason || '').slice(0, 100));
  const b = Buffer.alloc(2 + r.length); b.writeUInt16BE(code, 0); r.copy(b, 2);
  return frame(8, b);
}

// One WebSocket connection: .send(buf), .text(str), .close(code, why), .onData(buf), .onClose().
class Ws {
  constructor(sock) {
    this.sock = sock; this.done = false; this.onData = () => {}; this.onClose = () => {};
    let buf = Buffer.alloc(0), parts = [];
    this.heard = Date.now();
    sock.setNoDelay(true);
    sock.on('data', d => {
      this.heard = Date.now();
      buf = buf.length ? Buffer.concat([buf, d]) : d;
      for (;;) {
        if (buf.length < 2) return;
        const fin = buf[0] & 0x80, op = buf[0] & 15, masked = buf[1] & 0x80;
        let n = buf[1] & 127, at = 2;
        if (n === 126) { if (buf.length < 4) return; n = buf.readUInt16BE(2); at = 4; }
        else if (n === 127) { if (buf.length < 10) return; n = Number(buf.readBigUInt64BE(2)); at = 10; }
        if (!masked || n > MAX_FRAME) { this.close(1002, 'bad frame'); return; }
        if (buf.length < at + 4 + n) return;
        const mask = buf.subarray(at, at + 4), p = Buffer.from(buf.subarray(at + 4, at + 4 + n));
        for (let k = 0; k < n; k++) p[k] ^= mask[k & 3];
        buf = buf.subarray(at + 4 + n);
        if (op === 8) { this.close(1000, 'bye'); return; }
        if (op === 9) { this.raw(frame(10, p)); continue; }
        if (op === 10) continue;
        parts.push(p);
        if (!fin) continue;
        const data = Buffer.concat(parts); parts = [];
        this.onData(data);
      }
    });
    const gone = () => { if (this.done) return; this.done = true; clearInterval(this.ping); this.onClose(); };
    sock.on('error', gone);
    sock.on('close', gone);
    // Pings keep proxies (Apache's mod_proxy_wstunnel) from closing a quiet connection. Browsers answer them by
    // themselves: a peer that sent nothing (pong included) for 45 s has lost its line, so the connection is closed and
    // the game on the other side sees the player leave at once (the league host then pauses the match).
    this.ping = setInterval(() => {
      if (Date.now() - this.heard > 45000) { this.close(4408, 'no answer'); return; }
      this.raw(frame(9, Buffer.alloc(0)));
    }, 15000);
  }
  raw(b) { if (!this.done) try { this.sock.write(b); } catch (_) { /* gone */ } }
  send(data) { for (let o = 0; o < data.length; o += MAX_FRAME) this.raw(frame(2, data.subarray(o, o + MAX_FRAME))); }
  text(s) { this.raw(frame(1, Buffer.from(s))); }
  close(code, why) {
    if (this.done) return;
    try { this.sock.end(closeFrame(code, why)); } catch (_) { /* gone */ }
    setTimeout(() => this.sock.destroy(), 1000);
    this.done = true; clearInterval(this.ping); this.onClose();
  }
}

const listeners = new Map();        // "code:port" -> Ws of the host's listen
const joins = new Map();            // id -> { joiner: Ws, waiting: [Buffer], bytes, host: Ws|null, timer }
const pairs = new Map();            // id -> byte counters of a joined pair (GET /stats)
let nextId = 1, open = 0;

function pipe(a, b, id) {
  let ab = 0, ba = 0;
  pairs.set(id, { ab: () => ab, ba: () => ba });
  a.onData = d => { ab += d.length; b.send(d); };
  b.onData = d => { ba += d.length; a.send(d); };
  const end = () => pairs.delete(id) && log('closed', id, 'joiner->host', ab, 'bytes, host->joiner', ba, 'bytes');
  a.onClose = () => { if (!b.done) end(); b.close(1000, 'peer closed'); };
  b.onClose = () => { if (!a.done) end(); a.close(1000, 'peer closed'); };
}

function onListen(ws, target) {
  if (listeners.has(target)) return ws.close(4409, 'address in use');
  listeners.set(target, ws);
  log('listen', target);
  ws.onClose = () => { if (listeners.get(target) === ws) listeners.delete(target); log('unlisten', target); };
}

// A joiner of a bridged address: one real TCP connection to the game behind it.
function onBridge(ws, target, from, b) {
  const port = b.port || +target.split(':')[1];
  const id = nextId++;
  const tcp = net.connect({ host: b.ip, port });
  const waiting = [];
  let up = false, ab = 0, ba = 0;
  tcp.setNoDelay(true);
  ws.onData = d => { ab += d.length; if (up) tcp.write(d); else waiting.push(d); };
  tcp.on('connect', () => {
    up = true;
    for (const d of waiting) tcp.write(d);
    waiting.length = 0;
    ws.text('ok');
    pairs.set(id, { ab: () => ab, ba: () => ba });
    log('bridge', id, target, '->', b.ip + ':' + port, 'from', from);
  });
  tcp.on('data', d => { ba += d.length; ws.send(d); });
  const end = why => {
    if (pairs.delete(id)) log('closed', id, 'joiner->host', ab, 'bytes, host->joiner', ba, 'bytes', why || '');
    if (!ws.done) ws.close(up ? 1000 : 4404, up ? 'peer closed' : 'no game at ' + target);
    tcp.destroy();
  };
  tcp.setTimeout(20000, () => { if (!up) end('timeout'); });
  tcp.on('timeout', () => {});
  tcp.on('error', e => end(e.code));
  tcp.on('close', () => end());
  ws.onClose = () => { tcp.destroy(); if (pairs.delete(id)) log('closed', id, 'joiner->host', ab, 'bytes, host->joiner', ba, 'bytes'); };
}

function onConnect(ws, target, from) {
  const b = bridges.get(target.split(':')[0]);
  if (b) return onBridge(ws, target, from, b);
  const host = listeners.get(target);
  if (!host) { log('connect', target, 'from', from, ': no game'); return ws.close(4404, 'no game at ' + target); }
  const id = nextId++;
  const j = { joiner: ws, waiting: [], bytes: 0, host: null };
  joins.set(id, j);
  ws.onData = d => {
    j.bytes += d.length;
    if (j.bytes > MAX_WAITING) return ws.close(4413, 'too much before accept');
    j.waiting.push(d);
  };
  ws.onClose = () => joins.delete(id);
  j.timer = setTimeout(() => { if (joins.get(id) === j) { joins.delete(id); ws.close(4504, 'host did not accept'); } }, 20000);
  host.text(`in ${id} ${from}`);
  log('connect', target, 'from', from, 'id', id);
}

function onAccept(ws, id) {
  const j = joins.get(id);
  if (!j) return ws.close(4404, 'no such joiner');
  joins.delete(id);
  clearTimeout(j.timer);
  for (const d of j.waiting) ws.send(d);
  pipe(j.joiner, ws, id);
  j.joiner.text('ok');
  log('accept', id);
}

const server = http.createServer((req, res) => {
  res.writeHead(200, { 'Content-Type': 'text/plain' });
  res.end(`cm0102 game relay: ${listeners.size} games, ${joins.size} joining, ${open} connections\n` +
          (req.url === '/stats' ? [...pairs].map(([id, p]) => `${id}: joiner->host ${p.ab()} host->joiner ${p.ba()}\n`).join('') : ''));
});

server.on('upgrade', (req, sock) => {
  const url = new URL(req.url, 'http://x');
  const key = req.headers['sec-websocket-key'];
  if (!/\/net$/.test(url.pathname) || !key || String(req.headers.upgrade).toLowerCase() !== 'websocket') {
    sock.destroy(); return;
  }
  const accept = crypto.createHash('sha1').update(key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
  sock.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n' +
             `Sec-WebSocket-Accept: ${accept}\r\n\r\n`);
  const ws = new Ws(sock);
  open++;
  sock.on('close', () => open--);
  if (open > MAX) return ws.close(4429, 'busy');
  const q = url.searchParams;
  const target = q.get('l') || q.get('c') || '';
  const [code, port] = target.split(':');
  const goodTarget = CODE.test(code || '') && +port > 0 && +port < 65536;
  if (q.has('l')) return goodTarget ? onListen(ws, target) : ws.close(4400, 'bad address');
  if (q.has('c')) {
    const from = q.get('from') || '';
    return goodTarget && CODE.test(from) ? onConnect(ws, target, from) : ws.close(4400, 'bad address');
  }
  if (q.has('a')) return onAccept(ws, +q.get('a'));
  ws.close(4400, 'bad request');
});

server.listen(PORT, HOST, () => {
  log(`game-relay: ws://${HOST}:${PORT}/net`);
  for (const [code, b] of bridges) log(`bridge: ${code} -> ${b.ip}${b.port ? ':' + b.port : ''}`);
});
