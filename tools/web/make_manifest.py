#!/usr/bin/env python3
"""The file list of the game folder for the web build (docs/research/2026-11-08-web-port-design.md).

    python3 -I tools/web/make_manifest.py <game folder> <out manifest.txt> [--skip NAME ...]

The page fetches manifest.txt before the start; web/web_host.c makes a file in /game for each line, and WasmFS
fetches its bytes from <site>/game/<path> on first use. Lines: "d <path>" for a folder, "f <size> <path>" for a
file, paths with '/' below the game folder. Names with a space are kept (the path is the rest of the line).
"""
import os
import sys


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    root, out = argv[0], argv[1]
    skip = set()
    rest = argv[2:]
    while rest:
        if rest[0] == '--skip' and len(rest) > 1:
            skip.add(rest[1])
            rest = rest[2:]
        else:
            print('make_manifest.py: unknown argument %s' % rest[0])
            return 2
    lines = []
    total = 0
    for here, dirs, files in os.walk(root, followlinks=True):
        dirs[:] = sorted(d for d in dirs if d not in skip)
        rel = os.path.relpath(here, root).replace(os.sep, '/')
        if rel != '.':
            lines.append('d %s' % rel)
        for f in sorted(files):
            if f in skip:
                continue
            size = os.path.getsize(os.path.join(here, f))
            total += size
            lines.append('f %d %s' % (size, f if rel == '.' else rel + '/' + f))
    with open(out, 'w', encoding='utf-8', newline='\n') as fh:
        fh.write('\n'.join(lines) + '\n')
    print('make_manifest.py: %d lines, %d MB' % (len(lines), total >> 20))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
