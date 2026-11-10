# Research: a cup tie in two legs, played on consecutive days in one save session (league mediator)

Date: 2026-11-10. No repo code changed. Image: `cm0102 - DB 2002-03.exe` (GS Mod v8, same layout as 3.9.68),
read with capstone (`/home/claude/gsmod/cm0102_2002.exe`). Save: `/home/claude/fixtures/wml.sav` (21.12.2002).
Context: `src/recomp_rt/win/liga_host.c` and `2026-11-09-liga-save-and-fixture.md` (the one-friendly path).

Requirement: leg 1 on 28/12 at club A, leg 2 on 29/12 at club B; on 29/12 every player of both clubs at 100%
condition; match injuries of leg 1 may stay.

How it was checked: a scratch copy of `liga_host.c` with probes, linked with the `build-liga` objects (scratchpad
`twoleg/liga_two.c`), run three times in single-player test mode (`test=1`, the mediator's restore script, Ophus FC
x Xavante Club). Each run went from 21.12 to the end of leg 2 in about 2 minutes. Saves deleted afterwards.

## 1. Two friendlies on consecutive days

| Call | What blocks a second match the next day | Address |
|---|---|---|
| `friendly_is_club_free_on_date` 0x5c6b70 (stdcall Date*, Club*, kind) | Kind 0 gives 1 rest day (jump table 0x5c6dc8, 0x5c6c5e `bl=1`). It asks `find_fixtures` 0x5acbe0 for date-1 .. date+1 (0x5c6c60..0x5c6c98, 0x5c6d7f..0x5c6da3) and answers 0 when any fixture is found. No kind has 0 rest days (1, 2 or 3). So leg 2 always fails the check against leg 1. | 0x5c6b70 |
| `Friendly::add_friendly_match` 0x5c6f00 | Only the stadium of the home side: `is_stadium_in_use` 0x5ae870 for host (at_home=1, 0x5c6ffa..0x5c701e) or opponent (0x5c7023..0x5c704b). No club, date or count check. It first looks up the host's open invitation, `find_friendly_match(NULL, host)` 0x5c6f28..0x5c6f32 (date argument 0), not a match of the date. | 0x5c6f00 |
| `Friendly::process_friendly_reply` 0x5c5f40, state 3 | No check: builds the 0x4f fixture (0x5c6166..0x5c628b) and calls `add_fixture`. | 0x5c5f40 |
| `FIXTURE_MANAGER::add_fixture` 0x5aa680 | Clashes come from `find_fixture_clashes` 0x5ad780, which runs `collect_day_clashes` 0x5adba0 for offsets -1, 0, +1 (0x5adabf..0x5adb11). For a club fixture (+0x3a = 1) 0x5adba0 returns at once for any offset but 0 (0x5adc2d..0x5adc5b). So only the same day counts. | 0x5aa680 |

Consequences:
- The free check refuses leg 2 (run: `free check for leg 2 day 362: home 0 away 0`). `liga_host.c` already ignores
  the result ("trying anyway"); that is the safe way. Do not change the kind: there is no 0-day kind.
- Both fixtures went in: comp 72, 28.12 Ophus x Xavante slice 1, 29.12 Xavante x Ophus slice 1 (both weekend days, so
  slice 1 by 0x5c623c..0x5c6259), and both were played (runs 1 to 3).
- Count limit: none in 0x5c6f00, 0x5c5f40 or 0x5aa680.
- Cancellation: an existing friendly is cancelled only (a) when a fixture added later clashes with it on the same day:
  `add_fixture` inserts the new one and calls `on_friendly_fixture_cancelled` 0x5c6570 for each friendly clash
  (0x5aa988..0x5aa9d0); or (b) by a human on the club fixtures tab (0x4691d0, call 0x46927d). If the new fixture has
  the higher clash code, it is moved instead (0x5aa939..0x5aa983, `find_new_fixture_date` 0x5ab510). Nothing in the
  daily update cancels a dated friendly fixture. A cup replay or a rescheduled league match of A or B on 28/12 or
  29/12 would cancel a leg; the league clubs have no fixture until 03.05.2003 in this save.
- Edge: if the home club of a leg has an open friendly invitation (Arrange Friendly with no date, a human), 0x5c6f00
  reuses that entry (0x5c6f37..0x5c6f3b).

## 2. Player condition (the fitness record)

Injury object I = `[0xb63d28]`. Record of a staff member: `[I] + staff_id * 0x1f` (index = `[staff]`, the staff id;
`shl 5; sub` at 0x62c5d4..0x62c5dd, 0x62c760..0x62c76a).

| Off | Size | Meaning | Evidence |
|---|---|---|---|
| +0x00 | 8 | Date of the last update (day, year, u32) | compared with today at 0x62c76c..0x62c790; written at 0x62cddb |
| +0x08 | s16 | fitness, 0..10000 | new value `di` at 0x62cdd3; grows by `1000 - 12*clamp(load - natural fitness, 0, 100)` a day (0x62cb35..0x62cbf8), slower above 9850 and 9000, cap 10000 (0x62ccdd); drops while injured |
| +0x0a | s16 | match condition, 0..10000 | `get_match_condition` 0x62c510 returns it (0x62c562); a match sets it (`set_match_condition` 0x62bd10 at 0x62bd3c, from `apply_match_effects` 0x62c080 at 0x62c1d6); recovers 500 a day times a fatigue factor (0x62cd72..0x62cdd7), cap 10000 |
| +0x0c | s16 | fatigue (negative = fresh; about -90 in the save) | `get_fatigue` 0x62c3d0; a match adds a delta (0x62bd4c..0x62bdf0, about +35..+50 seen); `recover_fatigue` 0x62c2f0 takes about 13 a day (daily staff update, 0x5ce40d); read by the pick scorers 0x6e2f20 and 0x6e6340 |
| +0x0e | s32 | current injury index, -1 none | 0x62c49c, 0x62c7ca |
| +0x1e | u8 | training load (50 default) | `set_training_load` 0x62c660; init 0x62d056 |

Getters:
- `get_condition` 0x62c590 (thiscall I; staff, as_percent; ret 8): runs `get_player_injury_status` 0x62c400 (which
  runs the daily update 0x62c680), then value = `+0x08 * +0x0a / 10000` (0x62c5e0..0x62c5fb), capped at 9000 when
  the status is 1 (recovering, 0x62c5fd..0x62c608), floor 100 (0x62c613); percent = value*0.01 + 0.5, cap 100
  (0x62c62a..0x62c64c). So 100% needs both words at 10000 (any value >= 9950 shows 100).
- The match engine takes its start condition from `0x62c590(staff, 0)` in `MATCH_PLAYER::setup` 0x6eaea0
  (0x6eb01d..0x6eb03c, floats at match player +0x4d and +0x51).
- `update_player_fitness` 0x62c680 (thiscall I; staff; ret 4): returns at once when the record date is today
  (0x62c77c..0x62c790). Otherwise it applies the days since the record date and writes today's date. If the record
  date were in the future, the day count would be negative and the condition would fall, so never date a record
  after today.

Other writers that matter between the legs:
- `game_daily_staff_update` 0x5ce2d0, run only in the evening slice (0x5cd40b `cmp [0xae2c88],2`, call 0x5cd9f1):
  recover_fatigue (0x5ce40d) and a random condition knock: for a fit player, 1 in max(20, ..) a day, `+0x0a` minus up
  to 3900 through 0x62bd10 (0x5d37bc..0x5d38aa).
- `apply_match_effects` 0x62c080, inside `match_day_apply_match_result` 0x6b5f00 (call 0x6b6106): sets `+0x0a` to the
  end-of-match condition and adds fatigue; match injuries via `add_injury` (0x62c28a, returns to 0x62c28f).

Existing original routines that restore fitness:

| Routine | What it does | Usable? |
|---|---|---|
| `Injury::reset_player` 0x62bfa0 (thiscall I; staff id; ret 4) | ends the current injury (0x62e700), clears the injury history (0x631f90), date = today, +0x08 = +0x0a = 10000, +0x0c = 0, +0x0e = -1, clears +0x12/+0x14/+0x18/+0x1d (0x62bfee..0x62c05f). Only caller: youth regen 0x7abac0 (0x7abc45). | No: ends leg-1 injuries and wipes history and recurring injury data. |
| `Injury::init_records` 0x62cf70 | new game: every record fully fit (0x62d020..0x62d056) | No (whole table, new game) |
| `Injury::end_player_injury` 0x62e700 | ends an injury only | No |
| `set_match_condition` 0x62bd10 | sets +0x0a and adds a fatigue delta (random top-up near the limit, 0x62bde4) | Partly; +0x08 and the date stay |

So the clean way is the same field writes that `reset_player` does, without its injury part: date = today,
+0x08 = +0x0a = 10000, and fatigue back to its value before leg 1.

## 3. When: the day loop between the legs

Day loop 0x5cccd0, one pass per slice (0x5cd2b4..0x5cde2f):
1. new MATCH_DAY for (date, slice): `[0xb67a50]` = new 0x38 object (0x5cd2b4..0x5cd2e9, ctor 0x6b3c10);
2. plays the slice's matches (0x6b4360 > 0x6b7f20 > 0x6db500, team picks at kick-off), results 0x6b5f00;
3. MATCH_DAY destroyed and freed (0x5cd347..0x5cd359). `[0xb67a50]` is not cleared;
4. evening slice only: the daily updates (0x5cd9b5 Injury::daily_update, 0x5cd9f1 staff update, 0x5cdac9 ..);
5. human turn 0x5cde40 (0x5cdbf9, repeated while it returns 1); its screens open only when the date changed
   (0x5cde7d..0x5cdea3), i.e. in the morning pass;
6. slice + 1; after slice 2 the date moves (0x5cdc16..0x5cdc49).

A friendly is never in slice 0 (slice 1 on weekday 5/6, else 2: 0x5c623c..0x5c6259). So on 29/12 the morning pass's
human turn (slice 0) comes after all of 28/12 (leg 1, its result, the evening daily updates) and before the match
day of leg 2 is built and its teams are picked. testrun.c's `win_liga_turn` runs at the start of every 0x5cde40
call, so its first call with today = 29/12 is that point.

Runs (Ophus/Xavante, +0x0a averages over the squad):

| Moment | Not reset (control) | Reset on 28/12 after leg 1 (run 1, Ophus) | Reset in the 29/12 slice-0 turn (runs 2, 3) |
|---|---|---|---|
| after leg 1 (28/12 slice 1) | 9481..9673, min 5870..7559 | 10000 | - |
| 29/12 slice 0, before our step | 9681..9766, min 7377..8736; shown 81..100% | +0x08 of the injured Joe Cole 9994; others 10000 | - |
| 29/12 after the step | - | - | all 100% (0x62c590), fatigue back to -89 |
| leg 2 kick-off (match player +0x51) | - | - | 10000 for all 40 players (run 2 and 3) |

The control shows one night gives only +500 (5%). A reset on 28/12 mostly survives, but it is exposed to the
evening random knock (0x5d38aa) and to the lazy update; the 29/12 slice-0 turn has nothing after it but the match.
The input poll `win_liga_poll` also runs in that turn, but the turn hook is the exact place and runs once per pass.

## 4. Other things that differ for a second match day

| Topic | Finding |
|---|---|
| Red card in leg 1 | A friendly creates no ban at all. `Discipline::process_match` 0x55ca00 sends a friendly to each club's league body (0x55ca47..0x55cad5); `RulingBody::process_match` 0x7e7ff0 marks it a friendly (0x7e8013..0x7e8027) and passes the cards to the body's card handler (vtable +8, 0x7e82ab) only when the comp is the reserve comp `[0x9cf684]` (0x7e8270..0x7e8286). And a league-body ban would not count in a friendly anyway (only body 0, `is_player_banned` 0x55d270). To carry a leg-1 sending off into leg 2, the host must add a body-0 day ban (`ban()` in liga_host.c). Run 3: a 2-day ban from 28/12 for Jamie Carragher: `is_player_banned` comp 72 = 1 on 29/12, and he was not among the 40 match players of leg 2. |
| Bans from the site (`suspend=`) | `apply_bans` gives `fr_day - today + 1` days, so the ban ends before leg 2 (run 2: Ronaldinho, banned 8 days from 21/12, played leg 2). For a tie, use the last leg the suspension covers. |
| Injuries of leg 1 | kept: they come through `add_injury` from 0x62c28a, which the `liga_add_injury` wrap lets through; other injuries stay blocked until P_REPORT, so also the night between the legs. `apply_heals` runs only at START. Leave injured players (record +0x0e != -1) out of the reset: they cannot play (status 2), and a reset would make them return at 100%. |
| MATCH_DAY `[0xb67a50]` | a new object each slice; the old one is freed but the pointer stays. In the runs both days' objects had the same address (0x77ddc210), so a cache keyed on the pointer, or on `[0xb67a50] == 0` (liga_random's `limit_entry` reset), does not see the new day. Reset per leg: `limit_entry`, `end_state`, `end_eng`, `interrupting`, `interrupted_min`, `live_started`, `live_minute`, `paused_view`, `held`. |
| Match records | each leg gets its own record (fixture +8 after 0x6b5f00): 4621 for leg 1, 4622 for leg 2 (run 3); `-1` before. The fixture's +8 is only set by the original, so read it after `o_006b5f00` as today. |
| `is_our()` | matches by clubs and one day; with two legs it must accept both days (and know which leg). `match_finished`/`our_entry` then find the leg of today's match day. |
| 90 s auto-ready, holiday | unchanged: they act on today's match day only. |

## Recommendation (recipe for liga_host.c)

1. Job: `date=` = leg 1; leg 2 = next day (or a `date2=` key). Keep `fr_day[2]`, `leg` (0 or 1).
2. START, after `add_friendly()` for leg 1 (A at home): add leg 2 the same way with B as host at home:
   `m = add_friendly_match(F; club_away, &date2, club_home, 1)` 0x5c6f00, `m+0x18 = 3`,
   `process_friendly_reply(F; m, 0)` 0x5c5f40. Do not call (or ignore) `0x5c6b70` for leg 2: it always answers 0
   next to leg 1. A 0 from 0x5c6f00 means B's stadium is taken on 29/12.
3. `is_our()`: clubs match and fixture day is `fr_day[0]` or `fr_day[1]`; the leg is the index.
4. `liga_apply_result` (0x6b5f00 wrap), our fixture, leg 1:
   - before `o_006b5f00()`: save `+0x0c` (fatigue) of every player of both squads (record `[[0xb63d28]] + [staff]*0x1f`);
   - after it: `record_index[0] = fix+8`, write result 1 (own file or keys), for each red event (record event type 5,
     which includes a second yellow) call `ban(staff, serial(leg2) - today + 1)` (= 2 on 28/12) if the league wants
     the sending off to count; stay in P_RUN; reset the per-match state listed in section 4.
   - leg 2: as today (report, P_REPORT).
5. `liga_turn` (testrun.c human turn): once, when `phase == P_RUN`, leg 1 done and today = leg 2 day (it is the
   slice-0 pass), for every player of both squads (staff +0x61 != 0) whose record +0x0e is -1:
   `memcpy(rec, GAME_DATE, 8); wr16(rec+8, 10000); wr16(rec+0xa, 10000); wr16(rec+0xc, saved_fatigue)`.
   Do not call `reset_player` 0x62bfa0. Do not set the date to tomorrow on 28/12.
6. Site suspensions: give `apply_bans` days up to the last leg the suspension covers.
7. Report: two records (4621/4622 style); the report run needs both indexes if both legs get screenshots.
