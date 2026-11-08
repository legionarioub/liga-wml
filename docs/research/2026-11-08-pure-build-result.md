# Pure build of GS Mod: result

Date: 2026-11-08. Branch `pure-gs`. Plan: `docs/research/2026-11-08-pure-build-plan.md`.

The pure build is the recompiled game of a mod's exe (here GS Mod v8, `cm0102_2002.exe`, image name
`cm0102 - DB 2002-03.exe`) with the platform layer only: Win32, DirectDraw, DirectSound, WinSock, files, timers, the
picture in a window, input, and the translator fixes for the mod's code caves. It draws the exe's own 800x600
screens, with no Bosman Edition feature, no season engine and no fix that changes results. It is opt-in
(`-DRECOMP_PURE=ON`); the default build is unchanged.

## 1. What was done

**CMake** (`CMakeLists.txt`, `packaging/windows/windows.cmake`)

- Options `RECOMP_PURE` (OFF), `RECOMP_PURE_MOD_GUARDS` (ON), `RECOMP_PURE_FAST` (OFF), and cache strings
  `RECOMP_ANY_EXE` and `RECOMP_EXTRA_ENTRIES`.
- With `RECOMP_PURE`, a list of runtime files replaces the `src/recomp_rt/win/*.c` glob: `advapi32 com crt ddraw
  dsound files folder_names kernel32 keys locale main net net_core options seh testrun user32 waits`, plus
  `other_exe_guards` (when `RECOMP_PURE_MOD_GUARDS`), plus `crt_fast files_keep hot_loops qsort6 qsort6_insert`
  (when `RECOMP_PURE_FAST`), plus `src/recomp_rt/pure/settings.c` and `pure/stubs.c`. The generator gets the same
  list as `--runtime`, so it sees only the kept wraps.
- The generator runs through `cmake -E env RECOMP_PURE=1 RECOMP_ANY_EXE=... RECOMP_EXTRA_ENTRIES=...`. The values
  are part of the build folder, not of the shell that runs make.
- Left out in pure mode: mbedTLS (FetchContent and the link), `host/link.c`, `host/link_pass.c`,
  `src/cm3/key_comp_names.c`, `src/cm3/key_ids_table.c`, and the tests (options, seasons, qsort6 unless the fast
  set is on). `crypt32` is still linked on Windows, because `host/net_win32.c` (kept) checks certificates with it.
- Compile definitions: `RECOMP_PURE=1`, `CM0102_USER_FOLDER="cm0102-pure"`, `CM0102_WINDOW_TITLE` (default
  `CM 01/02 (<image name>, pure)`), and `RECOMP_PURE_MOD_GUARDS=1` / `RECOMP_PURE_FAST=1` when they are on. The
  Windows product name is "CM 01/02 (pure build)".

**Generator** (`tools/recomp`)

- `widescreen.py`: with `RECOMP_PURE` the PATCHES and INSNS are cleared (screen size, message box rows, circle
  rows, full player search, attribute groups). TRUE_WIDTH stays, as a table that no kept file reads.
- `crashguards.py`: with `RECOMP_PURE` the GUARDS are cleared.
- Checked in `build-pure-gs/recomp/gen`: no `rt_screen_w`, `rt_groups_` or `rt_full_player_search`, no guard line,
  and exactly 12 wraps: 9 `RT_WRAP` (`o_` stubs 0x55f620, 0x561f10, 0x5cde40, 0x5e8290, 0x5ef270, 0x84cd10,
  0x90cfc0, 0x9326e0, 0x932e10) and 3 `RT_REPLACE` (0x94ab50, 0x94f0f0, 0x8aee20).

**Runtime** (every change keeps the Bosman Edition build the same)

- Wraps that the pure build loses moved to files of their own (the generator reads wrap lines without the
  preprocessor, plan finding 1): `win/crt_fast.c` (qsort 0x945333, _ftol 0x945640, their checks and self-tests,
  from `crt.c`) and `win/files_keep.c` (kept files 0x7c1350, 0x5aff00, 0x7bfd50, from `files.c`, which now gives
  the scope as `win_keep_files_begin/end`).
- `#ifndef RECOMP_PURE` parts: `main.c` (link pass, season inits, invites; qsort self-test only with the fast set),
  `testrun.c` (feature calls at the human turn 0x5cde40), `waits.c` (no skip of CD Not Required or Database..cpp
  7784; `mod_error_box` only with `RECOMP_PURE_MOD_GUARDS`; no `options`/`seasons`/`extras` states), `files.c`
  (no data set swap, no intro logo swap), `net.c` (EnumPrintersA answers 0 printers; no lobby install),
  `user32.c` (window title; the one host key is full screen, F11 or Cmd+F; every other key goes to the game),
  `options.c` (the file holds the host options `sound`, `sharp_picture`, `remember_window`, `save_folder`; every
  other option has a fixed pure value and is never written), `host/posix.c` and `host/win32.c` (user folder
  name).
- `src/recomp_rt/pure/settings.c`: `win_read_settings` for the pure build (800x600, `nc_classic = 1`).
- `src/recomp_rt/pure/stubs.c`: the hooks that kept files call into dropped feature files (overlays, 2D view,
  options box, display report, invites, net session), each a no-op or 0; `win_cursor_shape` is a real copy.
- `tests/smoke/network_run.py --pure`: the LAN run with GS Mod's Setup Game (Game Settings for Background Changes
  Off, then Network Play at (277, 389)).

## 2. How to build

Linux (2 CPUs: about 10 minutes for a full generate and compile):

```sh
cmake -B build-pure-gs -DCMAKE_BUILD_TYPE=Release -DRECOMP_PURE=ON -DRECOMP_ANY_EXE=1 \
    -DRECOMP_EXTRA_ENTRIES=0x602762 -DCM0102_EXE=/home/claude/gsmod/cm0102_2002.exe \
    "-DCM0102_IMAGE_NAME=cm0102 - DB 2002-03.exe"
make -C build-pure-gs cm0102_recomp
build-pure-gs/cm0102_recomp --game /home/claude/game_gs
```

Windows (mingw-w64 cross build):

```sh
cmake -B build-pure-gs-win -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_TOOLCHAIN_FILE=packaging/windows/mingw-w64-x86_64.cmake \
    -DSDL2_DIR=/home/claude/sdl/SDL2-2.30.9/x86_64-w64-mingw32/lib/cmake/SDL2 \
    -DRECOMP_PURE=ON -DRECOMP_ANY_EXE=1 -DRECOMP_EXTRA_ENTRIES=0x602762 \
    -DCM0102_EXE=/home/claude/gsmod/cm0102_2002.exe "-DCM0102_IMAGE_NAME=cm0102 - DB 2002-03.exe"
make -C build-pure-gs-win cm0102_recomp
```

In pure mode the generator switches come from the cache (`RECOMP_ANY_EXE`, `RECOMP_EXTRA_ENTRIES`), so the
environment of make does not matter; the default and the Bosman GS builds still take them from the environment
as before. `-DRECOMP_PURE_MOD_GUARDS=OFF` gives the strict GS behaviour (every assert box of the mod shows).
`-DRECOMP_PURE_FAST=ON` adds the speed wraps (not checked on GS data, see section 4). The user folder is
`~/.local/share/cm0102-pure` (Linux), `~/Library/Application Support/cm0102-pure` (Mac), `%APPDATA%/cm0102-pure`
(Windows); `RECOMP_USER_DIR` still overrides it.

## 3. Checks

1. **Default build unchanged.** The generator of the default build (original `cm0102.exe`, glob of `win/*.c`) run
   at 02002de (before this work) and at the branch gives byte-identical output in `gen/` (130 files); only the
   timings in `report.json` differ. The default build, configured afresh in a scratch folder from the branch, builds
   and links, and its `qsort6` test (`RECOMP_QSORT_TEST=1`, which runs the moved `crt_fast.c` code) passes: hot
   loops 9229 calls, ftol 208 values, call cache 11900 entries, 0 differ. `build`, `build-gs` and `build-gs-win`
   were not touched.
2. **Linux pure build.** Starts in an 800x600 window; the intro, then GS Mod's own Setup Game (Preparar Jogo,
   8 items, title "CM 01/02 GS Mod", version 3.9.68T), Game Settings with Print To on File (no printer), the
   Load Game screen. `wml.sav` loads (ABC Futebol Clube, 21.12.02) and Continue runs the days to 1.1.03 with no
   message box and no crash. On 1.1.03 (night) the game removes Continue until the human answers the request for
   squad numbers ("Numeração do plantel ABC a escolher", Reply): the Bosman Edition GS build stops at the same
   place with the same save (run k6 of 2026-11-07), so it is the game's own rule, not a fault of the pure build.
   A run past that answer (Reply, the squad numbers screen) was not made.
3. **Windows pure build under wine** (wine 9.0, `LANG=C.UTF-8`, SDL dummy video and audio): starts, the intro
   click reaches Setup Game, the dump shows the same menu as Linux, quits with code 0. The settings file it writes
   has the four host options only.
4. **Network.** `python3 -I tests/smoke/network_run.py build-pure-gs/cm0102_recomp /home/claude/game_gs --pure`:
   PASS. Host and joiner meet on the container's address (192.0.2.2; the original's loopback test 0x8af290 holds
   127.0.0.1:6667, so the run does not use 127.0.0.1), the joiner's Enter Name, typed names and Select Nationality
   equal the host's (0.00 % of pixels differ), packets both ways, 4 click packets.

Message boxes: the load-and-continue run showed none. The network host's new game (GS data) met the mod's error
boxes ("Unable to find the Brazilian_... index", "v3.9.68T nation_awards..cpp 737" 42 times, den_*..cpp,
bra_reg_*..cpp, conmebol_seeding..cpp 276, inter_amer_cup..cpp 203), which `RECOMP_PURE_MOD_GUARDS` skips and
logs as `recomp: mod build: skipped the box`. With the switch off they show, as in GS Mod on Windows.

## 4. Open issues

- **Full screen at start.** The game's Game Settings says Screen Mode "Windowed" and the runtime opens a window;
  ddraw.c still ignores SetCooperativeLevel. The plan's optional change (flags 0x13 as full screen 800x600) is not
  done; F11 / Cmd+F switches by hand.
- **Same-save and Wine comparison.** The plan's verification of a new GS game through one season twice with
  `RECOMP_FIXED_CLOCK=1` (same save both times) and the screen-by-screen comparison with GS Mod under Wine
  (`/home/claude/winegame`) are not done.
- **Fast set.** `RECOMP_PURE_FAST=ON` builds the speed wraps in but is not checked on GS data (`RECOMP_HOT=check`,
  `RECOMP_QSORT=check`, `RECOMP_FTOL=check`); GS changed 0x7a5380, 0x7c6a30 and 0x7bfd50, which they rely on.
- **Page 0 and the heap** (plan risk 7): a NULL access that faults on Windows goes on here, and the crash guards
  are gone in this mode; the heap is the runtime's. Not changed.
- **Mod error boxes**: whether GS Mod on Windows shows the boxes listed in section 3 is not known;
  `RECOMP_PURE_MOD_GUARDS` defaults to skipping them.
- **Scripts**: the smoke scripts other than `network_run.py` assume Bosman Edition's screens (the first-start
  settings box, `press return` to continue, 1280x800 coordinates). A pure run uses 800x600 coordinates, Continue at
  (45, 122), and `wait screen:0x454900` after a load of `wml.sav`.
