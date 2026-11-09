#!/usr/bin/env python3
"""The file list of the game folder for the web build (docs/research/2026-11-08-web-gs-mvp.md).

    python make_manifest.py <game folder> <out manifest.txt> [--skip NAME ...] [--no-gzip]

The page fetches manifest.txt before the start; web/web_host.c makes a file in /game for each line, and WasmFS
fetches its bytes from <site>/game/<path> on first use. Lines:

    d <path>              a folder
    f <size> <path>       a file (paths with '/' below the game folder; a name may hold spaces: the rest of the line)
    g <path>              the file has a gzip copy <path>.gz beside it: the game reads it whole from that copy
    l <path> <target>     the folder <path> is the folder <target> (a link, or GS Mod's Data023 when only Data exists)

Gzip copies: a file of 4 MB or more whose start packs to less than half (GS Mod's language.ldb: 200 MB of mostly
zeros, 4 MB packed; the .dat files of the database; the exe) gets <path>.gz, written next to it (again only when the
file is newer). The game reads such a file whole once, so the first start downloads a few MB instead of 200 MB. The
server must send *.gz of the game folder with "Content-Encoding: gzip" (game.htaccess). --no-gzip leaves them out.

Runs with Python 3.6+ on Windows, macOS and Linux; no packages needed.
"""
import gzip
import os
import shutil
import sys
import zlib

MIN_GZIP = 4 << 20


def packs_well(path):
    with open(path, 'rb') as f:
        head = f.read(4 << 20)
    return len(zlib.compress(head, 1)) < len(head) // 2


def make_gzip(path):
    gz = path + '.gz'
    if os.path.exists(gz) and os.path.getmtime(gz) >= os.path.getmtime(path):
        return False
    tmp = gz + '.part'
    with open(path, 'rb') as src, gzip.open(tmp, 'wb', compresslevel=6) as dst:
        shutil.copyfileobj(src, dst, 1 << 20)
    os.replace(tmp, gz)
    return True


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    root, out = os.path.abspath(argv[0]), argv[1]
    skip, use_gzip = set(), True
    rest = argv[2:]
    while rest:
        if rest[0] == '--skip' and len(rest) > 1:
            skip.add(rest[1])
            rest = rest[2:]
        elif rest[0] == '--no-gzip':
            use_gzip = False
            rest = rest[1:]
        else:
            print('make_manifest.py: unknown argument %s' % rest[0])
            return 2
    if not os.path.isdir(root):
        print('make_manifest.py: not a folder: %s' % root)
        return 2
    lines, links = [], []
    total = packed = 0
    real_root = os.path.realpath(root)
    for here, dirs, files in os.walk(root):
        rel = os.path.relpath(here, root).replace(os.sep, '/')
        keep = []
        for d in sorted(dirs):
            if d in skip:
                continue
            full = os.path.join(here, d)
            target = os.path.realpath(full)
            if os.path.islink(full) and (target + os.sep).startswith(real_root + os.sep):
                links.append('l %s %s' % (d if rel == '.' else rel + '/' + d,
                                          os.path.relpath(target, real_root).replace(os.sep, '/')))
                continue
            keep.append(d)
        dirs[:] = keep
        if rel != '.':
            lines.append('d %s' % rel)
        for f in sorted(files):
            if f in skip or f.endswith('.gz') or f.endswith('.gz.part') or f in ('manifest.txt', '.htaccess'):
                continue
            full = os.path.join(here, f)
            size = os.path.getsize(full)
            total += size
            path = f if rel == '.' else rel + '/' + f
            lines.append('f %d %s' % (size, path))
            if use_gzip and size >= MIN_GZIP and packs_well(full):
                if make_gzip(full):
                    print('  gzip: %s' % path)
                packed += os.path.getsize(full + '.gz')
                lines.append('g %s' % path)
    # GS Mod's exe reads its data from Data023: a folder that only has Data gets Data023 as a link to it.
    names = {l.split(' ', 1)[1] for l in lines if l.startswith('d ')}
    linked = {l.split(' ')[1] for l in links}
    for alias, target in (('Data023', 'Data'),):
        if alias not in names and alias not in linked and target in names:
            links.append('l %s %s' % (alias, target))
    lines += links
    with open(out, 'w', encoding='utf-8', newline='\n') as fh:
        fh.write('\n'.join(lines) + '\n')
    print('make_manifest.py: %d lines, %d MB of files, %d MB of gzip copies, %d links -> %s'
          % (len(lines), total >> 20, packed >> 20, len(links), out))
    if not any(l.startswith('f 7389184 ') for l in lines):
        print('make_manifest.py: WARNING: no exe of GS Mod v8 (7,389,184 bytes, "cm0102 - DB 2002-03.exe") '
              'at the top of the folder: the game will not start.')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
