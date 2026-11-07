# Attributes per position in the match engine (3.9.68)

Date: 2026-11-07. Follows `2026-11-07-tactic-engine-rules.md` (fit formula, position codes). Source: `/home/claude/game/cm0102.exe` (VA = file offset + 0x400000), disassembled with capstone. The 63 action ratings were derived by a symbolic run of the straight-line block 0x6ef840..0x6f0426 of calc_ratings and checked by hand on ratings 0, 11, 17, 18, 39 and 41. "Inference" marks a conclusion that the code does not show directly.

Notation: `PD` = player data (match player +0x6d). `MP` = match player. `CA` = current ability PD+0x05. Per-point weights are for a typical player (attribute 12, CA 130, mood 0) and are in final rating units: the change of the action rating word for one attribute point.

## Summary

- Every action rating word is `category formula(r, fit)` (loop 0x6f0428). Shots, headers (most), the "Fla/Tec" rating 5 and free kick 53 are category 2: `0.13 r + 3 fit + 418`. There one fit point is worth about 11 Finishing points. In categories 0, 1 and 7 a fit point is worth 2 to 12 attribute points. Only categories 3 and 4 (crossing, passing, technique, running) let attributes outweigh fit. Categories 5 and 6 (Jumping, Agility/Bravery, set pieces) have no fit term.
- Two kinds of attribute float (calc_match_attributes 0x6ec010). Group A (Anticipation, Crossing, Decisions, Dribbling, Finishing, Handling, Heading, Long Shots, Marking, Off The Ball, One On Ones, Passing, Penalties, Positioning, Reflexes, Tackling, Throw Ins, Vision): `0.1 (2 attr + E - mood)`, `E = trunc(0.5 X + 80)` with X = CA plus leadership and morale terms (0x6ec675..0x6ec696, 0x6eca5d..0x6eca80). So one attribute point moves the float 0.2 and four CA points move every group A float as much as one attribute point. Group B (Acceleration, Pace, Agility, Aggression, Balance, Bravery, Corners, Flair, Free Kicks, Jumping, Strength, Stamina, Teamwork, Technique, Versatility, Work Rate): raw byte times 0.5 to 1.0, no CA. A point of Technique, Jumping, Flair or Teamwork moves its float 5 times as much as a point of Finishing or Passing.
- Strongest single levers (per point, typical player): Jumping in rating 21 (Jumping squared, category 6, used in every aerial contest), Technique in 17, 31, 32 (running and passing), Passing in 10, 30, 60 (Passing squared), Tackling squared in 33, 34, and the fit word itself.
- Reflexes, Decisions, Positioning, Off The Ball, Vision, Marking, Work Rate, Flair, Agility, Anticipation and Pace also act as "current ratings" (bytes MP+0x104..+0x10d) that steer decisions, marking, runs and challenges. Five of them carry `fit/3`.
- One On Ones (+0xbd), Bravery outside ratings 35/41/59, Versatility outside the fit scale, and Work Rate outside +0x116 have no other reader in the full engine.
- The runtime picker uses none of this: min(position, side) as fit, no secondary code, no versatility, no CA, its own key lists (section 6).

## 1. Match attribute floats (calc_match_attributes 0x6ec010)

| Float MP+ | Attribute (PD+) | Formula (stored at) | Float per attribute point |
|---|---|---|---|
| 0x71 | Acceleration (0x1b) | 0.667 a + 0.2, a capped by Work Rate + Strength when engine byte +1 is 1, 8 or 0x20; compressed above 12 (0x6edb35..0x6edbce) | 0.67 |
| 0x75 | Aggression (0x1c) | 0.5 a (0x6edc37), later +/- for derby or rival (0x6ee7a2..0x6ee916) | 0.5 |
| 0x79 | Agility (0x1d) | (a x 0.8 above age 39, x 0.9 above 37) x 0.5 + 0.2 (0x6edbda..0x6edc22) | 0.5 |
| 0x7d | Anticipation (0x1e) | group A, then x 0.5 + 5 (0x6eca95..0x6ecbc7); x 0.75 for age > 36 | 0.1 |
| 0x81 | Balance (0x1f) | 0.5 a + 0.2 (0x6edc52) | 0.5 |
| 0x85 | Bravery (0x20) | 0.5 a + 0.2 (0x6edc70) | 0.5 |
| 0x89 | Corners (0x22) | 0.5 a + 0.2 (0x6edc8e) | 0.5 |
| 0x8d | Crossing (0x23) | group A, mood 0.6 (0x6ecbce..0x6ecc01); x 1.025 wide AM/F vs no wide defenders (0x6ecc8b) | 0.2 |
| 0x91 | Decisions (0x24) | group A (0x6eccf0..0x6ecd19) | 0.2 |
| 0x95 | Dribbling (0x26) | group A, mood 0.35 (0x6ecd36..0x6ecd71) | 0.2 |
| 0x99 | Finishing (0x27) | group A, mood 0.67 (0x6ecdce..0x6ece01); x 0.92 when pos and sec are wide (0x6ece1a..0x6ece62) | 0.2 |
| 0x9d | Flair (0x28) | a (x 0.75 / x 0.5 above age 34 / 36) - 0.1 mood (0x6edc96..0x6edcdb) | 1.0 |
| 0xa1 | Free Kicks (0x29) | 0.571 a + 0.2 (0x6edcfb) | 0.57 |
| 0xa5 | Handling (0x2a) | group A (0x6ecf06..0x6ecf26) | 0.2 |
| 0xa9 | Heading (0x2b) | group A, mood 0.6 (0x6ecf3f..0x6ecf5b) | 0.2 |
| 0xad | Jumping (0x2e) | a - mood/30 (0x6edd01..0x6edd19) | 1.0 |
| 0xb1 | Long Shots (0x31) | group A (0x6ecfae..0x6ecfca) | 0.2 |
| 0xb5 | Marking (0x32) | m = group A, then 0.05 m^2.2 + 1 (0x6ecfed..0x6ed043) | 0.65 |
| 0xb9 | Off The Ball (0x33) | group A of (role weight x a) (0x6ed08e..0x6ed310), role weights in the tactic doc 2.4 | 0.16..0.2 |
| 0xbd | One On Ones (0x35) | group A (0x6ed3ec..0x6ed40e); no reader in the full engine | 0.2 |
| 0xc1 | Pace (0x36) | as Acceleration (0x6edd23..0x6ede0d) | 0.67 |
| 0xc5 | Passing (0x37) | group A (0x6ed427..0x6ed441); x 1.0125 wide AM/F vs no wide defenders (0x6ed4de) | 0.2 |
| 0xc9 | Penalties (0x38) | group A (0x6ed531..0x6ed553) | 0.2 |
| 0xcd | Positioning (0x39) | group A (0x6ed589..0x6ed7f5), D-line and wide rules in the tactic doc 2.4 | 0.2 |
| 0xd1 | Reflexes (0x3a) | group A, age-scaled (0x6ed92c..0x6ed98d) | 0.2 |
| 0xd5 | Stamina (0x3c) | 0.65 a + age constant (0x6ede3a..0x6edf0d) | 0.65 |
| 0xd9 | Strength (0x3d) | 0.5 a + 0.2 (0x6ede17..0x6ede32) | 0.5 |
| 0xdd | Tackling (0x3e) | group A, mood 0.67 (0x6ed9a6..0x6ed9c0) | 0.2 |
| 0xe1 | Teamwork (0x3f) | a (0x6edfa4..0x6edfb0), +/- by club relations (0x6eea1f, 0x6eec36) | 1.0 |
| 0xe5 | Technique (0x40) | a, capped 15/17/18/19 by engine byte +1 (0x6edfba..0x6edff5) | 1.0 |
| 0xe9 | Throw Ins (0x41) | group A without mood (0x6ed9d9..0x6ed9ef) | 0.2 |
| 0xed | Versatility (0x42) | a (0x6edffb..0x6ee007) | only the fit scale |
| 0xf1 | Vision (0x43) | group A of a compressed above 10 for CA < 125 (0x6eda08..0x6edad3); x 0.925 with no wide players (0x6edaa9) | 0.2 |
| 0xf5 | Work Rate (0x44) | a plus staff +0x5b / morale terms (0x6ee1e3..0x6ee231) and many status multipliers | 1.0 |

Global modifiers to every group A float: CA, leadership of the captain (tactic doc 3.1), Important Matches (PD+0x2c, 0x6ec525), Consistency (PD+0x21, 0x6ec64a), morale MP+0x100. Corners, Free Kicks and the hidden Dirtiness (foul chance 0x7165b0) are not group A.

Corrections to `2026-11-07-tactic-engine-rules.md` 2.4: the x 0.92 at 0x6ece1a..0x6ece62 is on Finishing (+0x99), not Dribbling. In the pure-keeper block +0xc5 is Passing (not Pace) and +0xdd is Tackling. The x 1.0125 after 0x6ed469 is on Passing (0x6ed4de), not Pace.

## 2. Current ratings (bytes MP+0x104..+0x10d)

Base bytes from calc_ratings 0x6ef5d8..0x6ef807, rolled each tick by roll_current_ratings 0x6f44a0 (`rand(base)`, two rolls kept the higher where marked):

| Current | Base | Base formula | Main readers (count of reads) |
|---|---|---|---|
| 0x104 Pace | 0x10e | Pace + 4, roll adds condition/400 - 25, max of 2 | move_to (4), take_turn (5), compare_action_order 0x6bd840 (2), get_opposition_challenge (2) |
| 0x105 Anticipation | 0x115 | Anticipation + 5 + fit/3 | choose_defensive_off_ball_move (3), compare_action_order (2), resolve_ball_challenge, receive_ball, move_to |
| 0x106 Decisions | 0x10f | Decisions + 2, max of 2 | decide_ball_action (14), get_opposition_challenge (9), find_best_pass_receiver (8), choose_defensive_off_ball_move (7), keeper_try_catch |
| 0x107 Off The Ball | 0x111 | 0.9 OTB + 5 + fit/3 | choose_attacking_off_ball_move (10), find_offside_player (8), take_turn (6), move_to (3) |
| 0x108 Marking | 0x112 | Marking + 4 + fit/3 | get_marking_rating 0x6f4600 |
| 0x109 Flair | 0x113 | 0.05 (Flair + MP+0x17 - 10)^2 (0x6ef6de..0x6ef721) | decide_ball_action (18), get_shot_score (4), pick_restart_taker (2) |
| 0x10a Positioning | 0x110 | Positioning + 4 + fit/3, max of 2 | get_opposition_challenge (8), choose_marking_target (5), choose_defensive_off_ball_move (5), get_marking_rating |
| 0x10b Vision | 0x114 | 0.8 Vision + 5 + fit/3, max of 2 | find_best_pass_receiver (10), decide_ball_action (7), get_shot_score (4) |
| 0x10c Agility | 0x117 | Agility + 5 | receive_ball (4), move_to (2), hold_ball, turn arc 0x6fa140 |
| 0x10d Work Rate | 0x116 | Work Rate + 2 | get_opposition_challenge (8), choose_defensive_off_ball_move (4), take_turn, try_block_shot, try_intercept_ball |

Positioning, Off The Ball, Marking, Vision and Anticipation lose a point for every 3 fit points (truncated). For Positioning, one fit point equals 1.7 attribute points; for Marking 0.5 (its float is steep).

## 3. The 63 action ratings (MP+0x11a + 2i)

`r` from 0x6ef840..0x6f0426 (floats by attribute name, `g` = keeper term: 20 when GK > 15 else 0.75 GK + 5). Final word = category formula (tactic doc 2.3). "W" = per-point weight in final units; "fit" = final units per fit point. Users: direct reads, or "pass[t]" / "shot[t]" / "chal[c]" when a pass type, shot type or challenge code with the same number indexes the array (pass 0x6fb290..0x6fb3b2 for types 9..51, 53, 56..62; shot 0x701443, 0x7014db; challenge table 0x70de54/0x70de18).

| i | r | Cat | W per attribute point | fit | Users |
|---|---|---|---|---|---|
| 0, 1 | (g²/2 + 10 (Han + Pos + Jum + Dec + Ant)) / 6 | 0 | Jum 4.2, Han 0.8, Pos 0.8, Dec 0.8, Ant 0.4 | 10 | i1: keeper in try_intercept_ball 0x6f5fd3, try_block_shot 0x70e28b, keeper challenge 0x70d9db |
| 2, 3, 57 | 10 Hea | 1 / 2 / 2 | Hea 1.0 / 0.26 / 0.26 | 5 / 3 / 3 | indexed only |
| 4 | 5 Hea + 5 Bal | 2 | Bal 0.33, Hea 0.13 | 3 | indexed only |
| 5 | (Agi² + Bal² + Fla² + Tec²)/10 + 20 | 2 | Fla 0.31, Tec 0.31, Agi 0.08, Bal 0.08 | 3 | indexed only |
| 6, 7, 8 | 10 Cro | 3 | Cro 4.2 | 2.5 | i8: crosses in pass 0x6fb022..0x6fb131 (types 6..8, 94) |
| 9, 62 | 5 Pas + 100 | 1 | Pas 0.5 | 5 | pass[9], pass[62] |
| 10, 30, 60 | Pas²/2 | 3 | Pas 7.1 | 2.5 | i30: pass type 90 (0x6fb161); pass[10], pass[60] |
| 11 | 6.67 Pas + 67 | 3 | Pas 2.8 | 2.5 | pass type 93 (0x6faf4d), pass[11] |
| 12 | Tec²/2 | 1 | Tec 6.0 | 5 | receive_ball 0x6f7014, 0x6f7188, 0x6f71db; chal[12] 0x70db1c |
| 13 | 10 Tec | 1 | Tec 5.0 | 5 | receive_ball 0x6f7111 |
| 14 | 5 Tec + Tec²/4 | 1 | Tec 5.5 | 5 | indexed only |
| 15 | 2.5 (Agi + Bal + Tec) + 5 Str | 4 | Str 5.6, Tec 5.6, Agi 2.8, Bal 2.8 | 2.5 | move_to 0x6f0d52 |
| 16 | 3.33 (Bal + Str + Tec) | 4 | Tec 7.5, Bal 3.8, Str 3.8 | 2.5 | hold_ball 0x70ed25 |
| 17 | 2.3 Acc + 4.6 Tec + 0.115 Tec² | 4 | Tec 16.6, Acc 3.5 | 2.5 | move_to 0x6f0d6a |
| 18 | 3.08 (Dri + Pac) + 1.54 Tec + 0.077 Dri² | 4 | Pac 4.6, Tec 3.5, Dri 2.6 | 2.5 | move_to 0x6f0d61 (running with the ball) |
| 19 | 2 Ant + 2 Bal + 0.1 Pac² + 0.2 Tac² | 1 | Tac 0.7, Pac 0.55, Bal 0.5, Ant 0.1 | 5 | chal[19] 0x70da73 |
| 20 | 5 Agi + 5 Bal | 5 | Agi 4.5, Bal 4.5 | 0 | indexed only |
| 21 | Jum²/2 | 6 | Jum 42 | 0 | aerial: try_intercept_ball 0x6f5f94, receive_ball 0x6f70f7, chal[21] 0x70d98d, try_block_shot 0x70e242 |
| 22, 23 | 10 Fin | 2 | Fin 0.26 | 3 | get_shot_score 0x700fce, 0x70106c, 0x70116e |
| 24 | 5 Fin + Tec²/4 | 2 | Tec 0.78, Fin 0.13 | 3 | get_shot_score 0x7012df |
| 25 | 5 Fin + 5 Tec | 2 | Tec 0.65, Fin 0.13 | 3 | get_shot_score 0x701188 |
| 26, 27 | 4 Fin + 2 Pas + 0.2 Tec² | 2 | Tec 0.62, Fin 0.10, Pas 0.05 | 3 | get_shot_score 0x700fe6, 0x701114, 0x7012c0 |
| 28 | 3.3 Fin + 1.7 Pas + 0.08 Fla² + 0.17 Tec² | 2 | Tec 0.52, Fla 0.26, Fin 0.09 | 3 | get_shot_score 0x70101b |
| 29 | 5 Fin + 5 Str | 2 | Str 0.33, Fin 0.13 | 3 | get_shot_score 0x701036, 0x70113e |
| 31, 32 | 5 Pas + Tec²/4 | 3 | Tec 12.6, Pas 2.1 | 2.5 | pass[31], pass[32] |
| 33 | 2.5 Ant + 2.5 Bal + Tac²/2 | 1 | Tac 1.7, Bal 0.6, Ant 0.1 | 5 | chal[33] 0x70da30 |
| 34 | Tac²/2 | 1 | Tac 1.7 | 5 | chal[34] 0x70d9ed |
| 35 | 0.45 Bra² | 1 | Bra 1.4 | 5 | indexed only |
| 36 | 4 Agi + 4 Ant | 1 | Agi 1.0, Ant 0.2 | 5 | try_intercept_ball 0x6f5faf, try_block_shot 0x70e25d |
| 37, 42, 47..50 | 200 (no attribute) | 1 | none | 5 | i37: try_intercept_ball 0x6f5f6d, receive_ball 0x6f6f57, chal[37], try_block_shot 0x70e214; 42..50: chal[42..50] 0x70dab6..0x70db13 |
| 38 | 5 Bal + Str²/4 | 1 | Bal 1.25, Str 0.8 | 5 | indexed only |
| 39, 40 | (g²/2 + 10 Han + 10 Agi) / 3 | 7 | Agi 1.3, Han 0.5 | 7 | get_save_score 0x70044e, 0x700440 |
| 41 | (g²/2 + 10 Han + 10 Bra) / 3 | 0 | Bra 4.2, Han 1.7 | 10 | keeper: try_intercept_ball 0x6f5fe0, try_block_shot 0x70e298, challenge 0x70d9db |
| 43, 46 | 10 Str + 200 | 1 | Str 2.5 | 5 | chal[43], chal[46]; i46 receive_ball 0x6f70e5 |
| 44, 45 | 400 | 1 | none | 5 | chal[44], chal[45]; i45 also the 1-in-2 fallback of chal 19/33/34 when that rating is below 2 (0x70da15) |
| 51 | 5 Pen + 100 | 5 | Pen 1.8 | 0 | penalty in get_shot_score 0x700d25 |
| 52 | Cor²/2 | 5 | Cor 5.6 | 0 | pass type 52 (corner, 0x6fb197) |
| 53, 55 | FK²/2 | 2 / 5 | FK 0.5 / 7.3 | 3 / 0 | free kicks (pass type 55, case 0x6fb17d) |
| 54 | 10 Thr | 5 | Thr 3.6 | 0 | pass type 54 (throw-in, 0x6fb1b0) |
| 56 | (Bal² + Str²)/4 | 5 | Bal 2.8, Str 2.8 | 0 | indexed only |
| 58 | 4 Fin + 60 | 1 | Fin 0.4 | 5 | indexed only |
| 59 | (Agi² + Bra²)/4 | 6 | Agi 5.4, Bra 5.4 | 0 | receive_ball 0x6f7195, 0x6f71cc |
| 61 | 10 Hea | 3 | Hea 4.2 | 2.5 | headed pass, pass types 91, 92 (0x6faf3c) |

Other direct float reads in the full engine (outside the ratings): Reflexes in the save roll `rand(2 Ref + GK + 10)` (0x700a4f); Handling and Consistency in keeper_try_catch (0x70d444..0x70d465); Handling in try_intercept_ball (0x6f5d14); Agility, Balance, Technique in get_shot_score (0x701519..0x70167c), Long Shots and Free Kicks there (0x701af1, 0x701b13); Dribbling, Finishing, Flair, Long Shots, Teamwork, Free Kicks, Heading in decide_ball_action (0x7114da..0x712d7e); Vision, Crossing, Finishing, Flair, Technique, Jumping, Teamwork, Throw Ins of team-mates in find_best_pass_receiver (0x6c70f7..0x6c8355); Passing in pass (0x6fadd2); Acceleration, Dribbling, Technique, Stamina in move_to (0x6f2cb4, 0x6f29a1, 0x6f1ec3, 0x6f3d4e); Aggression in get_opposition_challenge, get_challenge_score (0x70d77a) and react_to_foul_decision; Stamina in drain_stamina (0x6f5756); Strength and Agility in roll_challenge_injuries (0x6d026a, 0x6d0366).

## 4. Who gets the situation

Full engine (every human match): no function chooses a player by position. The ball holder decides (decide_ball_action 0x7109f0), the receiver is the best-scored team-mate (find_best_pass_receiver 0x6c6a30, from space, Vision and Decisions), and challenges, interceptions, blocks and headers go to the players whose cells the ball reaches (try_intercept_ball, try_block_shot, resolve_ball_challenge 0x6c9cd0). So the position only decides where a player stands (tactic cell, tactic doc 1.3/1.4). Set pieces: pick_restart_taker 0x6ceb90 prefers the selection's named taker (0x897990 at 0x6cedcf, 0x6cee1c) and scores the others by Corners, Free Kicks, Penalties, Throw Ins, Jumping and current Flair (0x6cee2b..0x6cf546).

Quick result engine only (AI v AI, quick_simulate_match 0x6beeb0; never a human match), the pickers weight by line:

| Picker | Line weights | Attributes |
|---|---|---|
| pick_shot_taker 0x6c2050 | SW 0.4, D 0.45, DM 0.5, M 0.75, AM 0.85, F central 1.1, F wide 1.0; x 1.4 at CA > 140, x 0.6 at CA < 60, else x CA/100; x 0.7 on a Consistency roll | penalty rand(Pen); 1 in 7 rand(FK + 15); else 2/3 rand(0.1 Fla + 0.45 Dri + 0.35 LS + 0.35 Ant + Fin + 18), 1/3 rand(0.25 Str + 0.75 Jum + Hea + 10) (0x6c2198..0x6c2297) |
| pick_assist_provider 0x6c23f0 | SW 0.15, D 0.2, DM central 0.3 / wide 0.5, M central 0.8 / wide 0.65, AM 1.05 (0x6c2440..0x6c24d0); F not decoded | rand(Vis + Pas + Cro + 5), FK, or rand(Hea + 5) (0x6c2661..0x6c26db) |
| pick_tackling_defender 0x6c2880 | SW 1.2, D 1.2, DM 0.65, M 0.5, AM 0.35, F 0.25 / 0.15 | Work Rate, Positioning, Tackling: > 15 x 1.1, < 5 x 0.95 (Work Rate > 10 x 1.05) (0x6c2956..0x6c29e1) |

## 5. Attributes that matter per position

The rank is an inference: which situations a slot meets (from its cell) times the per-point weights above. Code facts that differ by slot are cited. For every slot, the fit word adds 2.5 to 10 final units per point to nearly every rating (sections 3, tactic doc 2.2), so a natural position (fit 0) comes first; CA lifts all group A floats (0.05 per point).

| Slot | Main situations | Attributes, most weight first | Slot-specific code |
|---|---|---|---|
| GK | saves, claims, rushes, catches | Jumping (i1, 4.2/pt), Agility (i39/40 1.3, i59, i36), Bravery (i41 4.2), Handling (i1/39/40/41, catch 0x70d450), Reflexes (save roll 0x700a4f), Decisions, Positioning (i1 0.8 each; current Decisions in keeper_try_catch), Anticipation, Consistency (catch 0x70d444) | GK rating > 15 counts as 20 (0x6eecbe); One On Ones and Kicking have no reader |
| SW | as DC, deeper | as DC; Positioning weight of a D-line slot | sweeper default cells (tactic doc 1.3) |
| DC | aerial duels, tackles, marking, interceptions, clearances | Jumping (i21, 42/pt), Tackling (i33/34 1.7, i19 0.7), Positioning (current x8 in challenges, marking), Marking (current, steep float), Strength (i43/46 2.5, i15, i38, i56), Heading (i61 4.2, i2), Decisions, Work Rate, Anticipation (current), Balance (i19/33/38/56), Bravery (i35, i59), Pace | Positioning x 0.875 / x 0.95 when pos or sec is D and the other line is far (0x6ed6b3..0x6ed7c0) |
| DL / DR | as DC plus wide running and crosses | Tackling, Jumping, Positioning, Marking, Pace and Acceleration (i18, i17, current Pace), Crossing (i8 4.2), Strength, Heading, Work Rate, Stamina, Technique | Positioning x 1.04 wide D (0x6ed5a4); fit uses D only, not WB (0x6eed5c); Finishing x 0.92 if sec also wide |
| WB (DM wide) | wide running, crosses, tackles | Pace, Acceleration, Technique (i17/i18), Crossing, Tackling, Work Rate, Stamina, Positioning, Dribbling | fit: WB rating when sec is a wide DM..F, D when sec is wide D/SW, else DM (0x6eede8..0x6eef40); Positioning x 1.0325 wide DM; OTB x 1.025 |
| DMC | tackles, interceptions, short passes | Tackling (i33/34), Positioning, Decisions, Work Rate (current), Passing (i10/30/60 Pas², 7.1), Technique (i12/13/31/32), Anticipation, Jumping (i21), Strength, Teamwork, Stamina | OTB weight 0.9 (0.85 when DM = 20) (0x6ed0a5..0x6ed158) |
| MC | passing, receiving, pressing, some shots | Technique (i31/32 12.6, i12/13, i17), Passing (Pas² 7.1, i11 2.8), Vision and Decisions (current, receiver search), Work Rate, Teamwork, Off The Ball, Stamina, Tackling, Long Shots, Flair | fit line term max(M, AM - 5) (0x6eef53) |
| ML / MR | wide running, crosses, dribbles | Technique (i17), Pace and Acceleration (i18/i17, current Pace), Crossing (i8), Dribbling (i18), Passing, Agility, Off The Ball, Stamina, Work Rate | OTB x 1.04 wide (0x6ed16a..0x6ed200); Finishing x 0.92 (both wide) |
| AMC | final pass, shot, dribble | Technique (shots i24..28, i31/32, i17), Flair (current Flair x18 in decide_ball_action, i5, i28), Vision (current), Passing, Decisions, Off The Ball, Finishing, Long Shots, Agility, Balance | fit line term `-1.5 (20.5 - 0.05 AM x F)`: needs the F rating, or Free Role with free role Yes (0x6eefd5..0x6ef048); OTB weight 0.95 |
| AML / AMR | wide running, crosses, cut-in shots | Technique, Pace, Acceleration, Crossing, Dribbling, Off The Ball, Flair, Agility, Finishing, Passing | OTB x 1.04; vs no wide defenders Crossing x 1.025, Passing x 1.0125, OTB x 1.025; Finishing x 0.92 (both wide) |
| FC | shots, headers, runs, holding the ball | Technique (shots, i17, i16), Jumping (i21), Off The Ball (current x10 runs, offside x8), Strength (i29, i16, i15), Finishing (shots, weak per point), Heading (i61), Flair, Anticipation, Pace, Acceleration, Balance, Agility | OTB weight 1.0 (highest); F rating in fit (0x6ef070) |

Hidden attributes: Consistency (keeper catch, side strength), Important Matches and Consistency (all group A floats via 0x6ec525/0x6ec64a), Versatility (fit scale `1.079 - 0.0395 V`, 0x6ef5af), Natural Fitness (0x6f5899 recovery), Injury Proneness (not in the match code traced here), Dirtiness (fouls 0x7165b0), Corners/Penalties/Throw Ins/Free Kicks (set pieces). One On Ones: no reader in the full engine.

## 6. The runtime's Pick best team

`src/recomp_rt/win/picker.c` does not call the original pick 0x6e2000 or its scorer 0x6e2f20. It scores `value = average of the key shown attributes x fit / 20` (picker.c `value`, `pick_score.h` `pick_value`) and assigns with the Hungarian method. Best XI (`best_xi.c`) and squad depth use the same `value`. Attribute colours (`columns.c` `columns_attribute_colour`) are only value bands 1..5, 6..10, 11..15, 16..20; they say nothing about position.

Differences from the engine that can pick a penalised player or miss engine attributes:

| # | Picker | Engine | Effect |
|---|---|---|---|
| 1 | fit = min(position rating, side rating) (`fit_bit`) | penalties add: `1.5 (20 - line) + (20 - side)` | line 15 + side 15 = fit 15 in the picker (as line 15 + side 20), but -12.5 against -7.5 in the engine |
| 2 | only the primary code +0x12d | also the secondary +0x14e: `0.75 (20 - line2)` when it differs, and the side2 term always | a player perfect for the primary slot can be penalised for the with-ball role; the picker never sees it |
| 3 | no Versatility | fit x (1.079 - 0.0395 Versatility) | a versatile player (factor 0.29 at 20) is penalised far less; the picker treats him as any other |
| 4 | D slot with a side: max(D, WB) | D only (0x6eed5c) | a WB 20 / D 10 player gets fit 20 at DL/DR in the picker, line penalty -15 in the engine |
| 5 | DM with a side: max(DM, WB) | WB only when sec is a wide DM..F; D when sec wide D/SW; else DM | same kind of error for DML/DMR |
| 6 | M: M rating | max(M, AM - 5) | picker underrates AM players at M (minor) |
| 7 | AMC: AM rating | `-1.5 (20.5 - 0.05 AM x F)` (Free Role with the instruction) | an AM 20 / F 1 player: picker fit 20, engine line term -29 before scaling. The largest gap |
| 8 | CL/CR side bits: Centre (+0x19) | max(Centre, Left/2) or max(Centre, Right/2) | small |
| 9 | GK: GK rating linear (needs 10) | GK > 15 counts as 20 | picker prefers GK 20 over GK 16; engine treats them alike |
| 10 | score = avg x fit / 20 (multiplicative, fit < 10 only as a last resort) | fit adds 2.5..10 units per point to each rating, often more than 5 attribute points | the picker trades fit for attributes far more readily than the engine rewards |
| 11 | no CA | CA enters every group A float (0.05 per point) | a high-CA player is better at Finishing, Passing, Tackling, Heading, Positioning, Decisions, Vision... than his shown numbers say |
| 12 | every shown attribute weighs the same | group A attributes count 0.2 per point, group B (Technique, Jumping, Flair, Teamwork, Agility, Pace...) 0.5..1.0 | the picker overweights Finishing/Passing/Tackling gaps and underweights Technique and Jumping |
| 13 | key lists (Q138..Q140) | section 5 | GK misses Bravery, Decisions; DC misses Decisions, Work Rate, Anticipation; DL/DR misses Jumping, Acceleration; DMC misses Decisions, Technique; MC misses Creativity (Vision); ML/MR misses Acceleration; AML/AMR use the AMC list (no Crossing, Pace, Acceleration, OTB); FC misses Jumping, Heading, Strength, Flair, Acceleration |
| 14 | hidden attributes not used | Versatility, Consistency, Important Matches | see section 5 |

The original AI scorer 0x6e2f20 is also different from the engine: it rates the slot through the table 0xa15cfc (-150, -124, -107, -84, -60, -50, -40, -30, -20, -10, 0, 10 ... 100 for ratings 0..20) on the line rating (0x6e30a0..0x6e3415), uses side ratings and feet (PD+0x30, +0x3b), and subtracts 5..15 for Acceleration or Pace below 10 (0x6e3ba4..0x6e3bcb); it reads no other attribute. It is not called by the runtime.

## Not checked

Which pass type and challenge code each game situation produces (the indexed ratings 2..5, 9, 10, 14, 20, 31, 32, 35, 38, 53, 55, 56, 58, 60, 62 have no direct reader; they are reached only through the pass, shot and challenge indexes, and which codes are emitted was not traced). The meaning of engine byte +1 (caps for Acceleration, Pace, Technique) and of MP+0x17 (Flair base byte). The full arithmetic of get_save_score, get_shot_score and get_opposition_challenge beyond the reads listed.
