# Research: the league save, a friendly on demand, a ban on demand (GS Mod v8, pure build)

Date: 2026-11-09. Branch `web-gs`. No code change kept. Image: `cm0102 - DB 2002-03.exe` (GS Mod v8, same layout
as 3.9.68). Addresses below are in that image and were read with capstone. Save: `/home/claude/fixtures/wml.sav`.
Companion doc: `2026-11-09-liga-network-host.md` (the host side).

How it was checked: a temporary probe in `user32.c` (two script actions: `memdump`, which wrote the image, the heap
and the zone to a file, and `liga`, which ran sections 2 and 3 below through `rt_callback`) in `build-pure-gs`. The
probe is reverted and `build-pure-gs` is rebuilt without it. Runs: `/home/claude/runs/liga/m1` (load and dump),
`m2` (friendly and ban, then 7 days on). The memory readers are `/home/claude/runs/liga/q*.py` (`mem.py` reads a
dump). The steps load the save with the 800x600 coordinates of the base game and no `settings.txt`, as
`/home/claude/runs/liga/run.py` does. `wait first-news` never comes for this save; `wait screen:0x454900` (squad
screen) does.

## 1. What the save holds

- Game date: Saturday 21.12.2002 (0xae2c90 s16 day of year from 0 = 354, 0xae2c92 s16 year = 2002, slice
  `[0xae2c88]` = 0).
- Human managers: one. The human rows are the last 16 of the staff table `[0xae23bc]` (0x6e bytes a row, count
  `[0xae2364]` = 65336), a row in use has byte +0x5f != 0 (network doc, 0x5fe8e3). Only row 65335 is in use: the
  manager named "WML ED21" (first name `[+4]` "WML", second name `[+8]` "ED21"), club `[+0x39]` = ABC Futebol Clube
  (club id 56). The other 15 slots are empty, and their human records (`[[0xb63c98]] + slot*0xa6ef`) hold defaults.
- The league clubs are ordinary computer clubs. Ophus Futebol Clube (id 4274, short "Ophus FC", manager Fatih
  Terim) and Xavante Club (id 13227, short "Xavante Club") are both in Brazilian Nat. 4th Div. (comp id 270, club
  +0x57 is the division record, `[rec]` = id, rec+4 = name). The division has 36 clubs, all league clubs (VdN FC,
  TCM, RW FC, FC Totas, CD Bronze, Tacafogo, Ophus FC, FC Pokas, CM Adidas, Balburdia FC, Reputacao em Jogo, Meu
  Abajur, Trovao Azul, Rocket F.C, Dos Santos FC, Furia FC, Morro Alto FC, Recreio Beach, Destroier, Red Devils,
  Cachorro Morto, EC Gabriel, FC Portuga, URM, Verde Prensado, Tabaquinho, Togakuri FC, Brejo do Cruz FC, Camisa 7,
  Kuba FC, Vikings, CAB FC, Xavante Club, Nordeste FC, Anjos Eunucos, Caspolux FC). The site's "OPHUS FC" is the
  short name "Ophus FC" (club +0x38); match on the short name, case-insensitive, or keep a table of club ids.
- ABC (the human club) plays Brazilian National Second Division (comp 79, 38 fixtures in 2003) and Brazilian
  Northeast State Championship (comp 256, 11 fixtures from 15.01.2003). It is not in the league's division.
- The league's own competition is in the save: comp 270 has its 2003 season in the fixture store, 630 fixtures (one
  round robin, 35 rounds, 63 dates) from 03.05.2003 to 16.11.2003, for example 11.05.2003 Xavante Club x Ophus FC.
  Its pairings are the game's own draw, not the site's. Between now and 03.05.2003 the league clubs have no fixture
  at all (no friendly either), so friendlies are free to arrange.

## 2. The fixture store and the fixture record

Store `[0xae2a58]`: a chain of year blocks (+0x1130 s16 year, +0x112c next block; this save has 2002 and 2003, and
the chain is circular, so stop at a block already seen). In a block, `[block + (day*3 + slice)*4]` is an array of
`[0xb64738]` (= 9) list pointers, one per fixture type; a list (LLIST) has its head at +2, a node holds the fixture at
+0 and the next node at +6 (`FIXTURE_MANAGER::get_fixture_list` 0x5abf10, at 0x5abfb1..0x5abfda; per-slot arrays
sized by `[0xb64738]` in the constructor 0x5a9cf0 at 0x5a9eb9..0x5a9edc; type from 0x48dd70 in `insert_fixture`
0x5ab230 at 0x5ab2db..0x5ab301). League, cup and friendly fixtures of clubs are type 8 here.

Fixture record, 0x4f bytes (fields from 0x5c6166..0x5c628b, 0x5aa6c1..0x5aa84b and the dumps):

| Off | Size | Meaning |
|---|---|---|
| +0x00 | s32 | competition id (72 = Friendly, 270 = the league) |
| +0x04 | s32 | stadium id (home club's, club +0x69 record +0) or -1 |
| +0x08 | s32 | -1 until played, then an id (observed 0x1206; likely the referee, not checked) |
| +0x0c / +0x10 | s32 | home / away club id |
| +0x14 / +0x18 | ptr | competition record / stadium record |
| +0x1c / +0x20 | ptr | home / away club record |
| +0x28 / +0x2a | s16 | year / day of year from 0 (Date order in the fixture: year first) |
| +0x2c | s16 | season year |
| +0x2e | s16 | set to -1 by `add_fixture` (0x5aa6d9); not -1 after play (0xde seen) |
| +0x34 | s16 | league round from 0 |
| +0x3a | u8 | 1 club match, 9 national teams (0x5c6193..0x5c61bb) |
| +0x3f | u8 | slice: 1 afternoon (weekend), 2 evening |
| +0x40 / +0x41 | u8 | team flags (1 = first teams) |
| +0x43 / +0x44 | s8 | home / away goals, -1 = not played (holiday doc, 0x454d15) |
| +0x4d | u16 | flags (bit 0x800 set by `add_fixture` for TV moves) |

The "state +0x67" of the network doc belongs to the match day record (0x71b405), not to this record.

To find a fixture of two clubs on a date: walk the three slices of that day as above and compare +0x0c/+0x10 (in
either order) and +0x00; or call `FIXTURE_MANAGER::find_fixtures` 0x5acbe0 (thiscall `[0xae2a58]`, 9 args:
start_day, start_year, end_day, end_year, club_id, LLIST* out or 0, comp -1, -2, team 1; returns s16 count; free the
list with 0x68d040), as `holiday_next.c` does, and filter the other club. Do not call it while the game walks
fixtures (match day).

## 3. A friendly on a date, the game's own way

The human "arrange friendly" screen does: free test, then `add_friendly_match` (0x47180e); the human answer to a
request sets the state to 3 (accept) at 0x47462d and calls `process_friendly_reply` (0x4746fc). The same three calls
do it from the runtime. F = `[0xae2c74]` (the Friendly object; it is also `[[0xadadfc] + 72*4]`, F+4 its comp record,
id 72).

1. Date: 8 bytes {s16 day of year, s16 year, u32 copied from 0xae2c94} (Date copy 0x417c10). Use a date after today:
   `add_fixture` 0x5aa6f8..0x5aa729 moves an unplayed fixture whose date is before today to a new date (0x5ab510).
2. Free test for each club: `friendly_is_club_free_on_date` 0x5c6b70 (stdcall Date*, Club*, kind; ECX unused, ret
   0xc). Kind 0 = a single friendly: no fixture of the club from the day before to the day after (jump table
   0x5c6dc8 gives 1 rest day for kinds 0, 3, 4, 11; 2 for 1 and 10; 3 for 2; kinds 5..9 stop at an error box), and
   kind 0 skips the key nation season test (0x5c6c9d). Returns 1 = free (0x5c6da3..0x5c6dbe). The UI also asks
   `get_club_date_status` 0x5c75a0 (thiscall F, 9 args, status 1 = free) for friendlies, tournaments and requests
   of the date (0x483238); optional.
3. `m = Friendly::add_friendly_match` 0x5c6f00 (thiscall F; Club* host, Date*, Club* opponent, int at_home; ret
   0x10). at_home = 1 puts the host at home. Returns 0 when the home club's stadium already has a fixture that day
   (`is_stadium_in_use` 0x5ae870, 0x5c6ffa..0x5c701e). It reuses the host's existing friendly match of that date
   (0x5c6f32). The 0x19-byte match: +0 Date, +0xc host, +0x10 home, +0x14 away, +0x18 state (1 = asked, 0x5c706b).
4. `wr8(m + 0x18, 3)` (accepted), then `Friendly::process_friendly_reply` 0x5c5f40 (thiscall F; m, 0; ret 8). With
   state 3 it skips the AI decision (0x5c5f8c) and the news, builds the 0x4f fixture (0x5c6166..0x5c628b: comp 72,
   home stadium, slice 1 on weekday 5 or 6 of 0x54a3f0 else 2) and hands it to `FIXTURE_MANAGER::add_fixture`
   0x5aa680 (`[0xae2a58]`, fixture, 1), then removes m (0x5c632b `remove_friendly_match`).

Proof (run m2): on 21.12.2002 both tests gave 1, `add_friendly_match` gave a match, and the store then held comp 72
Ophus FC x Xavante Club on 24.12.2002 slice 2 at Arena Ophus. After 7 days it was played: 4-1. No news item goes
out on this path; the game's own path for a computer club sends a packet/news at 0x5c60c0..0x5c614c only when it
decides. For a network game, check that joiners see the new fixture (not tested).

## 4. A player who may not play: a ban

`Discipline` object D = `[0xae28f0]`. D+0: ruling body table (43 pointers, body 0 = global). D+4: ban array of
0x14-byte records, D+8 s16 capacity, D+0xa s16 count. D+0x14: per-staff table, 29 bytes a staff id, four slots of 5
bytes {u8 body, s32 entry index into that body's table}. A body's table is at body+0xb, 14 bytes an entry, +0 staff
id, +6 s16 index into the ban array (0x7e85f5, 0x7e868a..0x7e8696, 0x55cae0).

Ban record (0x14 bytes; `BanRecord::operator=` 0x556c70, `handle_referee_assault` 0x55e3dc..0x55e47a,
`update_ban_progress` 0x556e90):

| Off | Size | Meaning |
|---|---|---|
| +0x00 | u8 | matches of the ban, 0xff = a ban in days |
| +0x01 | u8 | matches served |
| +0x02 | s16 | days (when +0 is 0xff) |
| +0x04 | 8 | start Date (day, year, u32) |
| +0x0c..+0x0f | u8[4] | ruling bodies (0xff = none); +0x0f != 0xff also adds a nation index entry |
| +0x10 | u8 | reason (3 = misconduct) |
| +0x11 | u16 | 0 |
| +0x13 | u8 | flags (2 in the assault ban) |

Who checks what. Team selection asks `Discipline::is_player_banned` 0x55d270 (thiscall D; Staff*, int* comp_id, a,
b; ret 0x10) for the fixture's competition: the human side 0x6dbb80 and the computer picker 0x6dc6b9.. (`picker.c`).
It asks body 0 first (0x55d2c1), then the body of the competition at comp object +0x50 (0x55d2da). The Friendly
object has +0x50 = 0xff, so in a friendly only a body 0 (global) ban counts. Comp 270 and 79 use body 6 (Brazil).
`Discipline::process_match` 0x55ca00 sends a friendly to the two clubs' league bodies with arguments (1,0,0) and
(0,1,0), not to body 0 (0x55ca47..0x55cad5), so a match ban of body 0 is never served by a friendly. A ban in days
ends by date: `update_ban_progress` (called from the body's check, 0x7e8685) releases it once today >= start + days
(0x556f76..0x556fb2).

So the least invasive ban that the game enforces in a friendly is the referee assault pattern with a short length
in days: record {0xff, 0, days, today, 0xff,0xff,0xff,0, 3, 0, 2}, then `RulingBody::find_or_add_discipline_entry`
0x7e82e0 on body 0 (`[[D]]`; staff id, 1) and `Discipline::add_ban` 0x556940 (thiscall D; staff id, &record). A ban
of D days from today blocks every match up to today + D - 1, in every competition and for national teams too (the
nation index entry, 0x556a6a), and ends by itself. `add_ban` adds the days to an existing body 0 ban of the player
(0x5569b3..0x5569da). Optional news: `post_ban_news` 0x557280 (D; staff, &record, 0).

Proof (run m2): Ronaldinho Gaucho (staff 58962, Ophus FC), 5 days from 21.12.2002: `is_player_banned` for comp 72
went from 0 to 1, for comp 79 1, another Ophus player 0. The record sat in the ban array (index 60) as written, slot 3
of the player pointed at body 0. Whether he sat out the 4-1 was not read from the match; selection uses the same call.

Not checked: a match ban of body 6 (+0x0c = 6, +0x0f = 0xff) would count down in league matches (process_match with
(1,1,1) for a competition, 0x55ca30..0x55ca3c) but does not stop the player in a friendly. Injury days also block
selection (0x62c400 in `picker.c`), but they touch fitness; the ban is cleaner.

## 5. A player by name in a club's squad

Squad: club +0xd7, 50 staff pointers (`picker.c`); a player has staff +0x61 (player data) != 0, and staff id
`[staff]` below `[0xae2364]`. Names: staff +4 first name, +8 second name, +0xc common name (char*, Latin-1/cp1252,
0 when none). `database_format_staff_name` 0x53dba0 (cdecl staff, buf, size >= 0x69, style 1..7) uses a human
manager's nickname when one exists (0x53dbe7..0x53dc03), else +0xc, else "first second" (0x53dc28..0x53dc79). For
matching, compare the site's name with the common name, with "first second", and with the second name alone, after
folding accents and case. Example: Ophus FC has "Ronaldo de Assis Moreira" with common name "Ronaldinho Gaucho".
