#!/usr/bin/env python3
"""Drives one or more pages of the web build in headless Chrome from a command file (tests by hand or by script).

    python3 -I tools/web/drive.py <work folder> NAME=URL [NAME=URL ...]

Each page's console goes to <work>/<NAME>.log. The driver reads new lines of <work>/cmds as they are appended:

    A click X Y          a click at game coordinates (800x600 canvas pixels)
    A dclick X Y         a double click
    A move X Y
    A type TEXT          types the text (key presses)
    A key KEY            a key press (Playwright names: Enter, Backspace, ...)
    A shot NAME          saves the canvas as <work>/NAME.png
    A upload PATH        "Enviar save" with that file
    A download NAME      selects the save NAME (e.g. wml.sav) and "Baixar save"; the file goes to <work>/dl-NAME
    A reload             reloads the page (the saves stay in IndexedDB)
    A eval JS            evaluates JS in the page, prints the result to <work>/drive.log
    wait SECONDS
    quit

Done commands are logged in <work>/drive.log with the time.
"""
import os
import sys
import time

from playwright.sync_api import sync_playwright


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    work = argv[0]
    os.makedirs(work, exist_ok=True)
    pages_arg = [a.split('=', 1) for a in argv[1:]]
    cmds_path = os.path.join(work, 'cmds')
    open(cmds_path, 'a').close()
    dlog = open(os.path.join(work, 'drive.log'), 'a', buffering=1)
    start = time.time()

    def log(text):
        dlog.write('[%7.1f] %s\n' % (time.time() - start, text))

    exe = '/usr/bin/google-chrome' if os.path.exists('/usr/bin/google-chrome') else None
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=exe, args=['--enable-features=SharedArrayBuffer'])
        pages = {}
        for name, url in pages_arg:
            context = browser.new_context(viewport={'width': 1100, 'height': 980}, accept_downloads=True)
            page = context.new_page()
            plog = open(os.path.join(work, name + '.log'), 'a', buffering=1)
            page.on('console', lambda m, f=plog: f.write('[%7.1f] %s\n' % (time.time() - start, m.text)))
            page.on('pageerror', lambda e, f=plog: f.write('[%7.1f] PAGE ERROR %s\n' % (time.time() - start, e)))
            page.goto(url)
            pages[name] = page
            log('opened %s %s' % (name, url))

        def point(page, x, y):
            box = page.locator('#screen').bounding_box()
            cw, ch = page.evaluate('[document.getElementById("screen").width, document.getElementById("screen").height]')
            return box['x'] + (x + 0.5) * box['width'] / cw, box['y'] + (y + 0.5) * box['height'] / ch

        done = 0
        while True:
            with open(cmds_path) as f:
                lines = f.read().split('\n')
            # only whole lines
            lines = lines[:-1]
            if done >= len(lines):
                for pg in pages.values():
                    pg.wait_for_timeout(100)
                continue
            line = lines[done].strip()
            done += 1
            if not line or line.startswith('#'):
                continue
            parts = line.split(' ', 2)
            try:
                if parts[0] == 'quit':
                    log('quit')
                    break
                if parts[0] == 'wait':
                    next(iter(pages.values())).wait_for_timeout(float(parts[1]) * 1000)
                    log(line)
                    continue
                page = pages[parts[0]]
                cmd = parts[1]
                arg = parts[2] if len(parts) > 2 else ''
                if cmd in ('click', 'dclick', 'move'):
                    x, y = point(page, *map(int, arg.split()))
                    if cmd == 'click':
                        page.mouse.move(x, y)
                        page.wait_for_timeout(80)
                        page.mouse.down()
                        page.wait_for_timeout(120)
                        page.mouse.up()
                    elif cmd == 'dclick':
                        page.mouse.dblclick(x, y)
                    else:
                        page.mouse.move(x, y)
                    page.locator('#screen').focus()
                elif cmd == 'type':
                    page.locator('#screen').focus()
                    page.keyboard.type(arg, delay=60)
                elif cmd == 'key':
                    page.locator('#screen').focus()
                    page.keyboard.press(arg)
                elif cmd == 'shot':
                    page.locator('#screen').screenshot(path=os.path.join(work, arg + '.png'))
                elif cmd == 'pageshot':
                    page.screenshot(path=os.path.join(work, arg + '.png'))
                elif cmd == 'upload':
                    page.set_input_files('#file', arg)
                elif cmd == 'download':
                    page.select_option('#saves', '/user/' + arg)
                    with page.expect_download(timeout=120000) as d:
                        page.click('#download')
                    d.value.save_as(os.path.join(work, 'dl-' + arg))
                elif cmd == 'reload':
                    page.reload()
                elif cmd == 'eval':
                    log('eval -> %r' % (page.evaluate(arg),))
                else:
                    log('unknown command: ' + line)
                    continue
                log(line)
            except Exception as e:  # keep driving
                log('FAILED %s: %s' % (line, e))
        browser.close()
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
