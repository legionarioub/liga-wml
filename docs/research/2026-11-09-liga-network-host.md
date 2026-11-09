# Research: the league mediator as host of a network game (GS Mod v8, pure build)

Date: 2026-11-09. Branch `web-gs`. No code change. Image: `cm0102 - DB 2002-03.exe` (GS Mod v8). All addresses
below were read in that image with capstone (the network, screen manager, side bar, human turn, match day and
Latest Scores code is byte for byte the same as 3.9.68, apart from 2 bytes in the side bar input at 0x761673 and
0x7616a9 and 1 byte at 0x838c5d; checked by a compare of the two `.text` sections). Builds a little on
`2026-10-27-network-code-reading.md` (sections 3, 7, 13 to 16) and `2026-10-15-holiday-next-match-inventory.md`.

The mediator is the HOST of the network game. It runs the pure build, restores the league save as a network game,
and must: wait until the human managers of the two clubs of the next league match are connected, let days run
until that match is played, and stay up to take screenshots and report the result, also when both humans leave.

Runs (pure GS build `build-pure-gs/cm0102_recomp`, `/home/claude/game_gs`, `/home/claude/fixtures/wml.sav`, two
games in this container, the joiner on 192.0.2.2): the restore takes about 5 s. Screens are in
`docs/research/liga-network-host/`.

## 1. Which human managers are connected, and their clubs

The screen manager S = 0xb74450 keeps 16 channels, 0x300 bytes apart. Channel 0 is the host's own screen. Each
channel has `count = s16 [0xb77c5a + 2*ch]` records of 0x30 bytes from `0xb74c24 + 0x300*ch` (S + 0x7d4):

| Field | Address (channel ch, record r) | Meaning | Read in |
|---|---|---|---|
| +0x00 s16 | 0xb74c24 + 0x300ch + 0x30r | player slot: 0 this computer, 1..16 a joiner's connection | `scrman_add_player_record` 0x7ff630 (0x7ff6d8..0x7ff6f2) |
| +0x02 u32 | 0xb74c26 + ... | the manager's staff row, 0 while none is taken or made | same; 0x762215..0x762228 |
| +0x0e u32 | 0xb74c32 | current screen node (build fn at node+0, input fn at node+8) | monitor 0x7fc7e0 (0x7fcc45, 0x7fcd3f) |
| +0x16 u32 | 0xb74c3a | needs a build | 0x7fc889, 0x7fd290 |
| +0x1a u32 | 0xb74c3e | takes no input (done) | 0x7fcb48, 0x7fcc04 |
| +0x1e u32 | 0xb74c42 | READY: the manager pressed Continue (or Finish) | 0x7fd25a..0x7fd27b, exit test 0x7fd525..0x7fd555 |
| +0x2c u32 | 0xb74c50 | time() of the network countdown, -1 none | left bar 0x75e474..0x75e53a, side bar 0x7620b5 |

- The staff row: club pointer at staff +0x39 (+0x24 a national team), club long name at club +4, short name at
  club +0x38 (side bar 0x76300e/0x763017, as `savename.c`). A staff row is made when byte +0x5f is 1
  (`net_session_managers`). Name: `database_format_staff_name` 0x53dba0(staff, buf, 200, 1), as Manager Status
  calls it (0x820210).
- A player slot leads to its socket: s16 index at Network +0x4b8 + 2*slot (`release_slot_socket` 0x77ac00 at
  0x77ac13), handle = [[Network] + 4*index] (0x8ae8d1..0x8ae8f6). Network = [0xb77c90]. Host flag [0xb77c80] = 1.
- Holiday ("Away"): `HUMAN_MANAGER::is_on_holiday` 0x5fd210 (thiscall [0xb63c98], arg staff, 0 = the current
  channel's), dword +0x9a01 of row (staff_id - [0xae2364] + 0x10) * 0xa6ef of [[0xb63c98]] (0x5fd2a5..0x5fd2d2).
- `ScreenManager::is_manager_done` 0x7ffe40(staff): +0x1e of the record that holds the staff row, or 1 when no
  channel holds it (0x7ffe4a..0x7ffeaa). `ScreenManager::count_all_records` 0x8033c0: the sum of the 16 counts.

`src/recomp_rt/win/net_session.c` `net_session_managers` already walks these records for the Kick list. It is not
in the pure build's file list (CMakeLists.txt 493). The module can copy it (it uses only `rt_callback` and reads).
Call it from the input poll wrapper (`input_poll` in user32.c, in the pure list) or from `nc_set_hooks(tick)`
(net_core.c 301..308, called at every network call of the game; the pure build sets no hooks).

A human manager of club C is "here" when some channel ch >= 1 has a record with staff.club == C, staff byte +0x5f
== 1, and the manager is not on holiday. A rejoining human is on holiday until its password box or resume
confirm takes it back (`set_on_holiday(0)` at 0x823363..0x82337a), so the test needs no extra state.

## 2. How days advance in a network game

### What the code does

1. The day loop runs the human turn `0x5cde40` once or more per part of the day (calls 0x5cdbf9 and 0x5cdc0a).
   A human whose news has urgent items (`News::has_urgent_items` 0x787350) and who is not on holiday gets the news
   screen (0x5cdefb..0x5cdf20); on the stop day every human gets the squad screen (0x4542f0) or news
   (0x5cdfb9..0x5ce018). Then `ScreenManager::monitor` 0x7fc7e0 runs (0x5ce051). If nobody gets a screen, the turn
   returns 0 and days go on without a stop.
2. The monitor marks each record with no screen to build as ready (+0x1a = +0x1e = 1, 0x7fc889..0x7fc898), drains
   waiting packets (0x7fc901..0x7fc92a, the packets are lost), builds and sends each channel's screen
   (0x7fc93d..0x7fca61), then loops: one packet or one local input per pass (0x7fcaed, 0x7fcc14). It leaves only
   when record 0 of every channel in use has +0x1e set (0x7fd525..0x7fd555). So the day waits for every connected
   human with a screen, and for the host's own channel.
3. Continue Game (id 0x3e8) in `side_bar_input` 0x7615d0: urgent news opens the news screen (0x762d89..0x762dc8,
   -4); else it returns -5 (0x762e75). The monitor's -5 (jump table 0x7fdbcc, case 0x7fd164) pops to the base
   screen, TOGGLES +0x1e (0x7fd25a..0x7fd27b; a second press un-readies) and sets "needs build" (0x7fd290). On the
   match day 0x725ca0 runs first (0x76238a): a club with a fixture gets "Proceed to the match?" (0x725f70).
4. Auto-continue that the original already has (all in the -1 input of 0x7615d0, i.e. every poll with no click):
   - Holiday: 2 s after the holiday stamp, -5 (0x76222a..0x76228a; stamp = `get_holiday_stamp` 0x5fdc30 + 0x7d0
     against the ms clock 0x90c510). Latest Scores keeps the stamp fresh while the match +0x67 != 2
     (0x71b405..0x71b444).
   - A channel with no manager (staff 0): when the game runs ([0xdd7118]) and (no session, or more than one record
     in all channels (0x8033c0 > 1) and the channel is local): -5 five seconds after the last mouse press
     ([0xb74310], set at 0x7622f2) (0x762296..0x762347).
   - Network countdown: when a network game's left bar can show Continue again (record +0xd6 == 3), it stores
     time() in channel +0x2c (0x75e474..0x75e495), shows 5,4,3,2,1 (0x75e4aa..0x75e51d, not on holiday) and then
     sets +0xee of the manager's record 0xb73390 + 0xf6*i (0x75e53a). The next -1 input clears it and goes on as
     a Continue: urgent news opens news, else -5 (0x762088..0x7620dd, 0x762144..0x762197). For a remote channel
     this is -5 at once (0x762189).
   - [0xdd6bec]/[0xdd6bee] (S + 0x26279c/e): a timed Continue for every channel after N s with no input
     (0x7fcc54..0x7fccbf), and no automatic news (0x5cdf14, 0x785f93). Only the constructor writes it (0 at
     0x7fc40a). Not used; the runtime could set it, but it continues the joiners too.

### What the runs showed

- Run h2 (host with NO manager: the host restored wml.sav and did not take ABC; a joiner took ABC, clicked Finish
  and then nothing for 5 minutes): the days ran from 21.12.02 to 1.1.03 by themselves
  (`05-no-manager-host-days-run.png`, `06-idle-joiner-1-1-03.png`). The joiner's left bar showed the countdown
  5..0, then the day went on; news screens of the joiner stopped the days for a while and then went on too. The
  host showed Manager Status with the date bar ("Processando, Por Favor Espere ...") the whole time.
- Run r5 (host alone with its manager, not on holiday, no clicks after Finish): the same, 21.12 to 1.1.03.
- So in this game an idle human does not block the day loop forever. I did not pin the exact rule for the news
  screen (the stop there lasted about 40 s); the countdown path above is the one the code shows.

### The host's Continue, and how the runtime triggers it

- Scripted click: `keys_continue_game` (keys.c, in the pure build) finds the clickable left bar widget id 0x3e8
  and its centre; a click there is the original's Continue. It fails while a popup or text entry is open, and the
  toggle means a second click un-readies the channel.
- The command word 0xdd6bde does NOT work for Continue: 0x7615d0 reads it only for a clicked widget whose id is 0
  (0x762cf0..0x762cf5, 0x762d63..0x762d68); with no click (w = -1) it takes the auto paths (0x762070).
- Direct write of channel 0's +0x1e (0xb74c42): ends the monitor at its next exit test, but skips the -5 path
  (pop to the base screen, needs build). Possible, not recommended.

### Recommendation: the host never blocks and the runtime holds by the holiday stamp

Keep the host's own manager (ABC) on holiday the whole time. Its channel then continues by itself 2 s after the
holiday stamp (above), on any screen whose input calls 0x7615d0 (Latest Scores does, 0x71b47e). To HOLD the days
(the two humans are not both here, or the match is over and the report is being made), the runtime writes the
stamp = `utils_get_time_ms` 0x90c510 at every input poll: call `set_holiday_stamp` 0x5fdd30 (thiscall
[0xb63c98], args (ms, staff), ret 8) or write dword row +0x9a65 directly. That is exactly what Latest Scores does
during a match (0x71b436..0x71b444). To RELEASE, stop writing; the host continues within 2 s. No click, no
command word, any screen.

- The host must never get a click: on holiday the left bar makes a catch-all widget 0x3f0 (0x75f208..0x75f272) and
  a click asks "Return from holiday ?" (0x763622..0x7636ea). Screenshots with `win_dump_screen` click nothing.
- Going on holiday: either the click path (manager name in the left bar (45,165), Escape, (45,165) again, wait
  popup, "Ir de Ferias" at (150,427), Yes (705,572); the item row was read from `07-manager-menu-holiday.png`,
  the confirm click is the Bosman one and was not run on GS), or the runtime calls `set_on_holiday` 0x5fd2f0
  (thiscall [0xb63c98], (1, staff), ret 8) then 0x5fdd30 as 0x7624c1..0x7624dc does. The original asks "Exit the
  network game ..." only on a remote channel (0x7623da), so the host is not asked.
- The host club must have no fixture in the window (a holiday human's fixture is played by the assistant; a watched
  match ends the holiday at 0x6b4633..0x6b4685, so never set a watched match on ABC).
- Alternative: host with no manager. It continues 5 s after the last mouse press, but only while another record
  exists (0x8033c0 > 1). It stops by itself when nobody is connected, which is wrong after the match: if both
  humans leave during the match, the host would stay on Latest Scores and the result would never be recorded
  (record_match runs only after the monitor returns, 0x6b481a..0x6b48bc). The hold would be "keep [0xb74310] =
  time()" in place of the stamp. Holiday is the better choice.

## 3. The joiners' match, as the host sees it

`MATCH_DAY::play_matches` 0x6b4360 (this = [0xb67a50]): entries at [md + 0x19], 0x69 bytes each, count [md + 0x21].
Entry: +0x04 a copy of the fixture (0x4f bytes; +0x47 = fixture +0x43, the home goals, -1 unplayed, tested at
0x6b43cc..0x6b43d9), +0x20 home club, +0x24 away club, +0x44/+0x45 team flags, +0x57 the match engine, +0x5b the
viewers, +0x67 state (2 finished, 8 also counted as finished, 0x6b4884..0x6b48a7).

1. For each match with a human club (`human_manager_is_human_club` 0x600a50 at 0x6b4553 and 0x6b45bf) the human's
   record 0xb73390 + 0xf6*i gets +0xe2 = entry and +0xe6 = club (0x6b4566, 0x6b4576), and the squad screen opens on
   its channel (0x4542f0 at 0x6b458c). [md + 0x34] = the first such entry (0x6b4778..0x6b4783).
2. Every channel with no match of its own (the host) gets Latest Scores: `open_latest_scores_screen` 0x71b1b0
   (0x6b47df..0x6b4807); build 0x71b300, input 0x71b3d0. Then the monitor runs (0x6b481a).
3. Each human plays from its squad screen: Continue, "Proceed to the match?" (0x725f70), Yes, then 0x718aa0 opens
   the match screen (build 0x718e90) and the match runs (0x725d6d..0x725dc5).
4. While [md + 0x34] +0x67 != 2, Latest Scores refreshes the host's holiday stamp (0x71b405..0x71b444); after
   that the host continues 2 s later.
5. After the monitor returns, every human match not finished is played to the end by the engine
   (`CM3_MATCH_ENGINE::run_match_steps` 0x6b98c0 until 2 or 8, 0x6b488b..0x6b48ac), then
   `Match_Stats::record_match` 0x7293f0 (thiscall [0xb6b7c0], (engine, [entry+0x5f])) at 0x6b48bc records it, and
   the engine is freed (0x6b48c8..0x6b48dd).

Hook points for "A v B has finished":
- Poll (no wrap): while [0xb67a50] != 0, find the entry with {+0x20, +0x24} = {A, B}; +0x67 == 2 means the match
  is over on the pitch.
- Recorded: wrap 0x7293f0 and compare the clubs of its entry (the engine is [entry+0x57]); after it returns the
  result is in the game. The score: the fixture's result block (+0x43 home goals, +0x44 away goals,
  season_playoffs.c), from the fixture store (`0x5acbe0` search, holiday inventory 3b) after the day. Not
  verified in a run.
- If a human leaves during the match, `setup_on_network_player_left` 0x838c00 puts the club on holiday and jumps to
  `match_day_drop_viewer_and_finish_match` 0x6b6970; step 5 still records it.
- A human who idles on match day: the countdown continue (-5) bypasses 0x725ca0, so the channel is ready with its
  match unplayed, and step 5 plays the match without it (code reading; not run).

## 4. Restoring the league save as a network game (verified, pure GS build, 800x600)

| # | Host step (coordinates in 800x600) | Wait state that marks the screen |
|---|---|---|
| 1 | start (intro) click (400,300) | `wait setup` (start screen 0x81bab0) |
| 2 | first start of a user folder only: Game Settings (612,389), Background Changes off (522,272), Ok (662,524) | `wait screen:0x823950`, then `wait setup` |
| 3 | Network Play "Jogo em Rede" (277,389) | screen 0x81edd0 (`01-network-play.png`) |
| 4 | Restore "Retomar Jogo em Rede" (277,242) | screen 0x81f1a0, typing 1 |
| 5 | type the game name (one word), Next (705,572) ends the entry, Next (705,572) | screen 0x58f7c0 Select File (`02-select-file.png`) |
| 6 | the save's row: first row (445,257), Ok (705,573) | `wait screen:0x81ff10` (Manager Status, `03-manager-status.png`); about 5 s for wml.sav |
| 7 | host takes ABC: its row (150,188) | screen 0x823420 "Reassumir controlo ... ?" |
| 8 | Yes "Sim" (705,572) | screen 0x81ff10, left bar gets "Adicionar Treinador" |
| 9 | Finish "Terminar" (705,572), when all humans that should start are in | the game runs (squad 0x454900 / news 0x7881e0) |
| 10 | Holiday (section 2) | |

Rows of Manager Status: first at y 188, then +23 (season_net_run.py). A manager with no password shows the resume
confirm; with a password the box 0x822ec0 (input 0x8230b0; any manager also takes "sportsinteractive",
0x8232cf..0x823308).

`setup_assign_restored_network_managers` 0x8387e0: a manager with no password goes to the host's channel (when
0xdd712c is 0), one with a password becomes computer controlled until its owner returns, one on holiday opens
Manager Status. The league save should give each human manager a password, so the host's restore leaves them
waiting for their owners.

Joiner (desktop original over Radmin, or the web build): Network Play (277,389), Join "Juntar-se a Jogo em Rede"
(612,243) (screen 0x81f8d0), type the host's address, Next (705,572), Next (705,572); `setup_on_network_player_joined`
0x838a80 opens Manager Status (0x81ff10) because a manager is computer controlled or on holiday (+8 / +0xc of
[0xb63c98], 0x838a85..0x838a95). Click its manager's row, type the password in the box 0x822ec0 (field at
(445,340), Ok (705,572) twice), or "Sim" on the resume confirm; then Finish "Terminar" (705,572), which shows
"Em Espera" until the game goes on (`04-joiner-takes-abc.png`, run j1: the joiner took ABC with no password).

Finish on Manager Status is the same READY flag as Continue: the game starts when every channel has finished.
A late joiner gets Manager Status of the running game and takes its manager the same way (section 13 of the
2026-10-27 note).

## 5. Can a human block the host forever?

- Idle on the normal day screens: no (section 2: the network countdown continues the channel; runs h2, r5).
- Things that can still stop the loop (code reading, not run): a confirm or box on the joiner's channel whose input
  does not call 0x7615d0 (Team Selection box 0x7260f0, "Proceed to the match?", the password box, a player screen
  deep in a sub-menu ...), a joiner who keeps clicking (each press refreshes nothing on the host, but each new
  screen re-arms its countdown), and a human with Manager Status open without a manager (a record with staff 0 on
  a remote channel never auto-continues: 0x762296 only acts on the local channel).
- What exists: no Continue timeout and no Kick in the original. The runtime has `nc_kick` (net_core.c 1096, in the
  pure build): it sends KICK only on a Bosman connection, closes the host's socket, and the game's own leave path
  (`scrman_remove_player_records` 0x7ff7b0 -> `setup_on_network_player_left` 0x838c00) puts the club on holiday
  and frees the channel. Dead peers: TCP keepalive 20 s + 4 x 5 s (net_core.c 696..698), about 40 s on Linux. The
  joiner's own keepalive packet every 30 s (0x7fe1f1..0x7fe24e).
- Recommendation: the module keeps, per channel, the time since its record 0 +0x1e went 0 with a screen up; after
  a limit (for example 3 minutes on a normal day, 10 on match day) it kicks that slot with `nc_kick` (slot ->
  handle as in section 1). The club goes on holiday and its assistant plays.

## 6. Proposed C API (a new runtime file, for example `src/recomp_rt/win/liga_host.c`, added to the pure list)

```c
typedef struct {
    int channel, slot;            /* channel 0..15, player slot 0 host / 1..16 joiner */
    uint32_t staff, club;         /* guest addresses; 0 when no manager is taken yet */
    char manager[64], club_name[64];
    int ready;                    /* record 0 +0x1e: pressed Continue / Finish */
    int on_holiday;               /* is_on_holiday 0x5fd210 */
    int waiting_ms;               /* time with a screen up and not ready */
} LigaHuman;

int  liga_humans(LigaHuman *out, int max);           /* the channels' records now (section 1) */
int  liga_club_here(uint32_t club);                   /* a joiner holds the club's manager, not on holiday */
uint32_t liga_club_by_name(const char *name);         /* club pointer, by long or short name */
void liga_hold(int on);                               /* 1: refresh the host's holiday stamp at each poll */
int  liga_host_on_holiday(void);                      /* and liga_host_go_on_holiday(): 0x5fd2f0 + 0x5fdd30 */
int  liga_match_state(uint32_t a, uint32_t b);        /* -1 no entry today, else entry +0x67 (2 finished) */
int  liga_match_result(uint32_t a, uint32_t b, int *ga, int *gb);  /* after record_match 0x7293f0 */
int  liga_kick_slot(int slot);                        /* nc_kick on the slot's socket */
void liga_poll(void);   /* called from input_poll (user32.c) and the net tick: apply hold, timeouts, events */
```

`liga_poll` policy: hold while not both clubs are here or after the match is recorded; release when both are here
and the date is before or on the match date; after `liga_match_result` succeeds, hold, dump the screen and
report. Every guest call (0x5fd210, 0x5fd2f0, 0x5fdd30, 0x53dba0) runs from the input poll of the screen loop,
where the original makes the same calls.

## Open points

- The exact rule that let news screens continue after about 40 s in runs h2 and r5 (section 2).
- The score offsets after `record_match` (section 3) need one run with a played match.
- The holiday confirm click (705,572) on GS and a joiner who idles on match day were not run.
