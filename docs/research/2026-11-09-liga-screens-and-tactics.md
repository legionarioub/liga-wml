# Liga: match screens of other clubs' matches, their tactics, and tactic export

Date: 2026-11-09. Branch `web-gs`. Original: GS Mod v8 `cm0102_2002.exe` (image "cm0102 - DB 2002-03.exe"),
disassembled with capstone (VA = file offset + 0x400000); every address below was read in that file. GS Mod changes
only a few bytes in these ranges (code caves for header texts: 0x71b954..0x71bb32, 0x7190c9..0x719e20,
0x899ff8..0x89e03c, 0x729065..0x7290cd); formation, squad input, menu bar and the panels are byte-identical to
3.9.68. "Inference" marks a conclusion the code does not show directly.

Goal: the host of a network game (a neutral club) takes screenshots after a league match between two other clubs:
the match screen tabs and the tactics of both clubs, and saves a copy of each club's tactic (for a "VAR" check).

## Summary

| Need | How | Verified |
|---|---|---|
| Match screen of any stored match | `open_match_details_screen` 0x71b4a0(record index), cdecl, from an input function, then return -4 | yes, headless, pure GS |
| Record index of a fixture | fixture +8 (s32, -1 none); clubs +0xc/+0x10, date s16 +0x28/+0x2a; check with `Match_Stats::fixture_entry_matches` 0x729500 | static (0x483c1c..0x483c56, 0x4678ae..0x4678e3) |
| Switch tab | click the tab (widget id 1, data = tab number), or set screen slot 2 and rebuild (-0xb) | yes (clicks) |
| Tactics of either club, as played in that match | click the club name header (widget id 2, data = club) on the match screen | yes |
| Current tactic of any club, view-only | `tactics_screen_open` 0x899a50(club, 0, 0, 0, -1, 0) | yes |
| Copy of a club's current tactic to a file | block = `Tactics::get_club_tactic` 0x896660 (thiscall on [0xde1d08], (club, 0)); `Formation::save_to_disk` 0x5b6900 (thiscall on a copy, (path, 1, 0)) | yes, 1476-byte .tct |
| Screenshot | `win_dump_screen(path)` (user32.c), BMP 800x600 of the local picture | yes |

## 1. The match screen after a match

### 1.1 Two screens

- **Live match screen** (`open_match_screen` 0x718aa0, build 0x718e90, input 0x71a240). Only for a match the
  channel's human watches (his own). Its tab bar has up to 9 tabs: Overview 1, Match Stats 2, Action Zones 3,
  Match Report 4, home "%s Stats" 6, Player Ratings 7, **Latest Scores 8** (0x723d20), away "%s Stats" 9, and
  League Table 10 (0x7280e0) in a league match (entries 0x719c6a..0x719ec6, jump table 0x71a214: 1 0x71c270,
  2 0x71e040, 3 0x71f500, 4 0x721000, 6 0x7217a0(0), 7 0x722ed0, 8 0x723d20, 9 0x7217a0(1), 10 0x7280e0). At full
  time the human stays on it until Continue (smoke MATCH_STEPS: `wait label:Continue`). The host managing a
  neutral club has no live screen for a match of two other clubs.
- **Match details screen** (the stored record): open 0x71b4a0, build 0x71b630, input 0x71bdc0, leave 0x71c170
  (push at 0x71b4a0..0x71b4b8 with `0x7fe600` on 0xb74450). This is the screen for any finished match, the
  host's or not. Tabs (entries 0x71bb4d..0x71bc81, `gui_add_tab_bar` 0x5ed780 with 7 entries and split 1;
  panel jump table 0x71bda4):

| Tab (value) | Portuguese text (GS) | Panel | Click (800x600) | Widget rect |
|---|---|---|---|---|
| 1 Match Overview | Panorama Jogo | 0x71c270 | (185, 97) | 100,80-271,115 |
| 2 Match Stats | Estatísticas Jogo | 0x71e040 | (358, 97) | 273,80-444,115 |
| 3 Action Zones | Zonas Acção | 0x71f500 | (531, 97) | 446,80-617,115 |
| 4 Match Report | Relatório Jogo | 0x721000 | (704, 97) | 619,80-790,115 |
| 5 home team stats | Dados <home> | 0x7217a0(side 0) | (214, 527) | 100,510-329,545 |
| 6 Player Ratings (default) | Classificações Jogadores | 0x722ed0 | (445, 527) | 331,510-559,545 |
| 7 away team stats | Dados <away> | 0x7217a0(side 1) | (675, 527) | 561,510-790,545 |
| home club header -> tactics | (club name, score) | - | (272, 40) | 100,10-444,70, id 2 |
| away club header -> tactics | | - | (618, 40) | 446,10-790,70, id 2 |
| Back | Atrás | - | (358, 572) | 100,555-617,590, id -2 |

  Latest Scores (Últimos Resultados) is not a tab of this screen. For it, use the Latest Scores screen
  `open_latest_scores_screen` 0x71b1b0(slot, competition entry) (build 0x71b300, input 0x71b3d0; not run here),
  or the competition's results.

### 1.2 Screen slots and input of the match details screen

- 0x71b4a0 sets slot 2 = 6 (tab, Player Ratings first, 0x71b4d5..0x71b4e0) and slot 0x1e = the record index
  (0x71b5b5..0x71b5c3); slots 0x1d, 0x1f, 0x20 are caches that the build fills (the 0xd7a-byte record is read with
  `Match_Stats::read_match_record` 0x729600, the fixture with `find_record_fixture` 0x729e30, 0x71b70d..0x71b8cc).
- Input 0x71bdc0: the clicked widget's id (`Display + 0xba966 + w*0x18c`, or the command word s16 [0xdd6bde] when
  it is 0). Id 1 with data != slot 2: `set slot 2 = data` (0x71be5a..0x71be98) and return -0xb, so the screen
  builds again with that tab (0x71c111..0x71c123). Id 2: `tactics_screen_open 0x899a50(club = data, flag, 0, 0,
  record = slot 0x1e, 0)` and return -4 (0x71becf..0x71bf06). Everything else goes to the menu bar handler
  0x7615d0 (0x71c139).
- So from runtime code: either click (as above), or, inside an input call of this screen, write slot 2
  (`0x7ff270(2, tab, 0)` thiscall on 0xb74450) and return -0xb.

### 1.3 Opening it for a match of two other clubs

The game already does it for any match: the score of a played fixture is a button with action id 0x7d3 and data =
fixture +8, made only when `Match_Stats::fixture_entry_matches` 0x729500(fixture+8, clubs +0xc/+0x10, dates
+0x2a/+0x28) is true (club fixture rows `add_club_fixture_row` 0x483c1c..0x483c71; also the league table tab
0x491380, results lists, club records). A click goes to `menubar_handle_object_link` 0x7643d0: id 0x7d3 ->
`find_record_fixture` 0x729e30 then 0x71b4a0(data), return -4 (0x76488d..0x7648ee). The club screen's "Último Jogo"
tab (id 5) opens the club's last match the same way (0x467a93..0x467ad7; last fixture = club screen slot 2,
0x467263). Nothing there depends on the viewer's club.

Paths for the runtime, best first:

1. **Direct.** Know the record index, call `0x71b4a0(index)` (cdecl, 1 arg) from inside an input function of the
   host's current screen and make that input return -4 (the main loop then builds the new top screen; Back
   returns). This is what `holiday_next.c` does with `RT_WRAP(007615d0, ...)` for its own screen. Verified:
   probe opened record 4613 (Al-Ahly - Wollongong Wolves, 15.12.02, Club World Championship) from ABC's club
   screen in the pure GS build.
2. **Finding the index.** (a) fixture +8 of the fixture (when the runtime has the fixture); (b) the Match_Stats
   object `[0xb6b7c0]`: +0 = table of 12-byte entries {u32 club a id, u32 club b id, s16 day, s16 year} (read by
   0x729500 at 0x729510..0x72955b), +0x1c = slot count (5000 in wml.sav, 864 used; unused slots are zero, clubs
   equal). Club record = `[0xae23b4] + id*0x245` (0x5b29c5..0x5b29d5), name at +0x38. (c) Best for "after a
   league match": hook the record write `Match_Stats::write_match_record` 0x729820 (thiscall (fixture, stats
   record, events), ret 0xc); after it, fixture +8 holds the slot (picked when it was -1, 0x729a00..0x729a06). Its
   caller `record_match` 0x7293f0 is called by the match day code (0x6b48bc, 0x6b4bf9, 0x6b5490, 0x6b5eb1,
   0x6b6c70). Keep a queue of {index, fixture, competition}, and open them later on the host's channel.
3. **UI only.** Competições -> league -> results / table, click the score; or Nações & Clubes -> club ->
   Último Jogo (445, 527). Coordinates depend on the list; not robust.

Caveat: records live in four buckets of a ring (`match_stats_get_record_bucket` 0x729bd0, slot choice in
0x729820), so an old record can be overwritten; open soon after the match day. Inference: a match that the game
excludes (0x7293f0 "unless excluded") has no record and no details screen.

## 2. Tactics of another club

### 2.1 Opening the tactics screen

`tactics_screen_open` 0x899a50, cdecl (club, team flag, match, arg4, match record index, penalty mode): allocates
the 0xc4e2-byte Tactics_Screen (ctor 0x8a7440) and pushes build 0x899ea0 / input 0x89f710 (screen key 0x899ea0).
Callers: squad/club input 0x467895 (own club) and 0x4678e3 (Tácticas tab of another club: last match record),
live match 0x71ab57/0x71ab8c/0x71abae, match details 0x71befe, tactics input 0x8a1114.

What it shows (ctor):

- **record index > -1** (from the match details header, or a club's Tácticas tab): reads the record (0x729600 at
  0x8a75f6, fixture 0x729e30 at 0x8a763f) and builds the working block +0xe44 with `Formation::Formation`
  0x5b2930(record, side) (0x8a7a2b..0x8a7a53): title "Formação vs <opponent>", the 11 primary and 11 secondary
  position codes (team block +0x35/+0x4b, i.e. record + side*0x625 + 0x154/+0x16a, 0x5b2a1f..0x5b2a4c) and the
  team instruction word (+0x180 -> block +0x584, 0x5b2a4e); the coordinate grid and other fields are defaults
  (0x5b2a54..). So this is the shape played in that match, not the full tactic.
- **record -1, no match**: block +0xdec = `0x5fbd00(manager)` for a human club (0x8a79de..0x8a79fd) else
  `Tactics::get_club_tactic` 0x896660(club, 0) (0x8a7a04..0x8a7a16), copied to +0xe44. Editable only when
  `human_manager_current_controls_club` 0x600c90(club, 0, 1) is true for the current channel's human
  (0x8a7afa..0x8a7b11); else locked, +0xe40 = 1 (0x8a7daf). So the host can show any club's current tactic
  read-only. Verified: probe `0x899a50(Wollongong, 0, 0, 0, -1, 0)` -> "Tácticas Wollongong Wolves", "532_v1".
- From the club screen (0x4671f0 id 3): own club -> its tactic (0x467877..0x467895); another club -> the last
  match record (0x4678a2..0x4678e3), else the box "No tactics are available for the last match." (0x467991).

Screen: tabs Vista Geral / Com Bola / Sem Bola, pitch and list (see 2026-11-07-tactic-assistant-hooks.md A.3/A.4);
Back (358, 572).

### 2.2 Where a club's current tactic lives

- Block = 0x18e3 bytes (tactics inventory and engine rules docs). Human club: the active slot of
  [0xb63c98], `0x5fbd00(manager)`. Computer club: one of the shared AI blocks of the store [0xde1d08] (+0x5f1),
  chosen by the club's stored index. `Tactics::get_club_tactic` 0x896660 (thiscall on [0xde1d08], (club, team
  0), ret 8) covers both: human check 0x600a50 (0x8966de..0x8966f1) and 0x5fd210/0x5fea50, else the club index
  (0x896721..). In a network game the host holds every human's 5 slots ([0xb63c98], 16 records), so it can read
  every human club's tactic.
- What a match used: MATCH_MAN::init 0x6db500 copies the human's block into the engine at kick-off
  (engine + 0x91e2 + side*0x18e3; 0x6db869..0x6db8a6, engine rules doc 1.2). For a VAR check of an edited file,
  save the block before or at kick-off (or hook there); after the match the stored record only keeps the
  positions and team word (2.1).

### 2.3 How the game writes a .tct

- Save / Save As on the tactics screen (input 0x89f710, ".tct" string 0xa8c3b0 at 0x89f893, 0x8a0140, 0x8a04cd,
  ...) call `Tactics_Screen::save_formation` 0x8a9700(path, locking manager), which calls
  `Formation::save_to_disk` 0x5b6900 thiscall on the working block +0xe44 with (path, silent 1, obfuscated 0)
  (0x8a9855..0x8a9862; the locked variant puts the manager name in +0xe77 first, 0x8a97bb..0x8a9826).
- 0x5b6900 opens with `fopen(path, "wb")` (0x945b00, "wb" 0x9a7f28) and writes with fwrite 0x945ce6:
  version u32 0x98EC5E (+0x75BCD15 only when obfuscated, 0x5b6a05..0x5b6a0e); name +0x33, 0x32 bytes, each byte
  NOT-ed in place, written, then NOT-ed back (0x5b6ac5..0x5b6b16, 0x5b6bc9..0x5b6c08); +0x65 0xc8 bytes; +0x187b
  4; +0x12d 0x16 (11 primary masks); +0x143 0xb; +0x14e 0x16 (secondary); +0x164 0x420 (grid); +0x584 4 (team
  instruction word); +0x188b 0x58 (player instructions); +0x5b4 0xb; end marker 0xF2FFFFF2 (0x90c1a0 at
  0x5b7105); fclose 0x945a09. Total 1476 bytes, the same layout as the shipped .pct files of version 0x98EC5E,
  read back by `Formation::load_from_disk` 0x5b5d10.
- Runtime export of any club: `block = thiscall 0x896660 ecx=[0xde1d08] (club, 0)`; copy the 0x18e3 bytes to a
  game heap buffer (`operator new` 0x944cf1, free 0x944c94) because 0x5b6900 NOTs the name in place; `thiscall
  0x5b6900 ecx=copy (path, 1, 0)` returns 1. Verified: `al-ahly-current.tct` (block "442_wide", team word
  0x22ac2) and `wollongong-current.tct` ("532_v1", 0x22aa8), 1476 bytes, version 0x98EC5E, marker 0xF2FFFFF2, team
  word at file 0x559. Note: the runtime's file layer puts a path outside the user folder under
  `<user>/_outside/<path>`; give a path in the user folder. Alternative: write the raw 0x18e3 block from C (no
  game call), or this format from C.
- The internal name (+0x33) of an AI block holds leftover bytes (not a clean string), so the file's name field is
  noise for AI clubs; the display name is block +0.

## 3. Screenshots from runtime code

- `win_dump_screen(const char *path)` (src/recomp_rt/win/user32.c) converts the DirectDraw primary
  (`win_primary_pixels()`, RGB565, `rt_screen_w x rt_screen_h`, 800x600 in the pure build) to a 24-bit BMP with
  SDL_SaveBMP, plus the runtime overlays. It is in the pure build. Call it after the game has drawn the screen
  (the script's `dump` calls `present_now()` first); in practice: after the build, on a later poll.
- Network: the screen loop draws locally only for a record whose player id is 0 (local) (0x7fca2c..0x7fca37,
  0x7ffb83, screen stack inventory 1b); remote channels are sent, not drawn (0x7fca5c). So the primary always
  holds the host's own channel: a dump shows what the host's screen shows, whichever channel the loop is on, and
  the host must open the screens on its own channel. Not run in a network game here.
- PNG: convert outside (Python PIL) or add SDL_image/stb; the dumps here were BMP converted with PIL.

## 4. Verification (headless, pure GS build, wml.sav, 21.12.02, human ABC)

Probe (temporary, in a scratch worktree, not in the repo): `RT_WRAP(007615d0)` acting on a script step `probe`,
triggered by a click on the side bar item "WML ED21" (45, 165), which goes through 0x7615d0; then a click at
(50, 585) closes the popup that click opens. Actions: open the latest record (0x71b4a0), list widgets, export
tactics (0x896660 + 0x5b6900), open tactics without a record (0x899a50). Script: Retomar Jogo Gravado (277, 291),
first save (445, 257), Ok (705, 573), `wait screen:0x454900`.

Screenshots (800x600, `docs/research/liga-screens/`): `md_1_overview.png`, `md_2_stats.png`, `md_3_zones.png`,
`md_4_report.png`, `md_5_home_stats.png`, `md_6_ratings.png`, `md_7_away_stats.png`, `tac_home_record.png`
("Tácticas Al-Ahly Sporting Club", "Formação vs Wollongong Wolves"), `tac_away_record.png`, `tac_away_current.png`
(record -1: "532_v1", locked); files `al-ahly-current.tct`, `wollongong-current.tct`.

Findings of the runs: a script click right after a side bar trigger is eaten by closing the popup; the news screen's
input calls 0x7615d0 only for id 0x3e8 (0x7896a7..0x7896be), so a runtime hook needs a screen whose input reaches
it, or its own wrap of the current screen's input.

## 5. For an implementation in the pure build

- A new `RT_WRAP` in a pure runtime file needs a full generate (about 25 min on 2 CPUs). Candidates: the menu
  bar handler 0x7615d0 (reached by most inputs as their fallback, and by side bar clicks), or the input poll
  0x55f620 (already wrapped in user32.c) plus the command word [0xdd6bde] for inputs that read it.
- Sequence per finished league match of two other clubs (queue from 0x729820): open 0x71b4a0(index) on the
  host's channel -> for tab 1..7: set slot 2 and return -0xb (or click) -> dump -> click header (272, 40) -> dump
  -> Back -> header (618, 40) -> dump -> Back; and export 0x896660 blocks of both clubs (before kick-off for the
  tactic actually used by a human).
- Not verified: the live match screen tabs at full time, Latest Scores 0x71b1b0, a run inside a network game.
