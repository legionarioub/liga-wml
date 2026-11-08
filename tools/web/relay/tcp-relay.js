#!/usr/bin/env node
// The network tunnel of the web build (docs/research/2026-11-08-web-port-design.md, "Network").
//
// The browser cannot open TCP sockets. The web build's socket layer opens one WebSocket per TCP connection of
// the game instead:   wss://<site>/cm0102/net?to=<host>:<port>
// and this relay connects to <host>:<port> and passes the bytes both ways: each binary frame is a piece of the
// TCP stream (the game's own framing is inside it). When the connection to the target is up the relay sends the
// text frame "open"; when it fails it closes the WebSocket with 4502 and the reason. Either end closing closes
// the other.
//
// Apache (XAMPP) forwards /cm0102/net to it (tools/web/apache/httpd-cm0102.conf); it listens on 127.0.0.1 only.
// No dependencies (Node 18+), so it also packs into one Windows exe (node --experimental-sea-config, see the
// design doc) and runs as a service with NSSM or the Windows task scheduler.
//
//   node tcp-relay.js [--port 8090] [--allow host:port,host:port,...] [--max 200]
//
// --allow (or CM0102_NET_ALLOW) is the list of targets; "*" as host or port allows any. The default allows only the
// game's port 8888 on any host and the lobby on 443: an open TCP relay would let anyone use the server as a proxy.
'use strict';
const http = require('http');
const net = require('net');
const crypto = require('crypto');

const args = process.argv.slice(2);
const opt = (name, def) => { const i = args.indexOf(name); return i >= 0 && i + 1 < args.length ? args[i + 1] : def; };
const PORT = +opt('--port', process.env.CM0102_NET_PORT || 8090);
const ALLOW = opt('--allow', process.env.CM0102_NET_ALLOW || '*:8888,lobby.example.org:443')
  .split(',').map(s => s.trim()).filter(Boolean).map(s => { const i = s.lastIndexOf(':'); return [s.slice(0, i), s.slice(i + 1)]; });
const MAX = +opt('--max', 200);
const MAX_FRAME = 1 << 20;
let open = 0;

function allowed(host, port) {
  return ALLOW.some(([h, p]) => (h === '*' || h.toLowerCase() === host.toLowerCase()) && (p === '*' || +p === port));
}

// One WebSocket frame (RFC 6455), server to client: not masked.
function frame(op, payload) {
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

const server = http.createServer((req, res) => { res.writeHead(426, { 'Content-Type': 'text/plain' }); res.end('WebSocket only\n'); });

server.on('upgrade', (req, sock) => {
  const url = new URL(req.url, 'http://x');
  const key = req.headers['sec-websocket-key'];
  if (url.pathname !== '/net' || !key || String(req.headers.upgrade).toLowerCase() !== 'websocket') { sock.destroy(); return; }
  const accept = crypto.createHash('sha1').update(key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
  sock.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n' +
             `Sec-WebSocket-Accept: ${accept}\r\n\r\n`);
  sock.setNoDelay(true);
  const to = url.searchParams.get('to') || '';
  const i = to.lastIndexOf(':');
  const host = to.slice(0, i), port = +to.slice(i + 1);
  const fail = (code, why) => { try { sock.end(closeFrame(code, why)); } catch (_) { /* gone */ } };
  if (!host || !(port > 0 && port < 65536) || !allowed(host, port)) return fail(4403, 'target not allowed');
  if (open >= MAX) return fail(4429, 'busy');
  open++;
  let tcp = null, up = false, done = false;
  const end = () => { if (done) return; done = true; open--; if (tcp) tcp.destroy(); sock.destroy(); };
  tcp = net.connect({ host, port }, () => { up = true; tcp.setNoDelay(true); sock.write(frame(1, Buffer.from('open'))); });
  tcp.setTimeout(15000, () => { if (!up) { fail(4504, 'connect timed out'); end(); } });
  tcp.on('data', d => { for (let o = 0; o < d.length; o += MAX_FRAME) sock.write(frame(2, d.subarray(o, o + MAX_FRAME))); });
  tcp.on('error', e => { if (!up) fail(4502, e.code || 'connect failed'); end(); });
  tcp.on('close', () => { if (up) fail(1000, 'closed'); end(); });
  tcp.on('timeout', () => tcp.setTimeout(0));

  // Client frames: masked; text and binary both carry bytes for the target (the client sends binary only).
  let buf = Buffer.alloc(0), parts = [];
  sock.on('data', d => {
    buf = buf.length ? Buffer.concat([buf, d]) : d;
    for (;;) {
      if (buf.length < 2) return;
      const fin = buf[0] & 0x80, op = buf[0] & 15, masked = buf[1] & 0x80;
      let n = buf[1] & 127, at = 2;
      if (n === 126) { if (buf.length < 4) return; n = buf.readUInt16BE(2); at = 4; }
      else if (n === 127) { if (buf.length < 10) return; n = Number(buf.readBigUInt64BE(2)); at = 10; }
      if (!masked || n > MAX_FRAME) { fail(1002, 'bad frame'); end(); return; }
      if (buf.length < at + 4 + n) return;
      const mask = buf.subarray(at, at + 4), p = Buffer.from(buf.subarray(at + 4, at + 4 + n));
      for (let k = 0; k < n; k++) p[k] ^= mask[k & 3];
      buf = buf.subarray(at + 4 + n);
      if (op === 8) { fail(1000, 'bye'); end(); return; }
      if (op === 9) { sock.write(frame(10, p)); continue; }
      if (op === 10) continue;
      parts.push(p);
      if (!fin) continue;
      const data = Buffer.concat(parts); parts = [];
      if (up) tcp.write(data);
    }
  });
  sock.on('error', end);
  sock.on('close', end);
});

server.listen(PORT, '127.0.0.1', () => console.log(`tcp-relay: ws://127.0.0.1:${PORT}/net, allow ${ALLOW.map(a => a.join(':')).join(', ')}`));
