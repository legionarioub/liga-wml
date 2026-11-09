#!/usr/bin/env python3
"""A local server for the web build: the headers that Apache gives in production (tools/web/apache/.htaccess).

    python3 -I tools/web/serve.py <site folder> [--port 8080] [--game <game folder>]

- Cross-Origin-Opener-Policy and Cross-Origin-Embedder-Policy, so the page may use SharedArrayBuffer (threads);
- Content-Encoding: gzip for /game/...gz (the gzip copies of make_manifest.py);
- byte ranges (Accept-Ranges, 206 Partial Content), which the lazy game files need; python -m http.server has none;
- /game/... from --game when given (so the 900 MB folder need not be copied into the site), "//" merged as Apache does.
"""
import http.server
import os
import re
import sys
import urllib.parse


class Handler(http.server.SimpleHTTPRequestHandler):
    game = None

    def end_headers(self):
        self.send_header('Cross-Origin-Opener-Policy', 'same-origin')
        self.send_header('Cross-Origin-Embedder-Policy', 'require-corp')
        self.send_header('Cross-Origin-Resource-Policy', 'same-origin')
        self.send_header('Accept-Ranges', 'bytes')
        self.send_header('Cache-Control', 'no-cache')
        if self.path.split('?', 1)[0].startswith('/game/') and self.path.split('?', 1)[0].endswith('.gz'):
            self.send_header('Content-Encoding', 'gzip')     # as game.htaccess: the browser inflates it
        super().end_headers()

    def log_message(self, fmt, *args):
        if os.environ.get('SERVE_QUIET'):
            return
        super().log_message(fmt, *args)

    def translate_path(self, path):
        path = re.sub('/+', '/', urllib.parse.unquote(path.split('?', 1)[0]))
        if self.game and (path == '/game' or path.startswith('/game/')):
            parts = [p for p in path[len('/game'):].split('/') if p and p not in ('.', '..')]
            return os.path.join(self.game, *parts)
        return super().translate_path(path)

    def send_head(self):
        path = self.translate_path(self.path)
        rng = self.headers.get('Range')
        if not rng or os.path.isdir(path) or not os.path.isfile(path):
            return super().send_head()
        m = re.match(r'bytes=(\d*)-(\d*)$', rng.strip())
        size = os.path.getsize(path)
        if not m or (m.group(1) == '' and m.group(2) == ''):
            return super().send_head()
        if m.group(1) == '':
            start, end = max(0, size - int(m.group(2))), size - 1
        else:
            start = int(m.group(1))
            end = min(int(m.group(2)) if m.group(2) else size - 1, size - 1)
        if start >= size or start > end:
            self.send_response(416)
            self.send_header('Content-Range', 'bytes */%d' % size)
            self.end_headers()
            return None
        f = open(path, 'rb')
        f.seek(start)
        self.send_response(206)
        self.send_header('Content-Type', self.guess_type(path))
        self.send_header('Content-Range', 'bytes %d-%d/%d' % (start, end, size))
        self.send_header('Content-Length', str(end - start + 1))
        self.end_headers()
        self.range_left = end - start + 1
        return f

    sent = 0                       # bytes of file bodies sent (SERVE_BYTES=1 prints the sum after each request)

    def copyfile(self, source, outputfile):
        left = getattr(self, 'range_left', None)
        if left is None:
            at = source.tell() if hasattr(source, 'tell') else 0
            super().copyfile(source, outputfile)
            if hasattr(source, 'tell'):
                Handler.sent += source.tell() - at
            if os.environ.get('SERVE_BYTES'):
                sys.stderr.write('serve.py: sent %d KB\n' % (Handler.sent >> 10))
            return
        while left > 0:
            buf = source.read(min(left, 1 << 20))
            if not buf:
                break
            outputfile.write(buf)
            left -= len(buf)
            Handler.sent += len(buf)
        self.range_left = None
        if os.environ.get('SERVE_BYTES'):
            sys.stderr.write('serve.py: sent %d KB\n' % (Handler.sent >> 10))


def main(argv):
    if not argv:
        print(__doc__)
        return 2
    site, port = argv[0], 8080
    rest = argv[1:]
    while rest:
        if rest[0] == '--port' and len(rest) > 1:
            port = int(rest[1])
        elif rest[0] == '--game' and len(rest) > 1:
            Handler.game = os.path.abspath(rest[1])
        else:
            print('serve.py: unknown argument %s' % rest[0])
            return 2
        rest = rest[2:]
    Handler.extensions_map = dict(Handler.extensions_map, **{'.wasm': 'application/wasm', '.js': 'text/javascript'})
    os.chdir(site)
    srv = http.server.ThreadingHTTPServer(('127.0.0.1', port), Handler)
    print('serve.py: http://127.0.0.1:%d/ (site %s, game %s)' % (port, site, Handler.game))
    srv.serve_forever()
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
