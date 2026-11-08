#!/usr/bin/env python3
"""Opens the web build in headless Chrome, prints the page's console and saves screenshots (prototype check).

    python3 -I tools/web/shot.py http://127.0.0.1:8765/ <out prefix> [--seconds 90] [--every 15] [--click x,y@t ...]

Needs Playwright for Python and Chrome (/usr/bin/google-chrome) or Playwright's Chromium.
"""
import os
import sys
import time

from playwright.sync_api import sync_playwright


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    url, out = argv[0], argv[1]
    seconds, every, clicks = 90.0, 15.0, []
    rest = argv[2:]
    while rest:
        if rest[0] == '--seconds':
            seconds = float(rest[1])
        elif rest[0] == '--every':
            every = float(rest[1])
        elif rest[0] == '--click':
            xy, t = rest[1].split('@')
            clicks.append((float(t), *map(int, xy.split(','))))
        else:
            print('shot.py: unknown argument %s' % rest[0])
            return 2
        rest = rest[2:]
    exe = '/usr/bin/google-chrome' if os.path.exists('/usr/bin/google-chrome') else None
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=exe, args=['--enable-features=SharedArrayBuffer'])
        page = browser.new_page(viewport={'width': 1100, 'height': 900})
        start = time.time()
        page.on('console', lambda m: print('[%6.1f] %s' % (time.time() - start, m.text), flush=True))
        page.on('pageerror', lambda e: print('[%6.1f] PAGE ERROR %s' % (time.time() - start, e), flush=True))
        page.goto(url)
        print('[%6.1f] crossOriginIsolated=%s' % (time.time() - start, page.evaluate('self.crossOriginIsolated')))
        n, next_shot = 0, every
        while time.time() - start < seconds:
            page.wait_for_timeout(500)
            now = time.time() - start
            for c in [c for c in clicks if c[0] <= now]:
                clicks.remove(c)
                box = page.locator('#screen').bounding_box()
                cw, ch = page.evaluate('[screen.width, screen.height]'.replace('screen', 'document.getElementById("screen")'))
                page.mouse.click(box['x'] + c[1] * box['width'] / cw, box['y'] + c[2] * box['height'] / ch)
                print('[%6.1f] click %d,%d' % (now, c[1], c[2]), flush=True)
            if now >= next_shot:
                n += 1
                page.screenshot(path='%s-%02d.png' % (out, n))
                print('[%6.1f] screenshot %s-%02d.png status=%r' % (now, out, n, page.inner_text('#status')), flush=True)
                next_shot += every
        browser.close()
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
