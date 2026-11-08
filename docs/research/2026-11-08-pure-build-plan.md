# Pure build of GS Mod: plan (research, no code changed)

Date: 2026-11-08. Scope: a build of the recompiled game from GS Mod's exe (`cm0102_2002.exe`, image name
`cm0102 - DB 2002-03.exe`) that behaves as GS Mod does on Windows. It keeps only the platform layer: Win32,
DirectDraw, DirectSound, WinSock, files, timers, the picture in a window, input, and the translator fixes that the
mod's code caves need. It has no Bosman Edition features, no season engine, no 2D view, no tactic assistant, no
runtime fixes that change game results and no options screen. It runs in classic mode (800x600).

## 0. Summary

- Runtime files (core, host and `src/recomp_rt/win`, 215 `.c` files): **16 KEEP, 11 SPLIT, 188 DROP**. In
  `src/recomp_rt/win` alone (207 files): 10 KEEP, 11 SPLIT, 186 DROP.
- Of the 725 `RT_WRAP` / `RT_REPLACE` lines (110 files), the pure build keeps **12** (3 of them `RT_REPLACE`):
  0x94ab50 memcpy, 0x94f0f0 memmove, 0x8aee20 scan_adapter_addresses, 0x84cd10 sound_load, 0x90cfc0 game_random,
  0x55f620 input_poll, 0x561f10 scrollbar_test, 0x5e8290 message_box, 0x5cde40 human_turn, 0x932e10 save_write,
  0x9326e0 save_open, and 0x5ef270 hall_of_fame_add_guard (mod error handling, behind a switch). An optional
  "fast set" adds 26 speed wraps with the same results by design (hot_loops.c 21, crt.c qsort and ftol, files.c
  3 kept-file wraps), off by default.
- `RECOMP_ANY_EXE` already strips 11 of the 16 build-time patch modules (seasons, league sizes, UEFA, game list,
  staff reserve, caps, faults and so on). It does **not** strip: the widescreen PATCHES (73) and the circle INSNS (8),
  the attribute groups PATCHES (3), the full player search INSNS (8) and the crash guards (12). In the current GS
  build all of these are in the generated C (checked in `build-gs/recomp/gen`: `rt_full_player_search` in
  fn_048.c, `rt_groups_*` in fn_060.c, all 12 guards). A pure mode must strip them all.
- Mechanism: a CMake option `RECOMP_PURE` that replaces the `win/*.c` glob with a whitelist, adds
  `src/recomp_rt/pure/` (stubs and the pure settings reader, outside the glob), sets `RECOMP_PURE=1` for the
  generator, and leaves out mbedTLS, the season tables and the season tests. 55 symbols cross from kept files into
  dropped files (measured with `nm`, list in section 4.3); about 20 of them go away with `#ifndef RECOMP_PURE` in
  main.c and testrun.c, the rest come from one stub file.
- Estimate: 4 to 6 days, with the build and verification on Linux and mingw.

Findings that the plan rests on:

1. The generator reads `RT_WRAP` / `RT_REPLACE` / `RT_IMPORT` with a regular expression over the source text
   (`tools/recomp/recomp.py`, `runtime_symbols`), not through the preprocessor. A wrap inside `#ifndef RECOMP_PURE`
   is still seen: the generator names the translation `o_<addr>` and the generated code calls `f_<addr>`, which
   then has no definition, so the link fails. **A wrap that the pure build drops must live in a file that the
   pure build leaves out.** `#ifdef` is fine for code that is not a wrap line.
2. CMake globs `src/recomp_rt/win/*.c` into both the generator and the program (CMakeLists.txt line 477). A
   pure-only file in `win/` would also go into the Bosman Edition build (duplicate symbols). Pure-only files go in
   `src/recomp_rt/pure/`.
3. GS Mod changed 666 functions of the original (3,276 changed byte runs in `.text`, plus code past the `.text`
   virtual size 0x9660e5). 160 of them have a wrap in the tree today. Of the wraps the pure build keeps, none sits
   on a changed function except the replacement 0x8aee20 (bytes 0x8aeecb and 0x8aeef3; the replacement does not run
   that code anyway). Of the optional fast set, GS changed 0x7bfd50 (kept files), 0x7a5380 (a PLAYER_REGEN writer
   of hot_loops.c) and 0x7c6a30 (the re-sort that qsort6_insert.c relies on). None of the PATCHES, INSNS or GUARDS
   sites lies in changed bytes; the call site 0x5358b7 (`lng_count_box`) does.
4. The current GS build is not GS Mod: season code is off by mod detection (season.c reads the push of the year at
   0x413385), but every other feature file is linked and active. With the defaults of the settings file it runs
   widescreen mode, no_ai_offers (offers.c, 0x8be300 and 0x8bed60, changes game results), faster_days (holiday.c),
   the original-fault fixes, the youth pool fix and more. The default `database = 3.9.60` swaps every `Data/<file>`
   read for `Data-3.9.60/<file>` when that folder exists, and `/home/claude/game_gs` has `Data-3.9.60`: a GS build
   with a fresh settings file reads the 3.9.60 data, not GS Mod's own Data (files.c `data_dir_find`).

## 1. Runtime source files

Verdicts: **KEEP** the file as it is (platform); **DROP** leave the file out (feature, gameplay, UI, online or test
tooling); **SPLIT** keep the file with the named parts removed or moved. "Wraps" counts the `RT_WRAP` and
`RT_REPLACE` lines; every address is listed in Appendix A.

### 1.1 KEEP and SPLIT in short

| File | What stays in the pure build |
|---|---|
| `rt.c`, `heap.c` | All. The PE load copies the raw size of each section (the GS caves after 0x9660e5); `rt_ret_flags` is defined here. |
| `host/posix.c`, `host/win32.c`, `host/net_posix.c`, `host/net_win32.c` | All. The user folder gets its own name in the pure build (`cm0102-pure`), so saves and the settings file do not mix with Bosman Edition. |
| `advapi32.c`, `com.c`, `ddraw.c`, `dsound.c`, `kernel32.c`, `locale.c`, `seh.c`, `folder_names.c` | All: the Windows imports and the path cache. |
| `keys.c` | All. It only reads game memory, for the script waits (tests) and user32.c. |
| `other_exe_guards.c` | 0x5ef270, behind `RECOMP_PURE_MOD_GUARDS` (mod error handling; default ON, OFF is strict GS behaviour). |
| `crt.c` | 0x94ab50 memcpy and 0x94f0f0 memmove (required). qsort 0x945333 and ftol 0x945640 move to `crt_fast.c`. |
| `files.c` | Path mapping, user folder overlay, handles, finds, the CD drive. The kept-file wraps move to `files_keep.c`; data set swap, intro logo swap and save backups are off. |
| `user32.c` | Window, queue, wndproc, cursors, idle sleep and press pacing (wraps 0x90cfc0, 0x55f620, 0x561f10). The feature calls go to stubs or `#ifndef RECOMP_PURE`. |
| `net.c` | WinSock imports and 0x8aee20 (required). EnumPrintersA gives 0 printers; no lobby install. |
| `net_core.c` | The socket layer with `nc_classic = 1` (no BOSMAN join check, no control lines, no relay hooks). |
| `options.c` | The reader, with the host options sound, sharp_picture, remember_window, save_folder only. |
| `waits.c` | The script waits and the wrap 0x5e8290 as a box counter; no skip of the CD Not Required box or of Database..cpp 7784. |
| `testrun.c` | The env-only same-save hooks 0x5cde40, 0x932e10, 0x9326e0; no feature calls. |
| `names.c` | Only `win_cursor_shape`, moved out (the three wraps go). |
| `display.c` | Only `win_read_settings`, moved to the pure settings reader with a fixed 800x600. |

### 1.2 Every file

| File | Verdict | Wraps | Wrap addresses (R: = RT_REPLACE) | Why |
|---|---|---|---|---|
| `rt.c` | KEEP | 0 | - | Flat 4 GB memory, PE load (all raw bytes of a section, so the GS caves past .text vsize 0x9660e5 load), call cache, x87, `rt_ret_flags`. Holds `rt_screen_w/h` (stays 800x600). |
| `heap.c` | KEEP | 0 | - | CRT heap inside flat memory (HeapAlloc etc.). The zone (RT_ZONE_BASE) is used only by playersearch.c, so it stays idle. |
| `host/link.c` | DROP | 0 | - | cm0102:// URL handler of invite links (online play). |
| `host/link_pass.c` | DROP | 0 | - | Passes a cm0102:// link to the running copy (online play). main.c/user32.c call it: guard or stub. |
| `host/net_posix.c` | KEEP | 0 | - | Host sockets for WinSock (net_core.c). |
| `host/net_win32.c` | KEEP | 0 | - | Same for Windows. |
| `host/posix.c` | KEEP | 0 | - | Host layer (mmap, files, stat, user folder, stack). Pure: user folder name `cm0102-pure` (compile definition). |
| `host/win32.c` | KEEP | 0 | - | Same for Windows (mingw). |
| `win/advapi32.c` | KEEP | 0 | - | Registry key Location read by WinMain. |
| `win/assistant.c` | DROP | 2 | 0x8040a0, 0x4671f0 | Feature/UI: Assistant drop-down on the squad screen (#12). |
| `win/attr_focus.c` | DROP | 0 | - | Feature/UI: Profile attribute focus overlay. |
| `win/best_xi.c` | DROP | 0 | - | Feature/UI: Best XI tab of Team views. |
| `win/call_up_news.c` | DROP | 3 | 0x76e3b0, 0x6e2000, 0x76e0b0 | Fix that changes results: duplicate players in call-up news (box). Changes game results/news. |
| `win/caps_wide.c` | DROP | 0 | - | Fix that changes results: Caps above 255 (store); with caps_wide.py INSNS. |
| `win/caps_wide_game.c` | DROP | 1 | 0x86cc50 | Fix that changes results: Caps above 255 in the game. |
| `win/columns.c` | DROP | 8 | 0x8aadb0, 0x899ea0, 0x722ed0, 0x723350, 0x62c590, 0x8aafd0, +2 more | Feature/UI: Attribute colours, match columns, condition/morale colours (#19, #23, #29). |
| `win/com.c` | KEEP | 0 | - | COM vtables for DirectDraw/DirectSound objects. |
| `win/commentary.c` | DROP | 3 | 0x5fcff0, 0x6b55c0, 0x6d7b00 | Feature/UI: Fastest commentary speed (#31). |
| `win/compare.c` | DROP | 0 | - | Feature/UI: Player comparison polygon (#22). |
| `win/compare_layout.c` | DROP | 0 | - | Feature/UI: Layout of the comparison. |
| `win/compare_screen.c` | DROP | 1 | 0x876520 | Feature/UI: Original compare screen rebuilt with the polygon. |
| `win/crt.c` | SPLIT | 4 | R:0x94ab50, R:0x94f0f0, 0x945333, 0x945640 | Keep: RT_REPLACE 0x94ab50 memcpy, 0x94f0f0 memmove (jump tables the recompiler cannot follow: required). Move out: 0x945333 qsort (host sort of history compare 0x7c6d40) and 0x945640 ftol (host float to int) with their self-tests -> crt_fast.c (optional fast set). |
| `win/database.c` | DROP | 4 | 0x803f30, 0x803f80, 0x5ed300, 0x81bd70 | Feature/UI: Season lines / menu B of the Setup Game screen, data set choice (#39). |
| `win/dbfolders.c` | DROP | 0 | - | Feature/UI: Custom data set folders (Databases/). files.c references dbfolders_path: stub. |
| `win/ddraw.c` | KEEP | 0 | - | DirectDraw 1 over SDL (surfaces in flat memory). Optional pure change: honour SetCooperativeLevel 0x13 (full screen) / `-windowed`. |
| `win/discipline_ban.c` | DROP | 0 | - | Fix that changes results: Avoids the box discipline..cpp 1149 (with discipline_ban.py INSNS). |
| `win/display.c` | SPLIT | 7 | 0x55fba0, 0x4aeaf0, 0x55f990, 0x800890, 0x5e5ad0, 0x5e40d0, +1 more | Keep only win_read_settings (moved to the pure settings reader, fixed 800x600). Drop widescreen wraps 0x55fba0 area_create, 0x4aeaf0 comp_text, 0x55f990 widget_create (also calls columns/foreign/holiday/options/commentary hooks), 0x800890 widget_set_rect, 0x5e5ad0 text_width, 0x5e40d0 picture_load and RT_REPLACE 0x5e76f0 progress_box (a re-implementation: the original box is recompiled instead). |
| `win/display_report.c` | DROP | 0 | - | Feature/UI: Display report file and Ctrl+Shift+D key (support tool). |
| `win/draw.c` | DROP | 0 | - | Feature/UI: Runtime drawing for Team views and other runtime screens. |
| `win/dsound.c` | KEEP | 1 | 0x84cd10 | DirectSound over SDL audio. Wrap 0x84cd10 sound_load only names the voice for the log. Uses option `sound` (host mute). |
| `win/engine_fit.c` | DROP | 0 | - | Feature/UI: Engine fit model for tactic assistant / attribute focus. |
| `win/euro_finals.c` | DROP | 0 | - | Fix that changes results: Euro finals with fewer teams than places. |
| `win/files.c` | SPLIT | 3 | 0x7c1350, 0x5aff00, 0x7bfd50 | Keep: Windows path mapping, user-folder overlay of writes, handles, finds, CD drive D:, memory of GetLastError. Remove: data set swap (option database, dbfolders), intro logo swap (bosman_logo.rgn), save backups, the kept-file wraps 0x7c1350 keep_files_archive, 0x5aff00 keep_files_fog, 0x7bfd50 keep_files_histories (I/O speed; GS changed 0x7bfd50 at 0x7bfda0..0x7bfe08) -> move to files_keep.c (optional fast set). |
| `win/fixture_season_end.c` | DROP | 4 | 0x5ab510, 0x5abc30, 0x7861e0, 0x5aac70 | Fix that changes results: O288: moved match before season change. |
| `win/folder_names.c` | KEEP | 0 | - | Case-insensitive path lookup cache for files.c (path mapping). |
| `win/foreign.c` | DROP | 0 | - | Feature/UI: Foreign player colour (#47). |
| `win/game_list.c` | DROP | 0 | - | Feature/UI: Game list of 50 network games (with game_list.py patches). |
| `win/groups.c` | DROP | 0 | - | Feature/UI: Attribute groups on the profile (#43); target of attribute_groups.py PATCHES. |
| `win/groups_layout.c` | DROP | 0 | - | Feature/UI: Layout of attribute groups. |
| `win/holiday.c` | DROP | 2 | 0x5fdd30, 0x5fdc30 | Feature/UI: Holiday hold: faster_days (default on) removes the 2000 ms hold. |
| `win/holiday_next.c` | DROP | 2 | 0x7615d0, 0x5fd2f0 | Feature/UI: Holiday until next match (#30). |
| `win/hot_loops.c` | DROP | 21 | 0x7ae350, 0x53a610, 0x600a50, 0x69ba50, 0x7a5380, 0x7a56f0, +15 more | Speed-up: Host copies of hot loops (same results by design, Q152). Not needed to run; GS changed 0x7a5380 (PLAYER_REGEN ctor) so the index assumptions are unverified for GS. Optional fast set after RECOMP_HOT=check. |
| `win/injury_init.c` | DROP | 2 | 0x62cf70, 0x62d250 | Fix that changes results: injury records at a new game. |
| `win/instr_advice.c` | DROP | 0 | - | Feature/UI: Player instruction texts for the tactic assistant. |
| `win/invite.c` | DROP | 0 | - | Online play (0.7.0): Invite links. |
| `win/kernel32.c` | KEEP | 0 | - | KERNEL32: version, heap, time, code pages, process. |
| `win/keys.c` | KEEP | 0 | - | Read-only helpers: where on the screen a key would click; used by user32.c (shortcuts) and waits.c (script waits). No game writes. |
| `win/league_load.c` | DROP | 0 | - | Fix that changes results: Avoids the box league_stage.cpp 533 (with league_load.py INSNS). |
| `win/loan_release.c` | DROP | 3 | 0x690890, 0x4d0b50, 0x4d07e0 | Fix that changes results: O358: loan club takes a staff job. |
| `win/lobby.c` | DROP | 0 | - | Online play (0.7.0): Online lobby client. |
| `win/lobby_http.c` | DROP | 0 | - | Online play (0.7.0): Lobby HTTP. |
| `win/lobby_rows.c` | DROP | 0 | - | Online play (0.7.0): Lobby rows in the game list. |
| `win/locale.c` | KEEP | 0 | - | Code page imports of the CRT start. |
| `win/main.c` | SPLIT | 0 | - | Keep: game folder, image name, user folder, command line, SDL init, TIB, entry 0x947a13. Remove: host_link_pass/listen, season_*_init (6 calls), invite_register/open, qsort6 self-test. `win_read_settings` comes from the pure settings reader. |
| `win/match_day_place.c` | DROP | 1 | 0x923630 | Fix that changes results: weather postponement keeps its place (with match_day.py INSNS). |
| `win/menu_rows.c` | DROP | 2 | 0x415600, 0x415640 | Feature/UI: Competitions menu limited to 27 rows (O259, fix for Bosman season data). |
| `win/names.c` | SPLIT | 3 | 0x55f7c0, 0x5ee590, 0x5e6d80 | Keep only win_cursor_shape (system cursors for cursor resources 0x65/0x67/0x69), moved to user32.c or cursors.c. Drop wraps 0x55f7c0 display_reset, 0x5ee590 widget_draw, 0x5e6d80 text_box: 0x5e6d80 measures text through 0x5e5ad0 even with clickable_names off, which changes the text engine's heap use (comment in names.c, Q152). |
| `win/net.c` | SPLIT | 1 | R:0x8aee20 | Keep: WSOCK32 imports, RT_REPLACE 0x8aee20 scan_adapter_addresses (the original runs ipconfig through system(); required). Change: EnumPrintersA answers 0 printers (no printer, original label Printer) since print_pdf.c goes; no net_lobby_install at WSAStartup. |
| `win/net_core.c` | SPLIT | 0 | - | Keep the socket layer. Bosman join check (BOSMAN HELLO/VERSION/PASSWORD), PING/KICK/QUIT control lines and relay route hooks stay dormant: pure fixes `nc_classic = 1` and installs no hooks. |
| `win/net_errors.c` | DROP | 0 | - | Online play (0.7.0): Texts of online failures. |
| `win/net_lobby.c` | DROP | 1 | 0x591840 | Online play (0.7.0): Online games in the game list; wraps confirm_push. |
| `win/net_password.c` | DROP | 1 | 0x81fbd0 | Online play (0.7.0): Join password box. |
| `win/net_session.c` | DROP | 6 | 0x7fdc00, 0x81ef70, 0x7fc7e0, 0x77af20, 0x564080, 0x820950 | Online play (0.7.0): Drop in/out, host quit, net traces. |
| `win/net_test.c` | DROP | 0 | - | Online play (0.7.0): Connection test. |
| `win/offers.c` | DROP | 2 | 0x8be300, 0x8bed60 | Feature/UI: no_ai_offers (default on): computer clubs make no offers for human players' staff. Changes game results. |
| `win/options.c` | SPLIT | 0 | - | Keep the settings reader for host options only: sound, sharp_picture, remember_window, save_folder. Every game option is fixed (display classic, all features off, database 3.9.68 = the game's own Data, network_classic on, online_play off) and not written to the file. |
| `win/options_screen.c` | DROP | 2 | 0x58f7c0, 0x58ff80 | Feature/UI: Bosman Edition Options box; wraps the file dialog. |
| `win/original_faults.c` | DROP | 4 | 0x5cc850, 0x53ab90, 0x63b300, 0x598800 | Fix that changes results: Fixes of original faults in long games (managers, money, age, Olympics, Irish super cup, NSL, holiday offers, call-ups). |
| `win/other_exe_guards.c` | KEEP | 1 | 0x5ef270 | Mod error handling (optional, user's choice): 0x5ef270 skips the assert box hall_of_fame.cpp 255 for a NULL manager. Switch RECOMP_PURE_MOD_GUARDS (default ON); OFF for strict GS behaviour. |
| `win/pdf.c` | DROP | 0 | - | Feature/UI: PDF writer for printouts. |
| `win/picker.c` | DROP | 1 | 0x62c680 | Feature/UI: Assistant picker; its daily_update wrap marks extra players. |
| `win/pitch2d.c` | DROP | 5 | 0x71c270, 0x718e90, 0x6d6f70, 0x6d78b0, 0x6b98c0 | Feature/UI: 2D match view. |
| `win/pitch2d_ghost.c` | DROP | 0 | - | Feature/UI: 2D view for network joiners. |
| `win/pitch2d_net.c` | DROP | 0 | - | Feature/UI: 2D view frames over the network. |
| `win/playersearch.c` | DROP | 2 | 0x7af160, 0x808690 | Feature/UI: full_player_search; target of the FPS INSNS in widescreen.py. |
| `win/print_pdf.c` | DROP | 4 | 0x823950, 0x7d7c80, 0x7d4460, R:0x84c830 | Feature/UI: Print to PDF; renames Printer to PDF in Game Settings. |
| `win/qsort6.c` | DROP | 0 | - | Speed-up: Host qsort for the history compare 0x7c6d40 (speed). Optional fast set. |
| `win/qsort6_insert.c` | DROP | 0 | - | Speed-up: Insert shortcut for 0x7c6a30's re-sort; GS changed 0x7c6a30 (0x7c6bdb). Optional fast set only after RECOMP_QSORT=check. |
| `win/relay.c` | DROP | 0 | - | Online play (0.7.0): Relay joins. |
| `win/save_parts.c` | DROP | 3 | 0x933610, 0x933320, 0x933860 | Fix that changes results: Merges save parts across seasons (999-part limit of zopen 0x9326e0). Changes the save container. |
| `win/savename.c` | DROP | 1 | 0x58f500 | Feature/UI: Save name suggestion Club YYYY-MM-DD (#34). |
| `win/screen_sweep.c` | DROP | 2 | 0x48fcd0, 0x498a30 | Test tooling: Test switch RECOMP_SCREEN_SWEEP. |
| `win/season.c` | DROP | 5 | 0x8395b0, 0x82e430, 0x82a9c0, 0x828110, 0x82ff40 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_arg_second.c` | DROP | 1 | 0x407cd0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_arg_zones.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_arg_zones_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_bel_second.c` | DROP | 6 | 0x420680, 0x422f70, 0x420230, 0x423880, 0x423ba0, 0x41ee80 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_bra_names.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_bra_states.c` | DROP | 7 | 0x435d80, 0x436d90, 0x430ef0, 0x435640, 0x4366f0, 0x4307b0, +1 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_bra_states_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_change.c` | DROP | 6 | 0x60efd0, 0x77bc80, 0x782b70, 0x784eb0, 0x784100, 0x5d5ae0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_club_cups.c` | DROP | 7 | 0x92b8b0, 0x92b770, 0x4c6430, 0x4c11a0, 0x4c0f00, 0x40b950, +1 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_club_editions.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_clubs.c` | DROP | 1 | 0x524d70 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_coeffs.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_coeffs_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_comps.c` | DROP | 6 | 0x528540, 0x5315a0, 0x528080, 0x601a40, 0x5339a0, 0x544fc0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_breaks.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_entrants.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_groups.c` | DROP | 8 | 0x7efcb0, 0x56ade0, 0x519890, 0x56bab0, 0x56bc50, 0x56c010, +2 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_places.c` | DROP | 3 | 0x636a80, 0x638e30, 0x7c8550 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_round_setup.c` | DROP | 1 | 0x51c800 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cup_third_place.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cups.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cups_more.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_cups_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_dates.c` | DROP | 2 | 0x524d50, 0x81ce00 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_dates_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_den_second.c` | DROP | 1 | 0x553cb0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_divisions.c` | DROP | 22 | 0x5dcef0, 0x5dd9f0, 0x5ddc50, 0x5de130, 0x5ddff0, 0x5db6c0, +16 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_divisions_ita.c` | DROP | 20 | 0x64ad80, 0x64ef30, 0x6531a0, 0x657660, 0x642410, 0x6421c0, +14 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_esp_second.c` | DROP | 3 | 0x540a50, 0x850970, 0x7d0320 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_fifa_days_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_fin_second.c` | DROP | 4 | 0x594080, 0x594610, 0x596110, 0x595f00 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_fra_cfa.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_fra_second.c` | DROP | 1 | 0x5bc780 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_friendly_dates.c` | DROP | 1 | 0x5cc510 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_gold_cup.c` | DROP | 2 | 0x76d940, 0x57a500 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_history.c` | DROP | 2 | 0x4afce0, 0x4afd80 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_history_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl.c` | DROP | 25 | 0x5f9970, 0x5fab70, 0x799e30, 0x92f230, 0x57c1d0, 0x92e740, +19 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_copa.c` | DROP | 5 | 0x5e1cd0, 0x5e2340, 0x5e2500, 0x40f590, 0x5e18a0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_cups.c` | DROP | 7 | 0x40f8a0, 0x4027d0, 0x4103a0, 0x4029c0, 0x410560, 0x402090, +1 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_euro.c` | DROP | 6 | 0x57c320, 0x57c710, 0x57c9f0, 0x57cc30, 0x57bb40, 0x76c120 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_euroq.c` | DROP | 2 | 0x57ed10, 0x57ec60 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_marks.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_ofc.c` | DROP | 6 | 0x7999d0, 0x799300, 0x799760, 0x799a60, 0x79a320, 0x79a490 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_qual.c` | DROP | 3 | 0x920590, 0x914de0, 0x911f00 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_rows.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_rules.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_intl_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_ita_second.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_club_world.c` | DROP | 15 | 0x929140, 0x92b4b0, 0x632080, 0x4c16f0, 0x4c46c0, 0x40aae0, +9 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_cup_breaks.c` | DROP | 31 | 0x420ef0, 0x4259a0, 0x5bc980, 0x5dc0e0, 0x5ec040, 0x5f8820, +25 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_cups.c` | DROP | 14 | 0x56f320, 0x56c570, 0x570ec0, 0x7ed5d0, 0x41d310, 0x5ba3f0, +8 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_names.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_nation.c` | DROP | 3 | 0x8cf6b0, 0x8c7560, 0x8c7950 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_kind_subs.c` | DROP | 4 | 0x48f2d0, 0x4124e0, 0x5bb100, 0x5ea3d0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_league_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_lng.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_load.c` | DROP | 1 | 0x687b10 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_load_check.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_loan_keepers.c` | DROP | 2 | 0x8c2180, 0x53c590 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_match_grid.c` | DROP | 4 | 0x6f46b0, 0x6b7f20, 0x6be520, 0x6be710 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_mls.c` | DROP | 2 | 0x909ec0, 0x90a000 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_names.c` | DROP | 1 | 0x8386f0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nation.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nation_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_national_fill.c` | DROP | 1 | 0x76bab0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_national_link.c` | DROP | 1 | 0x5cb9e0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_ned_second.c` | DROP | 1 | 0x5f6720 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_new_cups.c` | DROP | 2 | 0x51c410, 0x51e220 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl.c` | DROP | 6 | 0x57f600, 0x57dab0, 0x57d9d0, 0x57f920, 0x57fa10, 0x669ae0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl_euro.c` | DROP | 2 | 0x57d190, 0x57ef50 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl_rules.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl_stats.c` | DROP | 4 | 0x7c3920, 0x48dd70, 0x7c0d70, 0x7c5d80 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nl_wc.c` | DROP | 3 | 0x9185c0, 0x919910, 0x91def0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_nor_second.c` | DROP | 2 | 0x792960, 0x790e20 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_pick_rotation.c` | DROP | 2 | 0x6dbc50, 0x5acbe0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_playoff_winners.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_playoffs.c` | DROP | 2 | 0x51a150, 0x686940 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_pol_playoff.c` | DROP | 2 | 0x7cb4a0, 0x7cc1c0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_records.c` | DROP | 4 | 0x5267c0, 0x90dae0, 0x90d2f0, 0x6db500 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_report.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_round_names.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_round_names_game.c` | DROP | 10 | 0x4b4850, 0x4bfa30, 0x491380, 0x492980, 0x493ee0, 0x4947a0, +4 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_round_names_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_rules.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_rus_second.c` | DROP | 1 | 0x7ebe20 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_screen.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_second_teams.c` | DROP | 2 | 0x684cd0, 0x689c20 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_size_wraps.c` | DROP | 56 | 0x405670, 0x411ce0, 0x41e9e0, 0x41fea0, 0x42a5a0, 0x42cb70, +50 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_sizes.c` | DROP | 2 | 0x5bd160, 0x689c80 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_starts.c` | DROP | 174 | 0x401d20, 0x405720, 0x407f00, 0x40b700, 0x40d5b0, 0x40f720, +168 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_subs_rule.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_super_cups.c` | DROP | 4 | 0x65fa60, 0x858aa0, 0x65f920, 0x858960 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_titles.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_tur_groups.c` | DROP | 15 | 0x8fddc0, 0x900780, 0x900460, 0x8ff7e0, 0x901950, 0x901800, +9 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa.c` | DROP | 7 | 0x51f2f0, 0x583c50, 0x5851d0, 0x586900, 0x586c00, 0x584550, +1 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_cup.c` | DROP | 8 | 0x9025c0, 0x5a8f60, 0x51fc00, 0x519a90, 0x9030e0, 0x903120, +2 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_dates.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_dates_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_days.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_ko_lookup.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_league.c` | DROP | 1 | 0x6835c0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_league_draw.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_lookup.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_qual.c` | DROP | 10 | 0x584fa0, 0x584990, 0x518790, 0x51d9f0, 0x51f890, 0x6336c0, +4 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_seeding.c` | DROP | 4 | 0x904210, 0x904580, 0x904e30, 0x904040 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_super_cup.c` | DROP | 1 | 0x57a3c0 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_uefa_table.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_wc48.c` | DROP | 5 | 0x92da40, 0x92e940, 0x92f680, 0x92f9e0, 0x92d770 | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_wc48_thirds.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_wcq26.c` | DROP | 12 | 0x920d10, 0x920eb0, 0x913f60, 0x91fa80, 0x919e30, 0x918200, +6 more | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_wcq26_places.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/season_years.c` | DROP | 0 | - | Season engine (0.6.0+): competitions, rules, dates or names of other seasons. Off in a mod build only by detection (season.c YEAR_PUSH 0x413385), but its wraps still sit on the game's functions. |
| `win/seasons_db.c` | DROP | 0 | - | Season engine (0.6.0+): season databases of the download. |
| `win/seasons_table.c` | DROP | 0 | - | Season engine (0.6.0+): season databases of the download. |
| `win/seasons_zip.c` | DROP | 0 | - | Season engine (0.6.0+): season databases of the download. |
| `win/secure.c` | DROP | 0 | - | Online play (0.7.0): TLS (mbedTLS). |
| `win/seh.c` | KEEP | 0 | - | RaiseException / RtlUnwind over the fs:[0] chain (C++ throw, longjmp). |
| `win/squad_log.c` | DROP | 0 | - | Test tooling: Test log RECOMP_SQUAD_LOG. |
| `win/staff_reserve.c` | DROP | 1 | 0x527240 | Fix that changes results: Bigger reserve of blank staff rows (with staff_reserve.py PATCHES). |
| `win/tactic_assistant.c` | DROP | 1 | 0x89f710 | Feature/UI: Tactics screen assistant. |
| `win/tactics.c` | DROP | 0 | - | Feature/UI: Formation list for Best XI. |
| `win/testrun.c` | SPLIT | 3 | 0x5cde40, 0x932e10, 0x9326e0 | Keep the env-only test hooks (RECOMP_SAVE_AFTER_DAYS same-save runs): 0x5cde40 human_turn, 0x932e10 save_write, 0x9326e0 save_open (no effect without the env). Remove the feature calls in human_turn (holiday_next, net_session, season logs, screen sweep, picker check, progress log). |
| `win/tier_a.c` | DROP | 10 | 0x8c5880, 0x83a730, 0x84a020, 0x839e60, 0x83a780, 0x842c00, +4 more | Test tooling: Test switch RECOMP_TIER_A (wraps run the original when off). |
| `win/transfer_log.c` | DROP | 7 | 0x8c0080, 0x8bf680, 0x8c8090, 0x8c0660, 0x8bfa30, 0x8c9390, +1 more | Test tooling: Test switches RECOMP_TRANSFER_LOG. |
| `win/user32.c` | SPLIT | 3 | 0x90cfc0, 0x55f620, 0x561f10 | Keep: window, message queue, wndproc, cursors, message box imports, scaling of the 800x600 picture, idle sleep and press pacing in the wraps 0x90cfc0 game_random (work note only, hook NULL), 0x55f620 input_poll, 0x561f10 scrollbar_test. Remove: options box poll hook, clickable names, 2D view (F2), tactic assistant, attribute focus overlays, display report key, invite links, net_session quit, space_to_continue / Back / Escape shortcuts. Window title not "Bosman Edition". |
| `win/views.c` | DROP | 0 | - | Feature/UI: Team views screen. |
| `win/waits.c` | SPLIT | 1 | 0x5e8290 | Keep: script waits and the wrap 0x5e8290 message_box (box count). Remove the skips of the CD Not Required box (sites 0x82a98b, 0x82e400) and Database..cpp 7784 (site 0x5358b7, which GS itself changed); mod_error_box follows RECOMP_PURE_MOD_GUARDS. States options/season/setup-extras need stubs (build fn 0). |
| `win/websocket.c` | DROP | 0 | - | Online play (0.7.0): WebSocket client. |
| `win/youth_pool.c` | DROP | 2 | 0x7a65d0, 0x7abac0 | Fix that changes results: youth pool of every nation. |
| `win/youth_pool_rule.c` | DROP | 0 | - | Fix that changes results: Youth pool rule helper. |

## 2. Build-time patches in tools/recomp

The translator applies four lists while it writes C (`tools/recomp/translate.py`): `PATCHES` (a constant of an
instruction becomes a C expression), `INSNS` (an instruction becomes C code), `GUARDS` (a NULL test before an
instruction, crashguards.py) and `SITES` (a check that an instruction is a given call; it only emits the constant
`rt_site_<name>` in table.c). `TRUE_WIDTH` only emits the table `rt_true_width_returns`. widescreen.py gathers
PATCHES and INSNS from the other modules. With `RECOMP_ANY_EXE` a site whose instruction text differs from the
original is skipped with a warning instead of stopping the build (so in GS a patch applies wherever GS kept the
original bytes, which is every site but 0x5358b7).

| Module | Entries | Changes the game? | Stripped by RECOMP_ANY_EXE? | Pure mode |
|---|---|---|---|---|
| widescreen.py, screen size PATCHES (0x402B7C .. 0x8A26F6) | 42 P | Screen size; equal to the original at 800x600 | No | Strip |
| widescreen.py, BOX_Y message box rows (0x5E832C .. 0x5E883B) | 31 P | Same; `+ (rt_screen_h - 600)/2` is 0 at 600 | No | Strip |
| widescreen.py, circle row INSNS (0x5E7B7D .. 0x5E7EBB) | 8 I | Same; `y*25/25*800` equals `y*25<<5` | No | Strip |
| widescreen.py, TRUE_WIDTH (0x561E60 ..) | 12 | No (table only, read by display.c) | No | Leave or strip; unused |
| widescreen.py, euro.cfg loop fix 0x905A4C | 1 I | Yes (ends an endless loop) | Yes | Strip (already) |
| widescreen.py, full player search INSNS 0x7AFC8D, 0x7AFC9D, 0x7AFCDF, 0x7AFBB3, 0x7AFDDA, 0x7AFE5E, 0x7AFE6B, 0x7AF467 | 8 I | Yes with the option on; always calls into playersearch.c | **No** | **Strip** (playersearch.c is dropped: link error otherwise) |
| attribute_groups.py 0x87A81E, 0x87A85B, 0x87ACB5 | 3 P | Profile layout; always calls into groups.c | **No** | **Strip** (groups.c is dropped: link error otherwise) |
| seasons.py | 173 P, 72 I | Yes (year constants) | Yes | Strip |
| staff_reserve.py | 7 P | Yes | Yes | Strip |
| uefa.py | 4 P | Yes | Yes | Strip |
| game_list.py | 24 P | Yes (50 network games) | Yes | Strip |
| league_sizes.py | 5 P, 124 I | Yes | Yes | Strip |
| new_divisions.py | 7 P, 20 I | Yes | Yes | Strip |
| tur_groups.py | 5 P, 1 I | Yes | Yes | Strip |
| league_load.py | 1 I | Yes (box fix) | Yes | Strip |
| discipline_ban.py | 5 I | Yes (box fix) | Yes | Strip |
| oceania_entry.py | 2 I | Yes | Yes | Strip |
| save_size.py | 3 I | Yes (saves above 2 GB) | Yes | Strip |
| original_faults.py | 43 I | Yes | Yes | Strip |
| caps_wide.py | 43 I | Yes | Yes | Strip |
| match_day.py | 2 I | Yes | Yes | Strip |
| crashguards.py GUARDS (0x4AEB0F, 0x4B07BA, 0x48CE46, 0x84AEBB, 0x85D8B8, 0x8E7BEF, 0x8E8827, 0x85A556, 0x86D609, 0x8C94CA, 0x8C3CAD, 0x8C3E16) | 12 | Only when a pointer is NULL, where the original faults | **No** (all 12 are in the GS gen code) | **Strip** |
| callsites.py SITES | 29 | No (constants only) | Mismatch is a warning | Keep: testrun.c reads `rt_site_index_pad` |
| callbacks.py CALLBACKS | 144 entries | No (a build check of rt_callback addresses) | Printed, not fatal | Keep (reads files in win/ by name; still present) |

Totals: with no switch 301 PATCHES and 333 INSNS; with `RECOMP_ANY_EXE` 76 PATCHES and 16 INSNS remain (checked by
importing widescreen.py with the variable set); with `RECOMP_PURE` none.

The translator fixes for the caves stay as they are (all under `RECOMP_ANY_EXE`): `F = rt_ret_flags` after each
call and `rt_ret_flags = F` at each ret (translate.py `i_call`, `i_ret`), pushed return addresses
(`push <ret>; jmp <code>`, analysis.py and translate.py `i_jmp`/`i_ret`), `.text` up to its raw size (pe.py),
the SHA-256 check off (pe.py), `RECOMP_EXTRA_ENTRIES` (recomp.py), the `o_<addr>` stubs for wraps of functions the
mod lacks (recomp.py; none in the pure build, since the only one is season_starts.c 0x925cf0), and the raw-size
section load (rt.c). The GS builds used `RECOMP_EXTRA_ENTRIES=0x602762` (table.c of build-gs and build-gs-win);
`/home/claude/gsmod/extra_entries.txt` also lists 0x94a476, 0x94a490, 0x94a4f9, which are not in either table.

Generator change for pure mode: at the end of widescreen.py, `if RECOMP_PURE: PATCHES.clear(); INSNS.clear()`
(TRUE_WIDTH may stay), and in crashguards.py `GUARDS = {}` under the same test. translate.py and recomp.py then
need no change: the "lost" checks compare against empty sets. `RECOMP_PURE` is independent of `RECOMP_ANY_EXE`, so
the same mode also gives a pure build of the original 3.9.68.

Other build steps that the pure build leaves out: `tools/seasons/make_comp_classes.py` (comp_classes.c),
`make_rules.py`, `make_names.py`, `make_clubs.py`, `make_club_records.py` (target `seasons_rules`),
`make_history_table.py --check` (target `season_history_check`), `src/cm3/key_comp_names.c` and
`src/cm3/key_ids_table.c` (only season_load_check.c needs them), the tests season_starts, season_size_wraps,
cup_list_clear and qsort6, and mbedTLS (FetchContent, only secure.c and websocket.c use it).

## 3. Start and settings in the pure build

**main.c.** The same game folder search and `--game`; the image is `CM0102_IMAGE_NAME` with the fallback
cm0102.exe; the user folder is the pure one (`host_user_dir` with a compile definition for the folder name, for
example `cm0102-pure`; `RECOMP_USER_DIR` still wins). No `host_link_pass`/`host_link_listen`, no
`season_init`/`season_rules_init`/`season_names_init`/`season_clubs_init`/`season_records_init`/`season_report_init`,
no `invite_register`/`invite_open`; an argument `cm0102:...` is passed through like any other. The command line
reaches the game unchanged, so the original's own `-windowed` (0x5d7973) works. No qsort self-test unless the fast
set is in. Then `rt_init`, the TIB at `RT_FS_BASE`, the stack, `f_00947a13`.

**Settings.** The pure settings reader (`pure/settings.c`, from `win_read_settings` of display.c and options.c
with `RECOMP_PURE`) sets `rt_screen_w = 800`, `rt_screen_h = 600` and `nc_classic = 1` without reading any option.
The settings file holds four host options only: `sound` (mute; the game's own Sound setting applies as well),
`sharp_picture` (how the 800x600 picture is scaled to the window), `remember_window` (window.txt) and `save_folder`.
Every other getter gives the pure value: display classic, database 3.9.68 (the game's own Data, no swap), season
2001/02, changing_rules off, online_play off, network_classic on, and every feature switch off. Missing lines are
written only for the four host options.

**Intro.** The game's own pictures: files.c does not swap `Data/logo.rgn` for `Data/bosman_logo.rgn`
(`intro_logo_swap`). Nothing else touches the intro.

**Start screen and settings screen.** Setup Game (build 0x81bab0) is the original menu of 9 items: database.c is
dropped, so no season strip, no database buttons and no sub-heading change (wraps 0x803f30, 0x803f80, 0x5ed300,
0x81bd70). There is no Bosman Edition Options item (options_screen.c, site 0x760602) and no options box. Game
Settings (0x823950) is the original one: print_pdf.c is dropped (wrap 0x823950), so Print To says Printer, and
net.c's EnumPrintersA answers 0 printers, so the default is the one the original takes on a computer with no
printer. The print function 0x84c830 is then recompiled instead of replaced; its GDI calls fail as before
(net.c stubs).

**CD check.** Keep the CD drive emulation of files.c (D:\ is the folder of the exe, `host_cd_drive`,
GetLogicalDriveStringsA, GetDriveTypeA): the original needs it, and it does no harm to GS. GS Mod changed bytes in
create_game 0x828110 (0x82818e, 0x82819f) and load_game 0x82a9c0 (0x82aaa4, 0x82aab5), next to the CD search at
0x82819b, so the mod has its own CD handling. The pure build shows whatever box the mod's code reaches; it does not
skip "CD Not Required" (waits.c `cd_box`).

**Display.** Classic mode only, 800x600: no widescreen patch, no area/widget scaling, no picture scaling, the
original progress box. The SDL window shows the 800x600 surface scaled to the window (user32.c, winscale.h);
full screen asks the screen for an 800x600 mode when it lists one (`full_screen_on`). The window title is
"CM 01/02 (GS Mod, pure)" or the image name, not "Bosman Edition". Today the runtime ignores the game's
SetCooperativeLevel (ddraw.c returns 0) and opens a window. To start as the original does, the pure ddraw.c can
take flags 0x13 (FULLSCREEN, ALLOWREBOOT, EXCLUSIVE, import inventory 2.1) as "full screen 800x600" and 8 (NORMAL,
the `-windowed` path) as a window. One host key (F11, Cmd+F on a Mac) switches full screen; it is never posted to
the game. No other shortcut (space to continue, Back, Escape, F2, the display report key).

**Close and quit.** As today: the window close ends the program (`win_quit_now`) without net_session's host save.

## 4. How to build it

### 4.1 CMake

```cmake
option(RECOMP_PURE "Pure build: the exe's own game with the platform layer only" OFF)
option(RECOMP_PURE_MOD_GUARDS "Pure build: skip the mod's assert boxes (other_exe_guards.c, waits.c)" ON)
option(RECOMP_PURE_FAST "Pure build: the speed wraps with the same results (hot loops, qsort, ftol, kept files)" OFF)
set(RECOMP_ANY_EXE "" CACHE STRING "1 for a mod's exe")
set(RECOMP_EXTRA_ENTRIES "" CACHE STRING "entries of a mod's code, for example 0x602762")
```

- Before `FetchContent_Declare(mbedtls)`: `if(NOT RECOMP_PURE)` around it, and around
  `target_link_libraries(cm0102_recomp PRIVATE mbedtls)` and `crypt32` in windows.cmake.
- `RECOMP_WIN`: with `RECOMP_PURE`, a list in place of the glob:
  `advapi32 com crt ddraw dsound files folder_names kernel32 keys locale main net net_core options seh testrun
  user32 waits` from `win/`, plus `other_exe_guards` when `RECOMP_PURE_MOD_GUARDS`, plus `crt_fast files_keep
  hot_loops qsort6 qsort6_insert` when `RECOMP_PURE_FAST`, plus `pure/stubs.c pure/settings.c pure/cursors.c`
  (or `win_cursor_shape` inside user32.c). The same list goes to the generator as `--runtime` (so it sees only the
  kept wraps) and to `add_executable`.
- `RECOMP_HOST` without `host/link.c` and `host/link_pass.c`.
- The generator command through `${CMAKE_COMMAND} -E env RECOMP_PURE=1 RECOMP_ANY_EXE=${RECOMP_ANY_EXE}
  RECOMP_EXTRA_ENTRIES=${RECOMP_EXTRA_ENTRIES}`, so the values are part of the build and not of the shell that
  runs make. Today they come from the environment of `make`, and a change does not run the generator again.
- `target_compile_definitions(cm0102_recomp PRIVATE RECOMP_PURE=1 CM0102_USER_FOLDER="cm0102-pure"
  CM0102_WINDOW_TITLE="...")`, and `RECOMP_PURE_MOD_GUARDS=1` when on.
- Skip with `RECOMP_PURE`: `src/cm3/key_comp_names.c`, `src/cm3/key_ids_table.c`, comp_classes.c, the targets
  `seasons_rules` and `season_history_check`, the tests season_starts, season_size_wraps, cup_list_clear and qsort6
  (unless the fast set), and the product name "CM 01/02: Bosman Edition" in windows.cmake (installer and version.rc).
- Build folders `build-gs-pure` (Linux) and `build-gs-pure-win` (mingw), so the generated C of the two modes
  never mixes.

Example: `cmake -B build-gs-pure -DRECOMP_PURE=ON -DRECOMP_ANY_EXE=1 -DRECOMP_EXTRA_ENTRIES=0x602762
-DCM0102_EXE=/home/claude/gsmod/cm0102_2002.exe "-DCM0102_IMAGE_NAME=cm0102 - DB 2002-03.exe"`.

### 4.2 Source changes (all of them keep the Bosman Edition build the same)

1. Move wraps that the pure build must lose out of kept files (finding 1): crt.c qsort 0x945333 and ftol 0x945640
   with their checks and self-tests to `win/crt_fast.c`; files.c's 0x7c1350, 0x5aff00, 0x7bfd50 to
   `win/files_keep.c` (the closing of kept files at a delete or rename stays in files.c, behind a hook that the
   stub makes a no-op); `win_cursor_shape` out of names.c; `win_read_settings` out of display.c into options.c (or
   a new settings.c) for the Bosman build and `pure/settings.c` for the pure build.
2. `#ifndef RECOMP_PURE` (no wrap line changes): main.c (link, season and invite calls), testrun.c (the feature
   calls in human_turn), waits.c (`cd_box`, `lng_count_box`; `mod_error_box` under `RECOMP_PURE_MOD_GUARDS`),
   files.c (data set swap, `intro_logo_swap`, `save_backup`), net.c (EnumPrintersA 0, no `net_lobby_install`),
   user32.c (title, F2, display report key, space/Back/Escape, invite and link polls, net_session quit),
   options.c (the pure table), host/posix.c and host/win32.c (folder name).
3. `src/recomp_rt/pure/stubs.c` for what is left (next section).
4. tools/recomp: widescreen.py and crashguards.py as in section 2.
5. Optional: ddraw.c SetCooperativeLevel to full screen (section 3).

### 4.3 Symbols that kept files take from dropped files

Measured: every runtime file compiled with the flags of build-gs, `nm` of the 23 kept and split objects, then the
undefined symbols that only dropped objects define (generated `f_`/`o_`/`imp_` names left out). 55 symbols:

| Kept file | Symbols (dropped file) | Pure answer |
|---|---|---|
| main.c | `host_link_listen`, `host_link_pass` (link_pass); `invite_open`, `invite_register` (invite); `season_init`, `season_rules_init`, `season_names_init`, `season_clubs_init`, `season_records_init`, `season_report_init`; `win_read_settings` (display) | `#ifndef`; settings from pure/settings.c |
| testrun.c | `progress_log_end` (display), `holiday_next_turn`, `net_session_turn`, `picker_check_turn` (0), `screen_sweep_turn`, `season_log_turn`, `season_dates_log_turn`, `season_history_log_turn`, `season_report_turn` | `#ifndef` |
| user32.c | `host_link_take` (0); `attr_focus_draw`, `attr_focus_draw_surface`; `display_report_event`, `display_report_key`, `display_report_write` (0); `invite_open`, `invite_poll`; `names_after_poll`, `names_draw`, `names_draw_surface`, `win_cursor_shape` (real); `net_session_defer_quit` (0), `net_session_quit_overdue` (0), `net_session_screen_idle` (0); `options_screen_after_poll`; `pitch2d_active` (0), `pitch2d_draw`, `pitch2d_draw_surface`, `pitch2d_on_match` (0), `pitch2d_test_tick`, `pitch2d_toggle`; `tactic_assistant_active` (0), `tactic_assistant_draw`, `tactic_assistant_draw_surface` | stubs (no-op, 0) |
| waits.c | `setup_extras_build_fn`, `options_screen_build_fn`, `season_screen_build_fn` | stubs returning 0 (those wait states never match) |
| files.c | `dbfolders_path` | stub returning 0 |
| net.c | `net_lobby_install` | `#ifndef` or no-op |
| crt.c | `hot_loops_self_test`, `qsort6`, `qsort6_history_cmp`, `qsort6_strict`, `qsort6_insert`, `qsort6_insert_max_visit` | gone once qsort/ftol move to crt_fast.c |

No dropped file defines an `RT_IMPORT`: all 137 import replacements are in kept files (advapi32 2, ddraw 1, dsound
1, files 23, kernel32 43, locale 6, net 30, seh 4, user32 27). Two `RT_REPLACE` go with dropped files: 0x5e76f0
(progress box, display.c) and 0x84c830 (print job, print_pdf.c); in the pure build both are recompiled from the
exe. No kept file calls a game function by `rt_callback` (checked); testrun.c calls the save 0x82e430 only with
`RECOMP_SAVE_AFTER_DAYS`.

### 4.4 Estimate

| Work | Days |
|---|---|
| CMake option, whitelist, generator env, skipped targets, folder names | 0.5 |
| widescreen.py / crashguards.py pure switch, check of the generated C (no `rt_screen_w`, `rt_groups_`, `rt_full_player_search`, guard lines; table.c with 12 kept wraps) | 0.25 |
| Moves (crt_fast.c, files_keep.c, cursor, settings) and the `#ifndef` parts, Bosman build unchanged (same-save check) | 1.5 |
| pure/stubs.c, pure/settings.c, link on Linux and mingw | 0.5 |
| Full screen from SetCooperativeLevel (optional) | 0.5 |
| Verification (below) | 1 to 2 |
| **Total** | **4 to 6** |

Verification: a new GS game and a holiday through one season with `RECOMP_FIXED_CLOCK=1` twice (same save both
times, `RECOMP_SAVE_AFTER_DAYS`); screen dumps of the intro, Setup Game, Game Settings, a news screen and a match
(`RECOMP_SCRIPT` with `dump`) next to the same screens of GS Mod under Wine (`/home/claude/winegame`); the fast set,
if wanted, with `RECOMP_HOT=check`, `RECOMP_QSORT=check` and `RECOMP_FTOL=check` over a new game with all nations
of the GS data before it is turned on.

## 5. Risks

1. **Wrap lines and `#ifdef`** (finding 1). A wrap guarded by `#ifdef` gives an undefined `f_<addr>` at the link.
   Either move wraps (the plan) or teach `runtime_symbols` to skip `#ifndef RECOMP_PURE` blocks; the move is simpler
   and does not change the generator.
2. **The glob** (finding 2). Pure-only files in `win/` would join the Bosman build. Keep them in `pure/`.
3. **Environment not tracked.** `RECOMP_ANY_EXE` and `RECOMP_EXTRA_ENTRIES` reach the generator through the
   environment of make; switching modes in one build folder keeps stale generated C. Pass them with `cmake -E env`
   and use separate build folders.
4. **Hidden references from generated code.** PATCHES and INSNS name runtime functions (`rt_groups_cells`,
   `rt_groups_table`, `rt_groups_count`, `rt_full_player_search*`). They are in today's GS gen code; without the
   generator switch the pure link fails, or, with stubs, the profile and the player search change.
5. **Needed for a modern host, kept:** the idle sleep (user32.c `idle_rest`, wraps 0x55f620 and 0x90cfc0: the
   original's screen loop uses a full core, 99.6 % measured; the work rule keeps match results, same-save
   checked); the press and scrollbar pacing (wraps 0x55f620 and 0x561f10: on a fast computer one click moved a
   list to its end); memcpy/memmove 0x94ab50/0x94f0f0 (unbounded jump tables); scan_adapter_addresses 0x8aee20
   (the original runs ipconfig with system()); path mapping and the user folder (files.c, folder_names.c);
   `rt_ret_flags` and the pushed returns for the caves. The idle sleep moves the real time of a screen pass by at
   most 1 ms, which the holiday hold (0x762245), the screen timeout (0x7fcc54..0x7fccbf) and the commentary delay
   (0x6d8c70) can see; this is host timing, as a slower or faster PC would give.
6. **Not needed, left out by default:** hot_loops.c, qsort6.c, qsort6_insert.c, ftol, the kept files. They give
   the same results on the original by design, but GS changed functions they rely on (0x7a5380, 0x7c6a30,
   0x7bfd50) and nothing has checked them on GS data. A new game with all nations is slower without them (the
   research of 2026-10-29 measured "Player histories" at 204 s to 260 s with the recompiled qsort on the Mac).
7. **What cannot be 100 %:** the heap is the runtime's (heap.c), not the Windows heap, so block addresses and the
   bytes of uninitialised memory differ from GS on Windows, and code that reads them can differ. Page 0 is mapped
   (the TIB sits at `RT_FS_BASE` = 0), so a NULL access that faults on Windows goes on with whatever is there; with
   the crash guards gone such a game goes on with wrong data instead of stopping. To fault as Windows does, the
   TIB would have to move (for example to 0x7ffde000, as Windows XP has it) and page 0 be protected, with a fault
   handler that stops through `rt_fatal`; that touches rt.h and the Unicorn test, so it is a follow-up, not part
   of this plan. Clocks are the host's. Printing has no printer. The window close ends the program at once.
8. **Mod error handling.** With `RECOMP_PURE_MOD_GUARDS` ON the pure build skips the assert box of 0x5ef270 for a
   NULL manager and the "Error ... .cpp" / "Unable to find" boxes (waits.c `mod_error_box`). The comment in
   other_exe_guards.c says that the box stops a GS game at the first day of a year; whether GS on Windows meets it
   too is not known. OFF gives the boxes.
9. **Saves.** A pure save holds no season part and no merged parts (save_parts.c is dropped: the 999-part limit of
   zopen 0x9326e0 applies again, as in GS). A save made by the current GS build may hold merged parts that the
   pure build cannot read; the separate user folder keeps the two apart.

## Appendix A. Every wrap and replacement by file

- `win/assistant.c` (DROP): 0x8040a0, 0x4671f0
- `win/call_up_news.c` (DROP): 0x76e3b0, 0x6e2000, 0x76e0b0
- `win/caps_wide_game.c` (DROP): 0x86cc50
- `win/columns.c` (DROP): 0x8aadb0, 0x899ea0, 0x722ed0, 0x723350, 0x62c590, 0x8aafd0, 0x4cc2e0, 0x804100
- `win/commentary.c` (DROP): 0x5fcff0, 0x6b55c0, 0x6d7b00
- `win/compare_screen.c` (DROP): 0x876520
- `win/crt.c` (SPLIT): R:0x94ab50, R:0x94f0f0, 0x945333, 0x945640
- `win/database.c` (DROP): 0x803f30, 0x803f80, 0x5ed300, 0x81bd70
- `win/display.c` (SPLIT): 0x55fba0, 0x4aeaf0, 0x55f990, 0x800890, 0x5e5ad0, 0x5e40d0, R:0x5e76f0
- `win/dsound.c` (KEEP): 0x84cd10
- `win/files.c` (SPLIT): 0x7c1350, 0x5aff00, 0x7bfd50
- `win/fixture_season_end.c` (DROP): 0x5ab510, 0x5abc30, 0x7861e0, 0x5aac70
- `win/holiday.c` (DROP): 0x5fdd30, 0x5fdc30
- `win/holiday_next.c` (DROP): 0x7615d0, 0x5fd2f0
- `win/hot_loops.c` (DROP): 0x7ae350, 0x53a610, 0x600a50, 0x69ba50, 0x7a5380, 0x7a56f0, 0x7a5790, 0x7a58f0, 0x7a59e0, 0x7a7310, 0x7a79c0, 0x7a7f20, 0x7a8050, 0x7a82b0, 0x7a8470, 0x7a8510, 0x7a8690, 0x7a8780, 0x7ab340, 0x7adcd0, 0x69fc60
- `win/injury_init.c` (DROP): 0x62cf70, 0x62d250
- `win/loan_release.c` (DROP): 0x690890, 0x4d0b50, 0x4d07e0
- `win/match_day_place.c` (DROP): 0x923630
- `win/menu_rows.c` (DROP): 0x415600, 0x415640
- `win/names.c` (SPLIT): 0x55f7c0, 0x5ee590, 0x5e6d80
- `win/net.c` (SPLIT): R:0x8aee20
- `win/net_lobby.c` (DROP): 0x591840
- `win/net_password.c` (DROP): 0x81fbd0
- `win/net_session.c` (DROP): 0x7fdc00, 0x81ef70, 0x7fc7e0, 0x77af20, 0x564080, 0x820950
- `win/offers.c` (DROP): 0x8be300, 0x8bed60
- `win/options_screen.c` (DROP): 0x58f7c0, 0x58ff80
- `win/original_faults.c` (DROP): 0x5cc850, 0x53ab90, 0x63b300, 0x598800
- `win/other_exe_guards.c` (KEEP): 0x5ef270
- `win/picker.c` (DROP): 0x62c680
- `win/pitch2d.c` (DROP): 0x71c270, 0x718e90, 0x6d6f70, 0x6d78b0, 0x6b98c0
- `win/playersearch.c` (DROP): 0x7af160, 0x808690
- `win/print_pdf.c` (DROP): 0x823950, 0x7d7c80, 0x7d4460, R:0x84c830
- `win/save_parts.c` (DROP): 0x933610, 0x933320, 0x933860
- `win/savename.c` (DROP): 0x58f500
- `win/screen_sweep.c` (DROP): 0x48fcd0, 0x498a30
- `win/season.c` (DROP): 0x8395b0, 0x82e430, 0x82a9c0, 0x828110, 0x82ff40
- `win/season_arg_second.c` (DROP): 0x407cd0
- `win/season_bel_second.c` (DROP): 0x420680, 0x422f70, 0x420230, 0x423880, 0x423ba0, 0x41ee80
- `win/season_bra_states.c` (DROP): 0x435d80, 0x436d90, 0x430ef0, 0x435640, 0x4366f0, 0x4307b0, 0x403350
- `win/season_change.c` (DROP): 0x60efd0, 0x77bc80, 0x782b70, 0x784eb0, 0x784100, 0x5d5ae0
- `win/season_club_cups.c` (DROP): 0x92b8b0, 0x92b770, 0x4c6430, 0x4c11a0, 0x4c0f00, 0x40b950, 0x798220
- `win/season_clubs.c` (DROP): 0x524d70
- `win/season_comps.c` (DROP): 0x528540, 0x5315a0, 0x528080, 0x601a40, 0x5339a0, 0x544fc0
- `win/season_cup_groups.c` (DROP): 0x7efcb0, 0x56ade0, 0x519890, 0x56bab0, 0x56bc50, 0x56c010, 0x595160, 0x56b2b0
- `win/season_cup_places.c` (DROP): 0x636a80, 0x638e30, 0x7c8550
- `win/season_cup_round_setup.c` (DROP): 0x51c800
- `win/season_dates.c` (DROP): 0x524d50, 0x81ce00
- `win/season_den_second.c` (DROP): 0x553cb0
- `win/season_divisions.c` (DROP): 0x5dcef0, 0x5dd9f0, 0x5ddc50, 0x5de130, 0x5ddff0, 0x5db6c0, 0x5db980, 0x5dbbd0, 0x857210, 0x7d2870, 0x856ef0, 0x7d2610, 0x850700, 0x7cfbf0, 0x856cd0, 0x7d2400, 0x850300, 0x7cff70, 0x850530, 0x7d0210, 0x5ebcb0, 0x5eb120
- `win/season_divisions_ita.c` (DROP): 0x64ad80, 0x64ef30, 0x6531a0, 0x657660, 0x642410, 0x6421c0, 0x641fc0, 0x642630, 0x642790, 0x835320, 0x653b90, 0x658050, 0x65c1e0, 0x658750, 0x65c8e0, 0x63dfe0, 0x63faf0, 0x768940, 0x768cf0, 0x7698f0
- `win/season_esp_second.c` (DROP): 0x540a50, 0x850970, 0x7d0320
- `win/season_fin_second.c` (DROP): 0x594080, 0x594610, 0x596110, 0x595f00
- `win/season_fra_second.c` (DROP): 0x5bc780
- `win/season_friendly_dates.c` (DROP): 0x5cc510
- `win/season_gold_cup.c` (DROP): 0x76d940, 0x57a500
- `win/season_history.c` (DROP): 0x4afce0, 0x4afd80
- `win/season_intl.c` (DROP): 0x5f9970, 0x5fab70, 0x799e30, 0x92f230, 0x57c1d0, 0x92e740, 0x57c120, 0x92d200, 0x57b630, 0x58bdb0, 0x5e12d0, 0x401ab0, 0x40f4c0, 0x799690, 0x7a0230, 0x92c290, 0x57ab90, 0x58b560, 0x5e0900, 0x4012e0, 0x40eb00, 0x798b60, 0x79f7d0, 0x549f70, 0x60d810
- `win/season_intl_copa.c` (DROP): 0x5e1cd0, 0x5e2340, 0x5e2500, 0x40f590, 0x5e18a0
- `win/season_intl_cups.c` (DROP): 0x40f8a0, 0x4027d0, 0x4103a0, 0x4029c0, 0x410560, 0x402090, 0x40fa90
- `win/season_intl_euro.c` (DROP): 0x57c320, 0x57c710, 0x57c9f0, 0x57cc30, 0x57bb40, 0x76c120
- `win/season_intl_euroq.c` (DROP): 0x57ed10, 0x57ec60
- `win/season_intl_ofc.c` (DROP): 0x7999d0, 0x799300, 0x799760, 0x799a60, 0x79a320, 0x79a490
- `win/season_intl_qual.c` (DROP): 0x920590, 0x914de0, 0x911f00
- `win/season_kind_club_world.c` (DROP): 0x929140, 0x92b4b0, 0x632080, 0x4c16f0, 0x4c46c0, 0x40aae0, 0x40cbe0, 0x410650, 0x796fd0, 0x929390, 0x929dd0, 0x92a6b0, 0x929c70, 0x9298a0, 0x92ad50
- `win/season_kind_cup_breaks.c` (DROP): 0x420ef0, 0x4259a0, 0x5bc980, 0x5dc0e0, 0x5ec040, 0x5f8820, 0x6364a0, 0x636dd0, 0x6387a0, 0x639280, 0x63acd0, 0x63c5e0, 0x63cc40, 0x661d30, 0x665380, 0x665d70, 0x66bf00, 0x66d820, 0x789df0, 0x78c780, 0x78f020, 0x7ca4e0, 0x7cc920, 0x7ec980, 0x88cbb0, 0x90aeb0, 0x924420, 0x925e90, 0x9277f0, 0x427320, 0x5aa680
- `win/season_kind_cups.c` (DROP): 0x56f320, 0x56c570, 0x570ec0, 0x7ed5d0, 0x41d310, 0x5ba3f0, 0x5bcc40, 0x78f2e0, 0x84d220, 0x8fc670, 0x7e9530, 0x63ec50, 0x5f36e0, 0x7e9ec0
- `win/season_kind_nation.c` (DROP): 0x8cf6b0, 0x8c7560, 0x8c7950
- `win/season_kind_subs.c` (DROP): 0x48f2d0, 0x4124e0, 0x5bb100, 0x5ea3d0
- `win/season_load.c` (DROP): 0x687b10
- `win/season_loan_keepers.c` (DROP): 0x8c2180, 0x53c590
- `win/season_match_grid.c` (DROP): 0x6f46b0, 0x6b7f20, 0x6be520, 0x6be710
- `win/season_mls.c` (DROP): 0x909ec0, 0x90a000
- `win/season_names.c` (DROP): 0x8386f0
- `win/season_national_fill.c` (DROP): 0x76bab0
- `win/season_national_link.c` (DROP): 0x5cb9e0
- `win/season_ned_second.c` (DROP): 0x5f6720
- `win/season_new_cups.c` (DROP): 0x51c410, 0x51e220
- `win/season_nl.c` (DROP): 0x57f600, 0x57dab0, 0x57d9d0, 0x57f920, 0x57fa10, 0x669ae0
- `win/season_nl_euro.c` (DROP): 0x57d190, 0x57ef50
- `win/season_nl_stats.c` (DROP): 0x7c3920, 0x48dd70, 0x7c0d70, 0x7c5d80
- `win/season_nl_wc.c` (DROP): 0x9185c0, 0x919910, 0x91def0
- `win/season_nor_second.c` (DROP): 0x792960, 0x790e20
- `win/season_pick_rotation.c` (DROP): 0x6dbc50, 0x5acbe0
- `win/season_playoffs.c` (DROP): 0x51a150, 0x686940
- `win/season_pol_playoff.c` (DROP): 0x7cb4a0, 0x7cc1c0
- `win/season_records.c` (DROP): 0x5267c0, 0x90dae0, 0x90d2f0, 0x6db500
- `win/season_round_names_game.c` (DROP): 0x4b4850, 0x4bfa30, 0x491380, 0x492980, 0x493ee0, 0x4947a0, 0x495050, 0x7d8120, 0x48cab0, 0x586fa0
- `win/season_rus_second.c` (DROP): 0x7ebe20
- `win/season_second_teams.c` (DROP): 0x684cd0, 0x689c20
- `win/season_size_wraps.c` (DROP): 0x405670, 0x411ce0, 0x41e9e0, 0x41fea0, 0x42a5a0, 0x42cb70, 0x5148e0, 0x515de0, 0x516f00, 0x5523b0, 0x553a00, 0x56ede0, 0x572d90, 0x574b70, 0x576780, 0x5780c0, 0x595c90, 0x5bc410, 0x5bf0a0, 0x5c0700, 0x5db400, 0x5df3e0, 0x5eae90, 0x5ebde0, 0x5f6340, 0x5f8560, 0x635aa0, 0x63a900, 0x641640, 0x6468a0, 0x64b770, 0x64f920, 0x663620, 0x665140, 0x66bcc0, 0x78bd70, 0x78ed80, 0x790b00, 0x792700, 0x7c9690, 0x7cbf40, 0x7cf930, 0x7d16a0, 0x7ea810, 0x7eb740, 0x7eee50, 0x7f2970, 0x7f3f80, 0x7f4f20, 0x84fdf0, 0x855cc0, 0x88f090, 0x890550, 0x8fdf90, 0x8ff280, 0x925c50
- `win/season_sizes.c` (DROP): 0x5bd160, 0x689c80
- `win/season_starts.c` (DROP): 0x401d20, 0x405720, 0x407f00, 0x40b700, 0x40d5b0, 0x40f720, 0x410c50, 0x411de0, 0x41db90, 0x41ea90, 0x41ff50, 0x421540, 0x4227b0, 0x4262c0, 0x427d10, 0x42a640, 0x42cc10, 0x42def0, 0x42fe10, 0x431090, 0x432370, 0x4336f0, 0x434910, 0x435e80, 0x436e90, 0x438060, 0x4394d0, 0x43a6a0, 0x43bd10, 0x43cd40, 0x4c1440, 0x4c1fb0, 0x4c3980, 0x4c5040, 0x5149a0, 0x515ea0, 0x516fc0, 0x517d60, 0x518780, 0x551500, 0x552450, 0x553aa0, 0x554c00, 0x56b4b0, 0x56d130, 0x56d9b0, 0x56ee80, 0x570390, 0x5714a0, 0x572e30, 0x574c10, 0x576820, 0x578170, 0x57a6d0, 0x57b750, 0x57eb20, 0x584d60, 0x58bff0, 0x592d00, 0x593c20, 0x595d40, 0x5bae50, 0x5bc4d0, 0x5bd420, 0x5bf160, 0x5bf9a0, 0x5c07c0, 0x5d9780, 0x5db4a0, 0x5dc9e0, 0x5dda90, 0x5df490, 0x5e1530, 0x5e93f0, 0x5eaf50, 0x5ebe90, 0x5ec6b0, 0x5f3f10, 0x5f63f0, 0x5f8610, 0x5f8e40, 0x632910, 0x633920, 0x634a60, 0x635b30, 0x636c20, 0x637760, 0x6390d0, 0x639820, 0x63a9b0, 0x63b550, 0x63caa0, 0x63d780, 0x63f3e0, 0x641700, 0x646960, 0x64b820, 0x64f9e0, 0x653c40, 0x658100, 0x65c290, 0x65fc90, 0x662950, 0x6636d0, 0x6651f0, 0x665bc0, 0x6664e0, 0x66acc0, 0x66bd60, 0x66c900, 0x66de90, 0x682760, 0x78a410, 0x78ae30, 0x78be10, 0x78d160, 0x78ee30, 0x78fb90, 0x790b90, 0x7927a0, 0x797d60, 0x7998e0, 0x7a0450, 0x7c88a0, 0x7c9740, 0x7cafe0, 0x7cc000, 0x7ccf90, 0x7ce540, 0x7cf9e0, 0x7d1760, 0x7d26b0, 0x7d3490, 0x7e9d10, 0x7ea8c0, 0x7eb800, 0x7ed130, 0x7ede10, 0x7eef00, 0x7f0930, 0x7f2a70, 0x7f4030, 0x7f4fb0, 0x84df70, 0x84feb0, 0x853830, 0x855d80, 0x856f90, 0x858cd0, 0x88d690, 0x88f150, 0x8905f0, 0x892410, 0x8fcdb0, 0x8fe040, 0x8ff330, 0x900500, 0x902ee0, 0x908e00, 0x90a760, 0x90b790, 0x910410, 0x913360, 0x915ff0, 0x919430, 0x91ef40, 0x921470, 0x924c50, 0x925cf0, 0x9268a0, 0x9281f0, 0x929d40, 0x92bda0, 0x92d330
- `win/season_super_cups.c` (DROP): 0x65fa60, 0x858aa0, 0x65f920, 0x858960
- `win/season_tur_groups.c` (DROP): 0x8fddc0, 0x900780, 0x900460, 0x8ff7e0, 0x901950, 0x901800, 0x901ba0, 0x901c60, 0x9012d0, 0x9015f0, 0x901ac0, 0x9006c0, 0x8fe250, 0x8fe3a0, 0x8fe580
- `win/season_uefa.c` (DROP): 0x51f2f0, 0x583c50, 0x5851d0, 0x586900, 0x586c00, 0x584550, 0x584ae0
- `win/season_uefa_cup.c` (DROP): 0x9025c0, 0x5a8f60, 0x51fc00, 0x519a90, 0x9030e0, 0x903120, 0x633300, 0x902b90
- `win/season_uefa_league.c` (DROP): 0x6835c0
- `win/season_uefa_qual.c` (DROP): 0x584fa0, 0x584990, 0x518790, 0x51d9f0, 0x51f890, 0x6336c0, 0x633d40, 0x5223a0, 0x585290, 0x5832e0
- `win/season_uefa_seeding.c` (DROP): 0x904210, 0x904580, 0x904e30, 0x904040
- `win/season_uefa_super_cup.c` (DROP): 0x57a3c0
- `win/season_wc48.c` (DROP): 0x92da40, 0x92e940, 0x92f680, 0x92f9e0, 0x92d770
- `win/season_wcq26.c` (DROP): 0x920d10, 0x920eb0, 0x913f60, 0x91fa80, 0x919e30, 0x918200, 0x918dd0, 0x918ec0, 0x91f0d0, 0x91e2e0, 0x91e840, 0x917320
- `win/staff_reserve.c` (DROP): 0x527240
- `win/tactic_assistant.c` (DROP): 0x89f710
- `win/testrun.c` (SPLIT): 0x5cde40, 0x932e10, 0x9326e0
- `win/tier_a.c` (DROP): 0x8c5880, 0x83a730, 0x84a020, 0x839e60, 0x83a780, 0x842c00, 0x84be20, 0x69aba0, 0x6b66a0, 0x6beeb0
- `win/transfer_log.c` (DROP): 0x8c0080, 0x8bf680, 0x8c8090, 0x8c0660, 0x8bfa30, 0x8c9390, 0x84abe0
- `win/user32.c` (SPLIT): 0x90cfc0, 0x55f620, 0x561f10
- `win/waits.c` (SPLIT): 0x5e8290
- `win/youth_pool.c` (DROP): 0x7a65d0, 0x7abac0

