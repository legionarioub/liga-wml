# The recompiled game in a web browser (WebAssembly): feasibility, design, prototype

Status: research and a working prototype (2026-11-08). Branch `worktree-agent-a0ac99c622074863e`.
Target: the statically recompiled cm0102.exe (the runtime of `src/recomp_rt/` plus the generated C of
`tools/recomp/recomp.py`) as static files on Apache (XAMPP on Windows Server), played in a desktop browser.

## Summary

It works. The unchanged generated C (11,747 functions, 175 MB of C in 129 files) and the runtime compile with
emscripten into one 52.8 MB wasm file (9.2 MB gzip). In headless Chrome the prototype boots to the settings screen
of a first start in about 1 s after the page loads, goes to the main menu, loads the database (104 MB read from
the server over HTTP range requests), creates a new game (England, Arsenal) and shows the first news screen. On the
same machine and with the same input script the browser build runs at about 0.85x the speed of the native Linux
build: the new game's creation took 6.3 s in Chrome and 5.3 s natively (a quiet machine; under load both took about
15 s). Peak memory of the tab: 0.9 GB (renderer), 1.5 GB for all of Chrome.

Recommended architecture (all of it is in the prototype except where the plan says otherwise):

- **wasm32 with a compact guest map** (all guest memory below 0x70000000, 1792 MB), the guest span one aligned
  block of the wasm memory. Not memory64.
- **The game in a worker with its blocking main loop unchanged** (`-pthread -sPROXY_TO_PTHREAD`). The frame is a
  double buffer in shared memory that the page copies to a 2D canvas on each animation frame; input is a ring in
  shared memory. Needs the COOP/COEP headers and HTTPS. No ASYNCIFY (+134 % code size, slower).
- **The game folder read on demand** by a small WasmFS backend (synchronous HTTP range requests from the game's
  worker, 1 MB blocks, an LRU cache). **The user folder** (saves, settings) in memory, kept in IndexedDB, with
  download and upload on the page (to do).
- **Network**: the runtime's socket layer (`host_net.h`, about 30 functions) gets a web version: sockets inside the
  program for 127.0.0.1, and one WebSocket per outgoing TCP connection to a small relay on the server
  (`tools/web/relay/tcp-relay.js`, written and tested), behind Apache's mod_proxy_wstunnel. The online play of 0.7.0
  (lobby, Cloudflare relay, TLS) then runs unchanged through that tunnel (to do).

Estimate to a releasable web version: about 13 to 18 working days (plan at the end).

Screenshots of the prototype (headless Chrome 1100x900, the page's canvas cut out):
[settings](web-port/1-settings.jpg), [main menu](web-port/2-main-menu.jpg),
[Select League(s)](web-port/3-select-leagues.jpg), [first news](web-port/4-first-news.jpg).

## 1. Toolchain

- The official emsdk could not be installed: its download is a GitHub repository, and GitHub access is not enabled
  for this session (the proxy answered with a JSON message instead of the archive).
- Instead: **emscripten 4.0.9 from conda-forge**, with micromamba, into `/home/claude/emsdk`
  (`micromamba create -p /home/claude/emsdk -c conda-forge emscripten=4.0.9 binaryen`): clang/LLVM 21.1.8,
  wasm-ld 21, binaryen 117, Node 26. `emcc`, `em++`, `em-config` and `wasm-opt` are in `/home/claude/emsdk/bin`.
  Its first link builds emscripten's system libraries (about 150 s, then cached).
- A release build should use the same pinned emscripten version (emsdk `install 4.0.9` where GitHub is reachable,
  or the conda package): `web_http_fs.cpp` uses WasmFS's internal classes.

## 2. Memory model

### What the native runtime assumes

`rt_init` (rt.c) reserves 4 GB plus a page (`host_reserve(1 << 32)`, `MAP_NORESERVE`); `g_mem` is its base and a
guest address `a` is `g_mem + a`. Every 32-bit address is therefore memory: a stray read gives zeros. The guest
regions (rt_host.h, kernel32.c, main.c, heap.c):

| Region | Native map | Compact map (web) | Kind |
|---|---|---|---|
| cm0102.exe image | 0x00400000..~0x00F00000 | same | memory |
| game stack (main.c `GAME_STACK_BASE`, 16 MB) | 0x10000000 | 0x01000000 | memory |
| runtime stack (`RT_STACK_BASE`, 1 MB) | 0x20000000 | 0x02000000 | memory |
| statics (kernel32.c `STATIC_BASE`, 32 MB: command line, COM objects, surfaces' objects) | 0x60000000 | 0x02200000 | memory |
| zone (heap.c `RT_ZONE_BASE`, 256 MB, player search) | 0x50000000 | 0x08000000 | memory |
| heap (`RT_HEAP_BASE`), arena `RT_HEAP_ARENA` | 0x70000000, 2032 MB to 0xEF000000 | 0x18000000, 1408 MB to 0x70000000 | memory |
| display surfaces (pixels: big blocks of the heap, hence near 0xDB600000 natively) | in the arena | in the arena | memory |
| `RT_RETURN_ADDR` (return address of the runtime's calls) | 0x40000000 | 0x7F000000 | name only |
| `RT_HOST_FN_BASE` (host functions, COM methods) | 0x63000000 | 0x73000000 | name only |
| standard handles (files.c `STD_HANDLE_BASE`) | 0xF0000000 | same | name only |

The "name only" values are never memory: they are compared or called through the runtime's dispatch
(`rt_call_indirect`, `is_host_fn`). In the compact map they lie above the span, where no block of memory can have
the same address.

### Why not 4 GB in wasm

wasm32 memory is at most 4 GB in total, and emscripten's own data, stacks and malloc heap must live in it too, so a
4 GB guest span cannot fit. memory64 could hold it, but: it needs explicit bounds checks on every load and store
(no guard-page trick), which costs a lot in this code (nearly every generated statement is a guest memory access);
shared memory64 with threads is newer in browsers; and the game needs only a few hundred MB.

### The compact map (implemented)

`RECOMP_WEB` selects `RECOMP_COMPACT_MAP` in rt_host.h (table above). `RT_GUEST_SPAN` = 0x70000000 (1792 MB);
`rt_init` reserves only the span. The web `host_reserve` (src/recomp_rt/web/web_host.c) takes one 64 KB-aligned
block from the top of emscripten's heap with `sbrk` and touches nothing: fresh wasm memory reads as zero and the
browser commits pages on first use (measured: the guest span costs address space, not RAM). The run printed
`guest memory 1792 MB at 0x049f0000`. A native build can use the same map (`-DRECOMP_COMPACT_MAP`): the season and
soak tests can check natively that the map change alone changes nothing.

Changed files (small): rt_host.h (the map), rt.c (`RT_GUEST_SPAN` instead of `1 << 32`), kernel32.c and main.c
(their bases from rt_host.h), host/posix.c (its `host_reserve` not in the web build). The native build compiles as
before (checked with and without `RECOMP_COMPACT_MAP`).

### Pointer width and the generated code

- The generated C does not depend on the host's pointer width: guest addresses are `uint32_t`, memory is
  `rd32(g_mem, a)` / `wr32(...)` with `memcpy` (rt.h). In fn_000.c, fn_050.c and table.c there is no `uintptr_t`,
  `intptr_t`, `size_t`, `long` or pointer cast. No `long double` anywhere (the x87 stack is `double`), no x86
  intrinsics or inline assembly in the runtime. All 129 generated files compiled with emcc without a change.
- `hn_sock` is `intptr_t` (host_net.h): fine on wasm32.
- `g_mem + a` is 32-bit arithmetic in wasm32: an address beyond the span wraps into emscripten's own memory instead
  of reading zeros. The original game itself never touches addresses above 2 GB (Windows user space). The runtime's
  own guards do: **73 checks in 65 files** (`readable()` and the like in season_*.c, squad_log.c, transfer_log.c,
  match_day_place.c, screen_sweep.c, discipline_ban.c, ...) accept a pointer `p >= 0x10000 && p < 0xfff00000` and
  then read it. With the compact map they must use the span: one macro in rt_host.h (`RT_READABLE(p)`, upper bound
  `RT_GUEST_SPAN` or 0xfff00000) and a mechanical replacement. Not done in the prototype (half a day).
- The heap's arena shrinks from 2032 MB to 1408 MB. 0.5.0 reached 1024 MB in its ninth season (heap.c); the join
  of free blocks since then keeps it lower. A long soak in the browser should confirm the arena is enough.

## 3. Execution model

### Chosen: the game in a worker (implemented)

- `-pthread -sPROXY_TO_PTHREAD`: emscripten runs `main` in a worker, so the game's blocking loop
  (PeekMessage/GetMessage emulation over `SDL_PollEvent`, `Sleep` → `SDL_Delay` → a futex wait) stays as it is.
  Memory is a `SharedArrayBuffer`; `-sALLOW_MEMORY_GROWTH` (64 MB initial, 4 GB max).
- **Picture**: src/recomp_rt/web/web_sdl.c is the subset of SDL2 the runtime uses (424 lines; window, software
  renderer, the RGB565 streaming texture, cursors, events, no sound yet). `SDL_RenderCopy` converts the game's
  RGB565 frame into one of two RGBA buffers in shared memory and `SDL_RenderPresent` flips an index. The page
  (tools/web/site/index.html) copies the newest buffer into a canvas `ImageData` on `requestAnimationFrame`. No
  call to the browser's main thread per frame, no SDL library, no WebGL.
- **Why not OffscreenCanvas in the worker**: a worker that never returns to its event loop never presents a frame
  (a canvas in a worker is committed when the worker's event loop runs). The same holds for anything event-driven
  in the game's worker (WebSocket, fetch, timers): it must live on the main thread or another worker and talk to the
  game through shared memory. That is the pattern for input, sound and network below.
- **Input**: the page writes mouse, wheel, key, text and focus events into a ring of 8-word records in shared memory
  (`WebShared` in web_sdl.c); `SDL_PollEvent` reads it. Keys arrive as SDL key codes (index.html `keyCode`).
- **Headers**: `SharedArrayBuffer` needs cross-origin isolation (`Cross-Origin-Opener-Policy: same-origin`,
  `Cross-Origin-Embedder-Policy: require-corp`) and a secure page (HTTPS, or localhost). Apache files:
  tools/web/apache/.htaccess (site), tools/web/apache/game.htaccess (game folder), tools/web/apache/httpd-cm0102.conf
  (the WebSocket proxy, which cannot go into .htaccess). For local tests tools/web/serve.py sends the same headers
  and serves byte ranges (Python's http.server has none).

### Rejected: ASYNCIFY

Measured on the prototype's wasm: `wasm-opt -all --asyncify` took 127 s and grew the module from **52.8 MB to
123.2 MB** (+134 %; gzip 9.2 MB → 55 MB). Without an import list every function that can reach an import or an
indirect call is instrumented, and nearly every game function can reach the message loop through the 990 indirect
call sites. Asyncify code typically runs 30-50 % slower. Its one advantage, no need for COOP/COEP, is not worth it.
If isolation ever becomes a problem (an embed in a page of another site), the fallback is **JSPI** (JavaScript
Promise Integration, shipped in Chrome 137): no code growth, small overhead, but not in all browsers yet.

## 4. Files

### The game folder (implemented)

- The page fetches `manifest.txt` (tools/web/make_manifest.py: `d <dir>` and `f <size> <path>` lines) and passes it
  to the module. web_host.c's `main` builds `/game` from it, then calls the game's `main` (win/main.c compiled with
  `-Dmain=recomp_main`) with `--game /game`; the exe is read from `/game/cm0102.exe` like any file.
- **src/recomp_rt/web/web_http_fs.cpp**: a WasmFS backend (a `DataFile` and a `MemoryDirectory` subclass). A read
  that needs bytes not yet here makes one synchronous `XMLHttpRequest` with a `Range` header from the game's worker
  (allowed in workers) for the 1 MB blocks it needs, up to 8 in one request; blocks stay in an LRU cache of 192 MB
  (`WEB_HTTP_CACHE_MB`). Sizes come from the manifest: no HEAD request per file. Files of the manifest are read
  only; a file the game creates below `/game` lives in memory.
- Measured traffic (localhost): the settings screen of a first start: 30 requests, 19 MB (pictures, fonts, sounds,
  the exe); after the database load (Select League(s)): 70 requests, 104 MB; after the new game's creation:
  113 requests, 104 MB. language.ldb (200 MB) was not read on that path. The database load took 1.1-1.2 s in the
  browser (cold, including the 83 MB of .dat files from localhost) against 0.57 s natively (§6). Over the internet
  the 104 MB are the start cost: about 10 s at 100 Mbit/s. A release should show a progress bar and may prefetch the
  Data files while the player is in the menus; the HTTP cache (game.htaccess: a week, versioned folder) keeps a
  second start fast.
- **Why not emscripten's fetch backend** (`wasmfs_create_fetch_backend`, the first attempt): in 8 of 17 starts in
  Chrome its creation never returned (a deadlock while starting its helper thread, `ProxyWorker`); with it
  the game also reported `clubs.tsv, line 15671: a wrong number of columns`, which the new backend reads correctly
  (22,772 clubs), so its chunked reads returned wrong bytes; and it keeps every byte it ever fetched. With
  web_http_fs.cpp 6 of 6 starts worked.
- Old-FS `createLazyFile` and IDBFS do not fit: with threads the old FS runs on the main thread, where synchronous
  binary XHR is not allowed.

### The user folder (to do)

`/user` (`RECOMP_USER_DIR`, `HOME`) is a WasmFS memory folder in the prototype: game.cfg, settings.txt and the
copied .lng files were written there; nothing survives a reload. Plan:

- At the start the page reads the user files from IndexedDB (one object store, key = path, value = bytes and time)
  and passes them like the manifest; web_host.c writes them into `/user` before the game starts. Saves are 10 to
  50 MB each (150 MB for a full folder); loading all of them costs that much RAM, so later the page can pass only
  names and sizes and the backend can read a save on open through a request ring (the worker asks, the main thread
  reads IndexedDB and wakes it with `Atomics.notify`).
- After a write the game closes the file (`CloseHandle` → `host_close`): a hook in web_host.c posts the path to the
  main thread (`MAIN_THREAD_ASYNC_EM_ASM`), which copies the bytes into IndexedDB. Deletes and renames the same way
  (a save with "Save Safely" writes a temp file and renames it).
- The page: a list of the saves with download (a `Blob` link) and upload (a file input that stores into IndexedDB;
  the game sees it in Restore Saved Game after the next start, or at once through the same ring). Also settings.txt
  and the PDF prints (print_pdf.c writes a file: offer it for download).
- `navigator.storage.persist()` so the browser does not evict the saves; quota is far above 150 MB on desktop.
- OPFS (WasmFS's OPFS backend) would be the native choice, but it uses the same helper-thread design that hung.

## 5. Network

### The seam

All networking goes through `host_net.h` (about 30 functions: `hn_socket`, `hn_connect`, `hn_listen`,
`hn_accept`, `hn_send`, `hn_recv`, `hn_wait`, `hn_pair`, `hn_thread`, `hn_resolve`, `hn_trust_roots`, ...);
net_core.c (the WinSock emulation for the game), lobby_http.c, secure.c (Mbed TLS) and websocket.c/relay.c (the
0.7.0 online play) use only it. The prototype links host/net_posix.c against emscripten's socket emulation, which
compiles but cannot work: its sockets are WebSockets opened in the calling thread, whose event loop never runs.

### Design

**src/recomp_rt/web/net_web.c** (new, about 500 lines) implements `host_net.h`:

1. Sockets to 127.0.0.1 and `hn_pair` stay inside the program: queues in memory, `listen`/`accept` on a table of
   ports. relay.c gives the game its relay connections as such pairs (relay.h), so this is what online play needs.
2. A TCP connection to any other address is one WebSocket to `wss://<site>/cm0102/net?to=<host>:<port>`. The
   WebSocket objects live on the main thread (emscripten's `emscripten/websocket.h` proxies there, or a small JS
   part); bytes pass through a ring per socket in shared memory, and `hn_wait` waits with `Atomics.wait`.
3. UDP (LAN discovery) has no browser equivalent: none. Direct play by IP address works through the tunnel.
4. `hn_resolve`: the relay resolves names, so the tunnel takes host names. `hn_thread`: pthreads.
   `hn_trust_roots`: the root certificates of the lobby's chain built into the program (a few PEM blocks).

**tools/web/relay/tcp-relay.js** (written, about 100 lines, no dependencies): the WebSocket-to-TCP tunnel. It sends
`open` when the target answered, closes with 4502/4504 when not, passes binary frames both ways, and allows only the
targets of `--allow` / `CM0102_NET_ALLOW` (default: port 8888 on any host and the lobby on 443), since an open relay
would be a proxy for anyone. Tested locally with Node's WebSocket client: 70,000 bytes echoed through a TCP echo
server, a target outside the list refused with 4403. On Windows Server it runs with Node, or as one exe (Node's
single executable application: `node --experimental-sea-config`) under NSSM or the task scheduler; Apache forwards
`/cm0102/net` to it (httpd-cm0102.conf: `mod_proxy`, `mod_proxy_wstunnel`, `ProxyPass "/cm0102/net"
"ws://127.0.0.1:8090/net"`).

**Online play (0.7.0)** then needs no change: the lobby requests and the relay WebSocket are TLS (secure.c) over a
TCP connection to the lobby host on 443, which goes through the tunnel; the Cloudflare relay (server/src/relay.ts)
passes the game's bytes as before. A browser player can host (the host holds one WebSocket to the relay and gets a
socket pair per human manager) and join. Later optimisation: talk to the relay with the browser's own `WebSocket`
(wss) instead of websocket.c + secure.c through the tunnel, which drops Mbed TLS (about 1 MB of wasm) and one hop.
Hosting a direct-IP game from a browser is impossible (no inbound TCP); hosting through the lobby is the way.

If the lobby should also run on the VPS instead of Cloudflare, server/src (lobby, relay, about 1,400 lines of
TypeScript on Durable Objects) needs a Node port: 2-3 days, not needed for the web version.

## 6. Prototype

### Files

| File | What |
|---|---|
| tools/web/Makefile | the web build: recomp → objects → link; `-o build-web/recomp/recomp.stamp link` relinks only |
| src/recomp_rt/web/web_host.c | `host_reserve`, `main` (manifest → /game, env from the page, settings for tests), traffic log |
| src/recomp_rt/web/web_http_fs.cpp | the game folder backend (§4) |
| src/recomp_rt/web/web_sdl.c | the SDL2 subset: frame and input in shared memory (§3) |
| tools/web/site/index.html | the page: canvas, input, start; `?env=NAME=value` passes runtime settings (tests) |
| tools/web/make_manifest.py | manifest.txt of a game folder |
| tools/web/serve.py | local server with COOP/COEP and byte ranges, `/game` from any folder |
| tools/web/shot.py | headless Chrome (Playwright): console, screenshots, clicks |
| tools/web/apache/ | .htaccess, game.htaccess, httpd-cm0102.conf for XAMPP |
| tools/web/relay/tcp-relay.js | the WebSocket-to-TCP tunnel (§5) |
| rt_host.h, rt.c, kernel32.c, main.c, host/posix.c | the compact map (§2) |

Run it:

```
make -f tools/web/Makefile EXE=/path/to/cm0102.exe -j2          # build-web/site/
python3 -I tools/web/make_manifest.py <game folder> build-web/site/manifest.txt --skip Data-3.9.60 --skip Data-3.9.65
python3 -I tools/web/serve.py build-web/site --port 8765 --game <game folder>
# http://127.0.0.1:8765/   (headless: python3 -I tools/web/shot.py http://127.0.0.1:8765/ /tmp/shot)
```

The Makefile needs the SDL2 headers (only headers) and the Mbed TLS sources of the native build (paths at its top).

### Build results

| Step | Result |
|---|---|
| recomp.py (shards 128) | 72 s, 11,747 functions, 1,881,683 instructions, 175 MB of C |
| generated C, emcc -O1 (129 files, make -j2 on 2 shared cores) | 650 s, no error (with `-w`), 62 MB of objects |
| runtime, emcc -O1 (206 files) | 72 s; one error, fixed: a comma in an `EM_ASM` object literal (a macro argument) |
| Mbed TLS (109 files) | compiled unchanged |
| link (`-O1`) | 3 s (plus 150 s once for emscripten's system libraries); no undefined symbol |
| output | cm0102.wasm 52,751,206 bytes (gzip -9: 9,231,636), cm0102.js 91 KB |
| `wasm-opt -O2` after the link (optional) | 46,974,860 bytes (gzip 8,534,980), 176 s |
| ASYNCIFY (for comparison) | 123,196,632 bytes, 127 s |

The native build also compiles the generated C at -O1 (CMakeLists.txt), so the comparison below is fair.

### Runs (headless Chrome for Testing 153 driven by Playwright 1.63 for Python, localhost)

- Start: module ready 0.3-0.5 s after the page, the game's window 0.7-1.2 s, the settings screen of a first start
  at once. The intro sounds were skipped (no sound yet: `SDL_InitSubSystem(AUDIO)` fails and the game goes on).
- With the smoke steps of tests/smoke/smoke_run.py (scaled to 1280x800, `RECOMP_SCRIPT` passed in the page's
  address, `RECOMP_FIXED_CLOCK=1`, `database = 3.9.68`), the same steps natively with SDL's dummy driver:

| Step | Chrome, wasm -O1 | Chrome, + wasm-opt -O2 | native (Linux, -O1) |
|---|---|---|---|
| Start New Game → Select League(s) (database load) | 1.14 s | 1.24 s | 0.57 s |
| Next → name screen (the new game's creation) | 6.26 s | 6.45 s | 5.28 s |

  Quiet machine (load average below 1.2) for these three; the first runs, while another build used both cores, took
  1.6 / 15.1 s in Chrome and 1.4 / 15.8 s natively. The database load in the browser includes fetching its 83 MB from
  the server (a fresh browser profile each run). The game's own work runs at about 0.85x native speed; a post-link
  `wasm-opt -O2` (176 s, 52.8 → 47.0 MB, gzip 8.5 MB) makes the file smaller but not faster (V8 optimises the code
  itself). Screens reached: settings, main menu, Select League(s), name, nationality, team, Take Control, first news
  ([screenshots](web-port/)).
- Memory: Chrome's renderer process peaked at 0.9 GB during that run, all Chrome processes at 1.5 GB.
- A real click on Ok of the settings screen needed a second click, as natively (the native run with the same
  script shows the same: the first click starts the menu, the second writes game.cfg).

### Known gaps of the prototype

No sound; no persistence of /user; no network; message boxes only on the console (`SDL_ShowSimpleMessageBox`);
no clipboard, no screen dumps (`SDL_RenderReadPixels`), no full-screen mode switch from the game (the page's button
works); the 73 `readable()` bounds (§2); the page shows no load progress.

## 7. Plan

| # | Step | Days |
|---|---|---|
| 1 | Compact map hardening: `RT_READABLE` in the 65 files; run the smoke, season and soak tests natively with `-DRECOMP_COMPACT_MAP` | 1 |
| 2 | Build: the web target in CMake (or keep tools/web/Makefile) with the emscripten version pinned; CI job; `wasm-opt -O2` and brotli for the release | 1 |
| 3 | Game folder: errors and retries of range requests, a progress bar, prefetch of Data/*.dat in the menus, versioned folder URL | 1 |
| 4 | User folder: IndexedDB persistence, save list with download/upload, settings, PDF prints as downloads | 2-3 |
| 5 | Page dialogs: message boxes (the worker waits for the answer with `Atomics.wait`), quit, links, clipboard, full screen | 1-2 |
| 6 | Sound: dsound.c's mixer into a ring in shared memory, an AudioWorklet plays it; start the AudioContext on the first click | 1-2 |
| 7 | Network: net_web.c (§5), tcp-relay deployment, the lobby's root certificates; tests: browser host and browser human manager through the Cloudflare relay, browser joining a native host by IP | 3-4 |
| 8 | Deployment on XAMPP: HTTPS (win-acme), the Apache files, the relay as a Windows service, a release script that copies the site and a versioned game folder | 1 |
| 9 | Browsers and soak: Chrome, Edge, Firefox, Safari (desktop); a ten-season run in the browser; memory and frame time | 2-3 |
|   | **Total** | **13-18** |

Risks: Safari's memory limits for a 1.8 GB shared memory (to test; a smaller `RT_GUEST_SPAN` with a smaller arena is
the fallback, the arena is a setting already); WasmFS internals changing with emscripten versions (pin it);
the download size of the game folder for players on slow links (the 104 MB of the first game, cached afterwards).
Mobile browsers are out of scope (memory, input).
