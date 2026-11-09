# Liga: the result of a played match (2026-11-09)

What the runtime can read to report a finished match to a league website: score, shoot-out, scorers with minute (own goals, penalties), cards, injuries with their length, ratings. Code reading of the original (3.9.68 addresses; the GS image `cm0102 - DB 2002-03.exe` has the same code at every address below: the translated assembly of 0x6b5f00, 0x729ff0, 0x7293f0, 0x6b5ce0, 0x62c080, 0x62ed70 and 0x630af0 is identical in build-pure-gs and build), and one probe run (section 6).

## 1. Short answer

- Every match of a match day, watched or not, ends in a **match statistics record** of 0xd7a bytes (`Match_Stats::fill_match_record` 0x729ff0, called by `Match_Stats::record_match` 0x7293f0). It holds both clubs, the date, attendance, man of the match, a sorted list of up to 50 key events (goals, own goals, penalties, missed penalties, sent off, injured, shoot-out kicks) and a row of 0x49 bytes for each of the 20 players of each side (staff id, name ids, goals, yellow and red cards, minutes on, off, injured, sent off, rating). It is the record that the match screens draw (overview 0x71c270, player ratings 0x723350, team stats 0x721cd0) and that the post-match code reads.
- The engine and its event log (Match_Events) are freed right after `record_match` (0x6b48c1..0x6b48dd watched, 0x6b4bfe..0x6b4c15 played in the loop, 0x6b5eb6..0x6b5ecd background). The record lives on until the end of the match day.
- **Recommended hook: wrap `match_day_apply_match_result` 0x6b5f00.** `MATCH_DAY::play_matches` 0x6b4360 calls it once for every entry of the day (0x6b4e3a..0x6b4ec3) after all matches are played, and frees the record after it (0x6b4f9e..0x6b4fca). On the host only (only the host runs the match engine), and the same in a network game where the match is watched on a joiner's channel. Inside it, the original copies the result into the Fixture and calls the competition, discipline, finance and `Injury::apply_match_effects` 0x62c080 (0x6b6106), so after the wrapped call the injuries are recorded.
- Yellow-card minutes are not in the record (only the count per player, and second yellows as "sent off"). For the minute, also wrap `record_match` 0x7293f0, where the engine's full event log is still alive (section 4).

## 2. Where the result lives

### Match day entry (0x69 bytes, array at MATCH_DAY +0x19, count +0x21)

From 0x6b5ce0 (`entry = [this+0x19] + index*0x69`, 0x6b5d7a..0x6b5d8c) and 0x6b4360:

| Offset | Type | Meaning |
|---|---|---|
| +0x00 | Fixture* | the fixture in the fixture list |
| +0x04 | 0x4f bytes | working copy of the fixture; the engine writes the score here, 0x6b5f00 copies it back (0x6b5f8f..0x6b5f9d) |
| +0x47 | s8 | = copy +0x43; 0xfd skips most post-match handlers (0x6b6021, 0x6b60eb, 0x6b610b); 0xfe skips the entry (0x6b4e41) |
| +0x53 | ptr | live view block (watched match) |
| +0x57 | CM3_MATCH_ENGINE* | engine, null after record_match |
| +0x5f | Match record* | the 0xd7a record (alloc 0x6b5df3, 0x6b4b30) |
| +0x67 | u8 | engine state, 2 or 8 = finished (0x6b5da0..0x6b5dc8) |

### Fixture (0x4f bytes copied)

From `match_day_did_club_win` 0x6b7cf0 and the probe:

| Offset | Meaning |
|---|---|
| +0x00 | fixture id (also stored in the injury record +0x09) |
| +0x0c / +0x10 | home / away club id (record +0 / +4) |
| +0x14 | competition |
| +0x1c / +0x20 | home / away Club* (name at Club +4) |
| +0x28 / +0x2a | s16 year / s16 day of year from 0 (record +0xa / +8) |
| +0x43 / +0x44 | s8 home / away goals after 90 min, -1 unplayed |
| +0x45 / +0x46 | s8 half-time score (probe: 0-1 with the only first-half goal at 10') |
| +0x47 / +0x48 | s8 score after extra time, -1 none |
| +0x49 / +0x4a | s8 penalty shoot-out score, -1 none |

0x6b7cf0 decides the winner by +0x49 first, then +0x47, then +0x43.

### Match record (0xd7a bytes)

Filled by 0x729ff0 (engine `edi`, record `esi`):

| Offset | Source | Meaning |
|---|---|---|
| +0x00, +0x04 | fixture +0x0c, +0x10 | home, away club id |
| +0x08, +0x0a | fixture +0x2a, +0x28 | day, year |
| +0x0c..+0x33 | engine +0x1f6.. | four arrays of 5 s16 per side (period stats; not decoded) |
| +0x34 | engine +0xf634 | attendance |
| +0x38 | 0x59af40 | gate receipts |
| +0x3c | staff of engine +0x477a | man of the match (player data id, equals row +4; `pick_man_of_the_match` 0x6d0f80 stores +0x477a at 0x6d108a) |
| +0x4d | engine +0x8ed0 / 11 | last minute played |
| +0x53 | | 1 when the engine state +0x8eb3 is 1 or 4, or a shoot-out event was logged (0x72a3d1, 0x72a407) |
| +0x57 | | events, 4 bytes each, at most 50, ended by 0xff (0x72a4d0) |
| +0x11f + side*0x625 | | team block of side 0 (home) and 1 (away) |
| +0xd76 | 0x923010 | date |

**Events** (+0x57, sorted by `match_stats_compare_events` 0x72b160 on type, then minute): byte 0 side, byte 1 player slot (row index of that side), byte 2 type, byte 3 minute. Types from the event ids of the engine log (0x72a292..0x72a459, jump table 0x72a9dc/0x72a9f4; texts from Data/events_eng.cfg, id = 8000 + n):

| Type | Event ids | Meaning | Overview text (0x71cd94..) |
|---|---|---|---|
| 1 | 140, 211..219, 468 | goal | `%s` |
| 2 | 141 | own goal (slot = the scorer of the own goal, side = his side) | `{} og` 0xa16670 |
| 3 | 143 | penalty goal | `%s` |
| 4 | 142 | missed penalty | `{} m/pen` 0xa16650 |
| 5 | 181..184 | sent off (183 = second yellow) | `{} sent off` 0xa16630 |
| 6 | 22, 23 | injured, had to go off | `{} injured` 0xa16610 |
| 7 | 192 | shoot-out kick scored (0x707ded also adds 1 to engine side block +0xf5bc) | not drawn |
| 8 | 200 | shoot-out kick missed | not drawn |

Yellow cards (185) are not in this list.

**Team block** (0x625 bytes): +0 goals, +1 shoot-out goals (engine +0xf5bc+side*0x36 byte 0, which event 192 counts), +2 goals conceded (probe), then team stats; player rows at +0x71, 20 rows of 0x49 bytes. The row of `slot` of `side` is at `rec + 0x190 + side*0x625 + slot*0x49`.

**Player row** (0x49 bytes, from MATCH_PLAYER `mp` = engine +0x4796 + (side*20+slot)*0x1be, 0x72a7cf):

| Row | From | Meaning |
|---|---|---|
| +0x00 | [mp+0x69] Staff | staff id, -1 empty row; Staff* = [0xae23bc] + id*0x6e |
| +0x04 | | player data id (equals record +0x3c for the man of the match, 0x723724) |
| +0x08, +0x0c, +0x10 | | first, second, common name ids |
| +0x14 | | date of birth |
| +0x1c | | shirt number |
| +0x1d | mp+0x19 | position at the end: 0xfc went off, 0xff did not play, 0xfb empty (0x7233f0) |
| +0x1f | mp+0x1c | injured in this match (read by 0x62c1db) |
| +0x21 | mp+0x0c | goals (ratings panel 0x7236e0) |
| +0x25 / +0x26 | | shots / on target (probe: Kanu 6 / 5, 3 goals) |
| +0x2c | mp+0x24 | yellow cards (probe: the three booked players have 1) |
| +0x2d | mp+0x23 | red card (drawn in the red colour 0xae31a8, 0x72343d..0x7234b2) |
| +0x30 | mp+0x20 | minute substituted off, 0xff none |
| +0x32 | mp+0x22 | minute came on, 0xff none |
| +0x33 | mp+0x17 | minute injured, 0xff none |
| +0x34 | mp+0x21 | minute sent off, 0xff none |
| +0x35 | mp+0x1b | match rating 1..10 (0x723693) |
| +0x36 | float mp+0x51 | condition after the match |

The ratings panel shows each minute as the stored byte + 1 (`inj %d` at 0x72354b..0x723550, also off, sub, on). The minutes of the event list are the same 0-based values (`Match_Events::add_event` 0x6d6f70 stores engine tick +0x8ed0 / 11 at 0x6d70d9..0x6d70f6); a report should add 1 to show what the screens show.

Assists: CM 01/02 keeps none. No row byte follows the scorers' team-mates in the probe, and no event of the log carries a second player for goals (p6 is -1 in every goal of the probe).

### Names

- `match_events_format_player_name` 0x6db2d0, cdecl (record, slot, side, buffer, size, variety 0, 0, clash 2), as the overview calls it (0x71cdca..0x71cde1): the short name ("Kanu", "A.Cole"), longer when two players of the match share it. It reads the name ids of the row and calls `database_format_name_from_ids` 0x53e140.
- Full name: `database_format_staff_name` 0x53dba0, cdecl (Staff*, buffer, size >= 0x69, style 1). A size under 0x69 stops the game with "Database..cpp 15422" (0x53dbc8 -> 0x53e0ce).
- Club name: the string at Club +4; Club* from fixture +0x1c / +0x20.

## 3. Injuries

`Injury::apply_match_effects` 0x62c080 (Injury object at [0xb63d28], called from 0x6b6106) goes through both sides' rows of the record: it sets condition and fatigue from row +0x30..+0x36, and for a row with +0x1f set it takes the knocks of the player from the match injury list (Injury +0x28, nodes: staff id +0, type +4, severity +5; filled by `Injury::record_match_injury` 0x62be00), chooses a type (0x62d140) and records it with `Injury::add_injury` 0x62d250.

After the hook's call of the original:

- `Injury::get_player_injury` 0x62ed70, thiscall (Injury, Staff*): the current injury, a 0x30-byte record (fitness record of 0x1f bytes per staff at [Injury+0], its +0xe indexes the array at [Injury+4]), or 0.
- Injury record (probe and 0x630af0): +0x00 type, +0x09 fixture id where it happened, +0x12 / +0x16 the two club ids, +0x20 Date of the start, +0x28 s16 days to full fitness, +0x2a s16 days to light training (`Injury::format_days_out` 0x630af0 subtracts the days since +0x20).
- Text: `Injury::describe_player_injury` 0x62ee30, thiscall (Injury, Staff*, buffer, size, 0): "twisted knee"; `Injury::format_days_out` 0x630af0, thiscall (Injury, Staff*, buffer, size, to_full 0|1, style 0): "12 days", "3 weeks".
- A player already injured before the match also has a current injury. Report only rows with +0x1f set whose injury record +0x09 is this fixture's id (or +0x20 is the match date). A knock can leave no injury (no record after the call).

## 4. Yellow-card minutes: the engine log

Match_Events is at engine +0x8f7a (`match_engine_get_match_events` 0x700410). `add_event` 0x6d6f70 keeps a ring of 12 entries of 14 bytes at +0x30 and copies each into the log at +0x720 (count s16 at +6, at most 700) (0x6d732d..0x6d7442). Log entry: +0 s16 event id (8000 + n of events_eng.cfg), +4 minute (0-based), +5 player slot, +6 side, +7 / +8 extra player bytes, +9 dword. `fill_match_record` reads the same log (0x72a22f..0x72a489).

The log is alive inside `record_match` 0x7293f0, thiscall (Match_Stats [0xb6b7c0], engine, record), which every match passes through (calls at 0x6b48bc watched, 0x6b4bf9 played in the loop, 0x6b5490, 0x6b5eb1 background, 0x6b6c70 viewer dropped). Event 185 is a yellow card, 183 a second yellow. The player name: Staff* at engine +0x4796 + (side*20+slot)*0x1be + 0x69, or the record row of the same slot after the call.

## 5. Hook design

1. `RT_WRAP(007293f0, ...)`: when the fixture (engine +0x4792) is of interest, keep the minutes of events 185 and 183 for (side, slot), keyed by the record pointer (`rt_arg(1)`).
2. `RT_WRAP(006b5f00, ...)`: `entry = rt_arg(0)`; read fixture (entry +0) and record (entry +0x5f) before the call, call `o_006b5f00`, then read the injuries and send the report. The fixture's score is final in the entry copy (entry +4 +0x43..+0x4a) before the call and in the Fixture after it.
3. Filter: a human manager's club or the league's competition (fixture +0x14).

It fires once per finished match, also for matches that the assistant plays while the manager is on holiday (the probe run), and in a network game on the host whatever channel watched the match: all record and result calls are in `MATCH_DAY::play_matches` on the host. A runtime that calls the original's functions from the hook (the name and injury functions) must save `cpu` around `rt_callback`, as columns.c does.

## 6. Probe run

A temporary runtime file (wraps of 0x7293f0 and 0x6b5f00 that print to stderr; removed again) on build (original data), save /home/claude/fixtures/pre.sav. That save is at 16.8.01 with the manager on holiday, so no match is watched: the assistant played 41 Arsenal matches from 16.8 to 14.12.01 in the run, and each one reached both hooks. A watched match from start.sav was not reached in the time box (the script steps of smoke_run.MATCH_STEPS fit prematch.sav, which is not on this machine), so there is no match screen dump to compare. The scorer lines come from the original's own formatter 0x6db2d0, as the overview panel draws them.

First match, Charlton Athletic 0-4 Arsenal (fixture id 0x57, 16.8.01):

```
log   216 min 10 Kanu (side 1 slot 8)     185 min 11 Fatih Dincer   185 min 20 Jermaine Pennant
log   140 min 54 Kanu   140 min 58 Igors Stepanovs   185 min 66 David Bentley   22 min 75 Fatih Dincer   140 min 86 Kanu
fixture +0x43..: 00 04 00 01 ff ff ff ff   (0-4, half time 0-1, no extra time, no shoot-out)
record events: 1/8/goal/10 Kanu, 1/8/goal/54 Kanu, 1/4/goal/58 Stepanovs, 1/8/goal/86 Kanu, 0/7/injured/75 Dincer
rows: Kanu goals 3 rating 10 (man of the match, record +0x3c = row +4 = 0x2b9); Stepanovs goals 1 rating 8;
      Dincer yellow 1, injured flag 1, off 75, injured 75; McCafferty on 75; Pennant, Bentley yellow 1
injury after the call: Fatih Dincer, twisted knee, light training 12 days, full fitness 3 weeks
      (record: +0x09 fixture 0x57, +0x20 16.8.01, +0x28 21, +0x2a 12)
```

Second match, Arsenal 2-0 Charlton: penalty goal Bergkamp 1' (type 3, log 143) after Kiely's red card 1' (type 5, log 182, professional foul); Vieira 40'. Other matches show more penalty goals (Unsworth, Campbell, Wiltord; no own goal happened in the run), sent off (Watson, Grondin) and injuries with lengths (Luzhny damaged foot 2 weeks, Cygan pulled hamstring 4 weeks, Djordjevic groin strain 2 months). No match of the run went to extra time or a shoot-out; types 7 and 8 and fixture +0x47..+0x4a are from the code only.

## 7. Open

- A watched match with a screen dump (needs a save before a human match day without holiday, or a cup tie for the shoot-out).
- Team block bytes after +2 and the record arrays +0x0c..+0x33 (team stats) are not decoded.
- Whether the overview panel draws an event minute as byte + 1 like the ratings panel (0x71d005.. not read).
