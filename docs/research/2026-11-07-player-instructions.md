# Player instructions in the match engine (3.9.68)

Date: 2026-11-07. Source: the generated C of 3.9.68 (`build/recomp/gen/fn_*.c`, instruction comments) and `/home/claude/game/cm0102.exe` for constants and strings (VA = file offset + 0x400000). Every fact has an address. "Inference" marks a conclusion the code does not show directly. Companion docs: `2026-11-07-tactic-engine-rules.md` (block layout, fit), `2026-11-07-attributes-per-position.md` (match floats, current ratings, the 63 action ratings), `2026-11-07-home-away.md` (team instructions), `2026-11-07-tactic-optimiser-hooks.md` (setter 0x5b5290).

Notation as in the companion docs. `MP` = match player, `PD` = player data (MP+0x6d). `X_f` = match float of attribute X (group A floats are `0.1 (2 attr + E - mood)` with `E = trunc(0.5 X + 80)`, so one attribute point moves them only 0.2; Technique, Teamwork, Flair, Jumping floats move 1.0 per point; Pace 0.67, Strength, Balance, Aggression 0.5). `X_cur` = the rolled current rating byte (MP+0x104..+0x10d). `rand(n)` = `utils_random` 0x90cfc0, 0..n-1, and 0 for n = 0 (0x90cfc6). `d` = distance in grid cells (table 0xa15e44, Euclidean on the 9 x 12 grid). "His goal", "attacking third" are seen from the player's side.

## Summary

| Instruction | Engine effect (address) | Rule for the optimiser | Confidence |
|---|---|---|---|
| Passing Short / Direct / Long (Team = team word) | Only when the passer is outside his attacking third (0x6c717a). Shifts the short-pass option (pass type 11, d <= 2) by +250 / -750 / -1000 and the long option (type 30) by -250 / +500 / +1000 (0x6c71db..0x6c7237). Type 30 needs `4 <= d <= 5 - (21 - Str_f)/6`, which no Strength float (max 10.2) meets (0x6c85c4..0x6c8600), so Long and Direct only make the short pass less likely. Mixed: no read. | Short pass = i11 `6.67 Pas_f + 67` (Passing only); the passes that win instead are type 31 `5 Pas_f + Tec^2/4` (Technique 12.6/pt) and type 60 `Pas_f^2/2`. Short or Mixed for high-Passing / low-Technique players; Direct only when Technique >= ~17 (i31 then reaches i11). Inference from the ratings, no EV check. | High (effect), low (rule) |
| Pass to Left / Centre / Right (R/L/C) | +1000 to the receiver score of team-mates in that channel: Left cols 0..2, Right cols 6..8 (mirrored for the away side), Centre = not on a wing and not in a cut-in cross position (0x6c7ba9..0x6c7c4c). R/L/C 0x20: no read. | No passer attribute. Point it at the channel of the best receivers (inference). | High / no engine-backed attribute rule |
| Tackling Easy / Normal / Hard (Team = team word) | Challenge weight w = 0.5 / 2.0 / 4.0 (0x6c8979..0x6c89f8); a player attempts a challenge when `rand(trunc(k / w')) < Pos_cur + WR_cur - dist` (0x6c8d8f..0x6c8ddf, k = 10, w' = w x Aggression, Decisions and condition terms 0x6c8a3f..0x6c8b03). Foul chance per challenge does not read it (get_foul_chance 0x7165b0: Dirtiness MP+0xff and anger). | Normal is near-saturated (rand(~5) vs Pos_cur + WR_cur ~16..20), so Hard adds few attempts; Easy cuts attempts sharply. Easy for players with weak challenge ratings (Tackling^2 in i33/i34) or high Dirtiness; Normal by default; Hard only at home for strong tacklers (away foul factor, home-away doc). | High (effect), medium (rule) |
| Pressing Yes / No (Team = team word) | Yes (or Team with team Yes) closes down any ball within 1.5 cells (1.995 when `WR_cur > rand(10)`), also for D/SW who never close down otherwise (0x7155d4..0x715753, 0x71578c). Every move costs `x (1.55 - 0.025 Stamina_f)` condition (0x6f3ee8..0x6f3f6b). | Extra drain = 55 - 2.5 Stamina_f percent, `Stamina_f = 0.65 Stamina + c(age)` (c 7.5 at 24..29, 7.25 at 20..23, 7.0 at 30..33, 6.75 under 20, 5.75 at 34..35, 4.75 at 36..38). Yes when extra drain <= 10%: Stamina >= 17 (age 20..33), >= 18 (under 20), >= 19 (34..35), never at 36+. Work Rate raises the radius (P(1.995) = 0.75 at WR 20, 0.3 at WR 5). | High |
| Free role Yes | (a) Central AM slot (AM CL/C/CR): fit line term uses the Free Role rating instead of the F rating, `trunc(-1.5 (20.5 - 0.05 AM x FR))` (0x6eefd5..0x6ef048). (b) Any slot, team in possession, outside the attacking third: when `rand(FR) >= rand(5)` he leaves his tactic cell for the best neighbour cell (choose_move_cell flags 0xc) (0x714273..0x7142d7). | Yes for a central AM when Free Role rating > F rating (strict fit gain, e.g. AM 20 / F 10 / FR 18: -15 -> -3). No for every other slot: roaming only moves him off his cell (FR 20: 90% of decisions, FR 10: 80%, FR 1: 20%). | High (a), medium (b) |
| Forward runs Yes | The off-ball target becomes the opponents' goal line, column pulled to the centre, then pulled back by the offside margin, when `OTB_cur > rand(k)`; k = 0 for centre M/AM/F/SW, 16 for every non-centre slot (CL, CR, wide), 18 DM C, 20 D C (0x71464f..0x7147ba). Replaced by the side's pressure flag when counter attack is on (0x7146af). The runner is a +40 marking target for the opponents (0x6bcada). No stamina term. | Frequency, not quality: P(run) ~0.95 (centre M/AM/F), ~0.55 (k 16), ~0.52 (DMC), ~0.47 (DC); Off The Ball moves it little (0.18 of base per point). Yes for F and AM; No for D and DM C unless attacking (they leave their cell half the time). Off The Ball also keeps him onside (target pulled back when OTB_cur != 0) and avoids offside passes (0x6c74a0). | High (effect), medium (rule) |
| Run with ball Yes | Run score += `300 x dribbles_this_match + 10 P + 4000 - pass_score + Flair_cur x Dri_f x Teamwork_f` (0x71297f..0x712a93), when fewer than 2 opponents in his cell, d to goal >= 2, not in the goal mouth, and (with an opponent in the cell in his own half) `rand(2 Dec_cur + 20) < d` (0x7129d7..0x712a3f). | The run is resolved in move_to by i18 `3.08 (Dri_f + Pac_f) + 1.54 Tec + 0.077 Dri_f^2`, i17 `2.3 Acc_f + 4.6 Tec + 0.115 Tec^2`, i15 (attributes doc). Yes when i17 + i18 are high: Technique and Pace/Acceleration lead (Tec ~20/pt, Pace 4.6/pt); Dribbling itself 2.6/pt. No for low-Technique players (inference: no EV check). | High (effect), medium (rule) |
| Hold up ball Yes | +3500 to the hold score in the opponents' half when the goal is not in his view arc (0x712b83..0x712c05). | Hold-ball contest uses i16 `3.33 (Bal_f + Str_f + Tec)` (0x70ed25, cat 4): Technique 7.5/pt, Strength and Balance 3.8/pt each. Yes for forwards with high Technique + (Strength + Balance)/2. | High (effect), medium (rule) |
| Long shots Yes | Shot score += `2 P + 400 rand(trunc(LS_f))` (about +3000..+3600) when `2 <= d < 4.5` from goal, any column (0x712c33..0x712c8d). | Shot quality from range: penalty `rand(min(30000, (0.6 d + 1.5)^7)/2 x max(0.2, 1 - 0.025 (Flair_cur + LS_f)))` (get_shot_score 0x701aa0..0x701bb6). One Long Shots point = 0.005 of that factor; CA and Flair matter as much. Yes only for the side's best (LS_f + Flair_cur) players with good shot ratings (Technique); No otherwise. No fixed threshold. | High (effect), low (threshold) |
| Through balls Yes | Passer's instruction, for receivers outside their own half: with a clear run on goal (0x6cb780 = 1 / 2) receiver score +2000 / +4000 extra and the lead-pass threshold -2000 / -4000 extra; otherwise +500 / -500 (0x6c6f2a..0x6c6fc2). Lead pass when `rand(6 T) <= 3.8 Pace_cur(rec) x Ant_cur(rec) x Vis_cur(passer)` (0x6c7247..0x6c72c9). No: no read. | More lead passes and more passes to runners. Benefit grows with passer Vision and receivers' Pace and Anticipation; receivers' Off The Ball cuts offside risk. Yes for high-Vision passers when the forwards are quick. No threshold derivable. | High (effect), low (threshold) |
| Cross ball Yes | Wide players (primary and secondary on L or R): run +2000 in the attacking third on the wing, +500 run / -250 pass with Run Yes outside it, stop running at the byline (0x713154..0x71320c, 0x712b2d); off-ball target = byline corner (0x7143f5..0x71463e); byline cross pass +1500 extra (0x71331a); cross rating +13 for a human club's wide DM/M/AM at the byline (pass 0x6fafed..0x6fb031). Any passer: cross options +100 Teamwork_f + 500 (0x6c7b41). Any receiver on a wing in the opponents' half: space x 1.5 (0x6c7eff). | Cross rating i8 = `10 Cro_f`, cat 3 (4.2 per Crossing point); the +13 is worth 3 Crossing points. Yes for wide DM/M/AM with good Crossing and Teamwork when the box has jumpers (high-cross option uses the receiver's Jumping). No for low Crossing. No fixed threshold. | High (effect), medium (rule) |
| Set pieces attacking Forward / Back | Forward: goal mouth (cols 3..5, two end rows); Back: halfway row; Normal: tactic table cell; at corners (0x6c44fd..0x6c4671) and free kicks with the countdown set (0x6c4bd5..0x6c4d7f); held for the countdown (get_player_target_cell 0x6c2cbd). | Forward for the best aerial players: goal-mouth receivers get `+4000 - 1000 d + 100 Jum_f` (0x6c7739..0x6c775e) and aerial contests are i21 Jumping^2 (42/pt), then Heading (i61). Back for the slowest / worst in the air. | High |
| Set pieces defending Forward / Back | Back: own goal mouth; Forward: halfway row (0x6c454d, 0x6c45f5, 0x6c4c25, 0x6c4d14). Not for the goalkeeper (0x716313). | Back for the best Jumping/Heading/Strength defenders; Forward for one quick forward (outlet). | High (placement), medium (rule) |
| Marking Zonal / Man / None (+ man-marking target) | Cell-strength rating: Zonal = Positioning_cur, Man and None = Marking_cur (get_marking_rating 0x6f4600). Man: target from the formation, stands in the target's cell (0x7154f2); zonal with a target stands goal-side unless the target out-jumps rand(21) (0x7154fa..0x715564). None: no marking target (0x6ba1c1, 0x6bc078). | Marking_cur base (`0.05 m^2.2 + 5 + fit/3`, 24..37) beats Positioning_cur base (19..23) for nearly everyone, so Man/None rate higher in cells; Man also follows the target. Man for good Marking players on a dangerous opponent. No clear EV rule. | High (effect), low (rule) |

Instructions with no engine read at all (setting them is the same as not setting them): passing Mixed 0x2, pass to R/L/C 0x20, tackling Normal 0x400 (Normal is the 2.0 default), pressing No 0x4000 (it only removes Team), set pieces Normal 0x10000 / 0x40000, free role No, forward runs No, run with ball No, hold up ball No, long shots No, through balls No (hi 0x2), cross ball No (hi 0x8). Found by listing every call of the getter 0x5b5270 and of `MATCH_PLAYER::get_instructions` 0x7163c0 in the engine and the bit each one tests (section 1).

## 1. Where the word is read

The engine never reads `+0x188b` directly. Every read goes through `Formation::get_player_instructions` 0x5b5270 (thiscall on `engine + 0x91e2 + side x 0x18e3`, arg = slot MP+0x19, returns edx:eax) or the wrapper `MATCH_PLAYER::get_instructions` 0x7163c0. No MATCH_PLAYER field caches the bits.

High dword (dialog 0x8a5330, strings 0xa8beac " Try Through Balls", 0xa8bea0 " Cross Ball", "No" 0x98e8cc, "Yes" 0x98e8d0): through balls Yes = hi 0x1, No = hi 0x2 (0x8a6865..0x8a68c0, 0x8a68d4..0x8a6927); cross ball Yes = hi 0x4, No = hi 0x8 (0x8a697c, 0x8a69e7). Default word of a new block: lo 0x15552221, hi 0xa (0x5b28cd, 0x5b28d6, 0x5b2a65): passing Team, R/L/C, tackling Team, pressing Team, set pieces Normal, every Yes/No group No.

| Read at | Function | Bits | Section |
|---|---|---|---|
| 0x6c6f2a, 0x6c6f75, 0x6c6f9f | find_best_pass_receiver 0x6c6a30 (passer) | hi 0x1 through balls | 7 |
| 0x6c718d, 0x6c71cd, 0x6c71f3, 0x6c7219 | same (passer) | 0x1 Team, 0x10 Long, 0x8 Direct, 0x4 Short | 2 |
| 0x6c7b41 | same (passer) | hi 0x4 cross | 9 |
| 0x6c7ba9, 0x6c7bef, 0x6c7c2d | same (passer) | 0x40 Left, 0x100 Right, 0x80 Centre | 3 |
| 0x6c7eff | same (receiver) | hi 0x4 cross | 9 |
| 0x6c897b, 0x6c89c0, 0x6c89da | get_opposition_challenge 0x6c87e0 | 0x200 Team, 0x800 Easy, 0x1000 Hard | 4 |
| 0x6f3ee8, 0x6f3f1e | move_to 0x6f09f0 | 0x8000 Yes, 0x2000 Team | 5 |
| 0x7156e1, 0x71571b | choose_defensive_off_ball_move 0x714d40 | 0x8000, 0x2000 | 5 |
| 0x6eeffb | calc_ratings 0x6eecb0 | 0x200000 free role | 6 |
| 0x714273 | choose_attacking_off_ball_move 0x713fc0 | 0x200000 | 6 |
| 0x71479f, 0x716432 (0x7163f0) | same; has_marking_priority_flag 0x7163f0 | 0x800000 forward runs | 8 |
| 0x7143f5 | choose_attacking_off_ball_move | hi 0x4 | 9 |
| 0x71297f, 0x712b2d, 0x712b83, 0x712c33, 0x713154, 0x71331a | decide_ball_action 0x7109f0 | 0x2000000 run, hi 0x4, 0x8000000 hold, 0x20000000 long shots, hi 0x4, hi 0x4 | 10, 11, 12, 9 |
| 0x6fafed, 0x6fb25b | pass 0x6fad40 | hi 0x4 | 9 |
| 0x716299, 0x7162e9, 0x71634f, 0x71639f | get_attacking / defending_set_piece_role 0x716270 / 0x716310 | 0x20000, 0x40000000, 0x80000000, 0x80000 | 13 |
| 0x6dd0ce, 0x6dd1ec, 0x6de272, 0x6de323, 0x6dea6c, 0x6deb29, 0x6e080d, 0x6e11bb, 0x6e1b65 | MATCH_MAN (pick_team, set_computer_instructions 0x6ddab0, choose_computer_tactic, make_substitutions, reassign_positions) | copies and Team-bit tests | computer sides only, not traced |

### 1.1 Obedience: Teamwork decides whether run, hold and long-shot instructions are used

decide_ball_action 0x7109f0 reaches the instruction block (0x71294b, run / hold / long shots) only when `rand(trunc(Teamwork_f)) != 0` (0x7126ee..0x712704); when it is 0, a forward (position bit 0x40) always improvises, another player improvises when also `rand(4) == 0` (0x71270a..0x712726). Improvising adds its own run term `Dri_f^3 + ...` (0x71281c..0x712847) or a long shot `+2500 + 2 P + 400 rand(LS_f)` from 2..4.5 cells in the central columns with Flair_cur != 0 (0x71284b..0x7128b5), whatever the instructions say. So the instructions apply with probability `1 - 1/Teamwork` for a forward and `1 - 1/(4 Teamwork)` for others (Teamwork_f = Teamwork raw, plus club relations, attributes doc). Teamwork 5 forward: 80%; Teamwork 20 forward: 95%. The cross-ball effects of section 9 in decide_ball_action (0x713154, 0x71331a) are outside this gate.

### 1.2 decide_ball_action scores

decide_ball_action builds four option scores and takes the largest after noise `rand(50 (20 - Dec_cur))` each (0x713333..0x7133bd): shoot `[esp+0x10]` (code 3), run with the ball `[esp+0x14]` (code 4), hold `[esp+0x44]` (code 2), pass `[esp+0x30]` (code 1) (comparisons 0x7133c6..0x71347c; jump table 0x713d78: code 1 0x71377d play_pass_to / play_ball_into_area, 2 0x7139c9 hold_ball 0x70ec80, 3 0x713bc3 take_shot 0x702050, 4 0x7137e4 move_to action 0xf). The pass score is the best receiver score of find_best_pass_receiver times `(4 + opponents in his cell + shot blockers) / 10` (0x7112a7..0x7112c0). `P` = MP+0x29, set per decision: `60 min(x, 3.5) + 57` with no opponent in his cell (0x71113b..0x711150), `0.75 x clamp(-0.75 n s^2, -2000, 32000)` with n opponents of strength s in his cell (0x711159..0x7111e9), then +70 (0x711342). So P is large when he is free.

## 2. Passing style (Team, Mixed, Short, Direct, Long)

find_best_pass_receiver 0x6c6a30 scores each team-mate. Besides the main receiver score `[esp+0x1c]` it keeps per-length option scores; with no requested action type (decide_ball_action passes -1, 0x711268, 0x7112e1) the pass type is chosen at 0x6c8598..0x6c86e2 from the passer-to-target distance d:

| Pass type | Option score | Condition | Rating used in pass (attributes doc) |
|---|---|---|---|
| 0x1e (30) | `[esp+0x30]` | `4 <= d <= 5 - (21 - Str_f)/6` (0x6c85c4..0x6c8600) | i30 `Pas_f^2/2` |
| 8, 7 (crosses) | `[esp+0x4c]`, `[esp+0x50]` | cut-in position (can_run_into_central_box 0x6cb9b0), `1 <= d <= 5` | i8 `10 Cro_f` |
| 0xb (11) | `[esp+0x3c]` | `d <= 2`, ball height < 3 | i11 `6.67 Pas_f + 67` |
| 0x3c (60) | `[esp+0x38]` | `3 <= d <= 4` | i60 `Pas_f^2/2` |
| 0x1f (31) | `[esp+0x44]` | `1.5 <= d <= 3` | i31 `5 Pas_f + Tec^2/4` |

The largest of these plus the receiver score wins (0x6c86e2). Constants: 21.0 0x96d3e0, 1/6 0x96a7a8, 5.0 0x968990, 4.0 0x96d228, 3.0 0x969584, 2.0 0x9689a8, 1.5 0x968940, 1.0 0x968e70.

Passing style (0x6c7174..0x6c7237), only when the passer is not in his attacking third (is_in_attacking_third 0x70df40 at 0x6c717a): with passing Team (0x1) the team word decides (Long 0x8, Direct 0x4, Short 0x2; 0x6c71b9..0x6c71c5); with the player's own bit: Long 0x10 short option -1000, long option +1000 (0x6c71db); Direct 0x8 -750 / +500 (0x6c7201); Short 0x4 +250 / -250 (0x6c7227). Mixed 0x2 and team Mixed 0x1: nothing.

Finding: type 30 can never be chosen. Strength_f = `0.5 Str + 0.2` (0x6ede17..0x6ede32), at most 10.2, so `5 - (21 - Str_f)/6 <= 3.2 < 4`. The same test guards type 30 when an action type is requested (0x6c8384). So the long-option shift has no effect, and Long / Direct work only by lowering the short (type 11) option: the passer then prefers type 31 / 60 passes, crosses, or (through the pass score) running, holding and shooting. Inference: an original fault (the Strength term probably meant the raw attribute).

Rule: compare i11 with i31 for the passer (both category 3, `2.1 r + 2.5 fit + 75`). With Pas_f ~17, i11 r ~180; i31 r = 85 + Tec^2/4 is 110 at Technique 10, 141 at 15, 185 at 20; i60 r ~145. Short (or Mixed) keeps the best-rated pass for most players; Direct / Long only cost rating unless Technique is about 18+. Inference: pass outcomes also depend on the receiver's space and interceptions, which these shifts do not change.

## 3. Pass direction (R/L/C, Left, Centre, Right)

0x6c7ba3..0x6c7c4c, the passer's bits, +1000 (0x3e8) to the receiver score:

- Left 0x40: receiver column <= 2 when the home side has the ball, >= 6 for the away side (0x6c7bb7..0x6c7bdb).
- Right 0x100: column >= 6 for home, <= 2 for away (0x6c7bff..0x6c7c1f).
- Centre 0x80: receiver not on a wing (is_on_wing 0x70df20) and not in the cut-in cross situation (bl from 0x6cb9b0) (0x6c7c3d..0x6c7c4c).
- R/L/C 0x20: no read.

Scale: the receiver score holds `100 x space^2` (0x6c7f78..0x6c7f99), `+500` for through balls, the playmaker `+1000` (Tactics::get_playmaker 0x897dc0 at 0x6c7032 / 0x6c707e). One cell of extra space near a receiver is worth more than the direction bonus. No passer attribute enters. No engine-backed attribute rule.

## 4. Tackling (Team, Normal, Easy, Hard)

get_opposition_challenge 0x6c87e0, for each opponent of the ball holder: weight w (0x6c8979..0x6c89f8) = team word Easy 0x20 0.5 / Hard 0x40 4.0 / else 2.0 when the player has tackling Team; player Easy 0x800 0.5, Hard 0x1000 4.0, else 2.0 (0.5 0x968f18, 4.0 0x96d228, 2.0 0x9689a8). Ball state 4: 3.5 for everyone (0x6c8971). Then x 0.05 beyond 5 cells (0x6c8a0d), x 2.25 when he marks the holder (0x6c8a27), x 2 when the holder is his target (0x6c8a39), x `((0.075 - 0.0025 B x Dec_cur) Agg_f + 0.5)` with B = MP+0x24, his yellow cards this match (set by MATCH_OFFICIAL::decide_booking 0x6e9630: 1 at 0x6e975d, +1 at 0x6e9742) (0x6c8ab3..0x6c8ae2), x `1e-8 condition^2` for outfield players (0x6c8af3..0x6c8b03), x 0.25 when his side's mentality code is 5 (0x6c8b0b), floor 0.05 (0x6c8b23..0x6c8b34). The attempt test: `rand(trunc(k / w)) < Pos_cur + WR_cur - dist`, k = 10 (5 when his action word has 0x100, 3 against a keeper) (0x6c8d62..0x6c8ddf).

Fouls: get_foul_chance 0x7165b0 reads MP+0xff (Dirtiness) and anger MP+0x1a2 only; judge_tackle adds the crowd term (home-away doc 2.3). No tackling bit is read there. So Hard does not make each challenge dirtier; it makes challenges more frequent.

Size: with Normal, w ~2 x (0.075 x 5 + 0.5) ~1.75, so `rand(5)` against `Pos_cur + WR_cur - dist` (typical 16..20 minus distance) nearly always passes; Hard (rand(2)) adds little. Easy gives `rand(~22)`: a real cut. Rule: Normal by default; Easy for players with weak challenge ratings (i33 / i34 `Tac_f^2/2`, i19) or high Dirtiness; Hard only where fouls cost little (home, home-away doc 6) and the player wins challenges. A booked player with good Decisions already challenges less (the B term); an unbooked high-Aggression player challenges more whatever the setting.

## 5. Pressing (Team, No, Yes)

Closing down, choose_defensive_off_ball_move 0x714d40:

- Radius (0x7155ab..0x715672): 0 when `rand(trunc(Teamwork_f + 0.5)) == 0`; else 1.5, or 1.995 when `WR_cur > rand(10)`; x 1.33 when Decisions_cur or Positioning_cur rolled 0, and when anger MP+0x1a2 > rand(150) + 30 (1.33 0x968ee0).
- When the ball cell is within the radius (0x7156a5): player Yes 0x8000 closes down (0x7156ef); Team 0x2000 with team Yes 0x100 closes down (0x71571b..0x71574d); team men behind ball 0x4000 closes down (0x71576d); otherwise a non-D, non-SW player closes down when `rand(engine+0x8d46[other side]) > rand(25)` and he is not behind his back line (0x71578c..0x7157f9). D and SW close down only through the instruction or men behind ball.
- Condition, move_to 0x6f09f0: with player Yes, or Team and team Yes, every move's drain is multiplied by `1.55 - 0.025 Stamina_f` (0x6f3ee8..0x6f3f6b; 1.55 0x96d748, 0.025 0x967878).

Stamina_f (0x6ede38..0x6edf0d): `0.65 Stamina + c`, c by age 2.25 (39+), 4.75 (36..38), 5.75 (34..35), 6.75 (under 20), 7.25 (20..23), 7.5 (24..29), 7.0 (30..33) (0.65 0x96a5d0; constants 0x968ec8, 0x96d688, 0x96d680, 0x96d678, 0x96d670, 0x968eb0, 0x968988). Inference: the byte compared is the age.

Extra drain with pressing (age 24..29): Stamina 20 +3.75%, 15 +11.9%, 10 +20%, 5 +28%. Work Rate: P(radius 1.995) = P(rand(WR + 2) > rand(10)) = 0.75 at WR 20, 0.3 at WR 5. Rule: Yes for players with Stamina >= 17 (age 20..33; 18 under 20; 19 at 34..35; never 36+) and high Work Rate; for a D, Yes means he leaves the line to close down. No for low Stamina.

## 6. Free role

1. Fit, calc_ratings 0x6eecb0: for a central AM slot (AM with CL / C / CR), the line term is `trunc(-1.5 (20.5 - 0.05 AM x X))` with X = PD+0x1a (Free Role) when bit 0x200000 is set, else PD+0x15 (F) (0x6eeffb..0x6ef048). No other slot reads it. Example AM 20, F 10, FR 18: -15 becomes -3, then scaled by Versatility (tactic doc 2.2). Each fit point is 2.5 to 10 units on nearly every action rating (attributes doc), so this dominates.
2. Roaming, choose_attacking_off_ball_move 0x713fc0, when his side has the ball and he is outside his attacking third (0x714100..0x714122): with Yes and `rand(FR) >= rand(5)` (0x714283..0x71429e) he moves to the best neighbouring cell from choose_move_cell 0x6bce80 with flags 0xc instead of his tactic cell, action 0x6a (0x7142a0..0x7142d7). P = 0.9 at FR 20, 0.87 at 15, 0.8 at 10, 0.6 at 5, 0.2 at FR 1.

Rule: Yes for a central AM exactly when Free Role rating > F rating (equal: no change). For every other slot No: roaming only takes him off his tactic cell; no rating gains.

## 7. Through balls

find_best_pass_receiver, passer's hi 0x1, for a receiver not in his own half (0x6c6ef0): `T = [esp+0x34]` starts at `5000 + 50 s^2` (s = nearest opponent's distance to the receiver; -50 0x969580, 5000 0x968db0) and gets -1500 in the attacking third, +3000 / +10000 in his own half (0x6c6e47..0x6c6ee5). check_clear_run_on_goal 0x6cb780 = 1: T -2000, receiver score +2000; = 2: -4000 / +4000 (0x6c6eff..0x6c6f71). With through balls Yes the same amounts again (0x6c6f2a..0x6c6f93); with status 0, Yes still gives T -500, score +500 (0x6c6f99..0x6c6fc2).

Lead pass (pass into space ahead, choose_move_cell flags 0): when `rand(6 T) <= 0.1 x 38 x Pace_cur(rec) x Ant_cur(rec) x Vis_cur(passer)` (0x6c7247..0x6c72af; 0.1 0x967880). A negative T always passes (`utils_random` returns 0..-n). Then forwards get `+50 Pace_cur x Ant_cur` (0x6c73b9..0x6c73e2). Offside risk penalty on the receiver score: `-(400 Vis_cur(passer) + 500) k^2` when `OTB_cur(rec) < rand(10 k + 10)`, k = rows beyond the line squared + 1 (0x6c7487..0x6c74ee).

Example: receiver with status 1 in the attacking third at s = 1: without Yes T = 1550, P(lead pass) ~ 3800 / 9300 ~ 0.4 (typical currents 10, 9, 11); with Yes T = -450: always. Rule: Yes for passers with high Vision when the forwards have Pace and Anticipation (they set both the gate and the bonus) and Off The Ball (offside). No threshold derivable without a simulation of the outcome.

## 8. Forward runs

choose_attacking_off_ball_move, after the tactic cell (0x7143a7):

- k (0x71464f..0x71468c): primary side bit Centre 0x200: DM 18, D 20, other lines (SW, M, AM, F) 0 (the byte is cleared at 0x71464a); any other side bit (L, CL, CR, R): 16.
- Counter attack on (team 0x1000): the pressure flag replaces the instruction (0x7146af..0x7146c5). Else forward runs Yes 0x800000 (0x71479f..0x7147ad).
- Run when `OTB_cur > rand(k)` (0x7146c7..0x7146e0): target row = opponents' goal line, column `(col + 4) / 2` (0x714743..0x714760). Without the instruction a player already beyond row 7 (home) / 4 (away) behind the ball still runs when Flair_cur != 0 and fewer than `rand(3) + 1` opponents are ahead (0x7146e2..0x714741).
- Offside: when OTB_cur != 0 the target row is pulled back by `get_offside_margin_for_row` 0x6c4180 (0x714764..0x7147ba).
- Opponents' marking choice (choose_marking_target 0x6bc030): a player with the forward-run flag scores +40 as a marking target (0x6bcad8..0x6bcae3; central forwards with a centre-forward secondary code get +125).

With OTB base ~20 (OTB_cur = rand(base), base = 0.9 OTB_f + 5 + fit/3): P(run) ~0.95 at k 0, 0.575 at k 16, 0.525 at k 18, 0.475 at k 20; base 18 vs 22 at k 16: 0.53 vs 0.61. The instruction sets frequency; OTB matters little (group A float). No stamina term in this path (drain follows the moves). Rule: Yes for F and AM, and for wide M with Stamina (more moves); No for D and DM in the centre unless the tactic wants them forward. Inference: the cost is the empty tactic cell.

## 9. Cross ball

All Yes = hi 0x4; "wide" = primary and secondary codes both have side bit 0x80 or 0x800.

| Where | Who | Effect |
|---|---|---|
| decide_ball_action 0x712b2d (inside Run Yes, after its gates) | wide, on a wing column, outside his attacking third | run +500, pass -250 (0x712b42..0x712b59) |
| decide_ball_action 0x713154 | wide, best pass not a cross | byline row: run -500 (0x7131bc); wing column in his attacking third: run +2000 (0x7131e7); elsewhere within 5 cells of goal: run +6000 (0x713203) |
| decide_ball_action 0x71331a | at the byline outside the box width, cross receiver found | pass +1500 more (base +1500 without the instruction, 0x7132ed..0x71332f); no receiver: 9 in 10 a blind ball into the box (0x7134a3..0x7134ce) |
| choose_attacking_off_ball_move 0x7143f5 | primary Left or Right with a DM/M/AM/F line (0x78) | off-ball target = byline corner of his side (0x714498, 0x714533, 0x7145ba, 0x714639) |
| pass 0x6fafed / 0x6fb25b | primary and secondary wide, primary DM/M/AM (0x38), at the byline | cross rating `i8 - x + 75` for a human club (human_manager_is_human_club 0x600a50), `+62` otherwise; without Yes `+62` / `+45` (0x6fb036..0x6fb0c6) |
| find_best_pass_receiver 0x6c7b41 | passer in the cut-in situation | both cross options `+trunc(100 Teamwork_f + 500)`; the options are `100 Cro_f + 0.1 Dec_cur (100 Jum_f(rec) + 500)` (high) and `100 Cro_f + 0.1 Dec_cur (3000 - 100 Jum_f(rec))` (low) (0x6c7acc..0x6c7b7c); all other options -2000 there anyway (0x6c7b80..0x6c7b9f) |
| find_best_pass_receiver 0x6c7eff | receiver on a wing column outside his own half, opponents ahead | space x 1.5 + 1 (0x6c7f0d..0x6c7f1d), so more passes to him |

Original fault: the off-ball corner run is lopsided. For the winger on column 0 (home left, away right) it applies when the ball is in columns 0..5; for the winger on column 8 only when the ball is in columns 0..1 (both branches test `ball col < 2` / `< 6` the same way, 0x71445b..0x714490, 0x7144fe..0x714533, 0x714585..0x7145ba, 0x714610..0x714637).

Rule: Yes for wide DM/M/AM with good Crossing (i8 4.2 per point; the +13 equals about 3 points) and Teamwork (the cross-option bonus), when the side has strong jumpers in the box (high-cross option and aerial i21). Yes on a wide D or F gets only the running and corner-run parts, not the +13. No for low Crossing (more crosses, same rating).

## 10. Run with ball

decide_ball_action, inside the Teamwork gate (1.1), Run Yes 0x2000000 (0x71297f..0x71298d):

- Gates: not in the opponents' goal mouth (cols 2..6, last two rows) (0x712993..0x7129d1); fewer than 2 opponents in his cell (`[esp+0x49]` from sum_cell_opponents 0x6bcbd0, 0x7129d7); distance to goal >= 2 (0x7129e2..0x7129f1); in his own half with an opponent in the cell: `rand(2 Dec_cur + 20) < d` (0x7129f7..0x712a3f).
- Run score += `10 (30 MP+0x11 + P + 400) - pass_score + Flair_cur x Dri_f x Teamwork_f` (0x712a45..0x712a9d). MP+0x11 counts his successful dribbles this match (incremented in move_to 0x6f2ae5, 0x6f2b3b, reset 0x6eae71).

The run itself: move_to with action 0xf (0x71395c) uses i15, i17, i18 (attributes doc: i18 at 0x6f0d61 "running with the ball"; i17 0x6f0d6a; i15 0x6f0d52). Per point: Technique 16.6 (i17) + 3.5 (i18) + 5.6 (i15), Pace 4.6, Strength 5.6 (i15), Acceleration 3.5, Dribbling 2.6, Agility and Balance 2.8. Rule: Yes for players whose i17 + i18 is high (Technique first, then Pace/Acceleration); the term Flair x Dribbling x Teamwork and the dribble count make it self-reinforcing. Note the bonus subtracts the pass score: Yes turns a weak pass into a run, not a good one.

## 11. Hold up ball

decide_ball_action, Teamwork gate, Hold Yes 0x8000000 (0x712b83..0x712b91): in the opponents' half (home row >= 6, away row < 6), not at the goal mouth of the end row, and the goal centre (4, 11 / 0) not in his view arc (is_cell_in_view 0x6f9f90 false) -> hold score +3500 (0x712c05). hold_ball 0x70ec80 resolves the hold as `rand(MP+0x19c - x + i16 - rand(50 ball height))` against get_opposition_challenge with attack type 0x10 (0x70ed1f..0x70eda8); i16 = `3.33 (Bal_f + Str_f + Tec)` (word MP+0x13a, cat 4 `2.25 r + 2.5 fit + 75`). Rule: Yes for forwards with high `Tec + (Str + Bal)/2`; No for low Technique.

## 12. Long shots

decide_ball_action, Teamwork gate, Long shots Yes 0x20000000 (0x712c33..0x712c8d): when `2 <= d < 4.5` (2.0 0x968950, 4.5 0x96afa0), any column: shot score += `2 P + 400 rand(trunc(LS_f))`. With LS_f 14..19 that is about +3000..+3600 plus 2P.

Shot quality, get_shot_score 0x700bd0: from d > 1.5 a distance penalty `rand(min(30000, (0.6 d + 1.5)^7) / 2 x f)` (0.6 0x968e48, 1.5, 7 0x968988), `f = max(0.2, 1 - 0.025 (Flair_cur + LS_f))` for an ordinary shot (0x701b44..0x701bb6; free kick type 0x35 uses Free Kicks with 0.05, 0x701b08). At d 2 / 3 / 4 / 4.5 the raw term is about 1050 / 4260 / 13700 / 23000. One Long Shots point changes f by 0.005; one Flair_cur point by 0.025; CA moves LS_f as much as the attribute. Rule: Yes only for the side's best `LS_f + Flair_cur` players (high Long Shots, high Flair, high CA) who also have good shot ratings (Technique in i24..i28); No for the rest. No fixed threshold: the shot score's other terms were not traced.

## 13. Set piece roles

Getters: attacking 0x716270 returns 1 for Forward 0x20000 (tested before the keeper check, 0x71629e), 2 for Back 0x40000000 (non-keeper); defending 0x716310 returns 3 for Forward 0x80000000, 4 for Back 0x80000 (non-keeper, 0x71631e, 0x71636e). Normal: 0.

Placement (set_up_corner_kick 0x6c4470; set_up_free_kick 0x6c4820, which uses the roles only while the countdown engine+0x8eb1 is set, 0x6c4b7b..0x6c4b83, else everyone takes the table cell): attacking Forward -> column `4 - rand(2) + rand(2)`, row in the two end rows at the opponents' goal (0x6c45cd, 0x6c462e); attacking Back -> same columns, row 5 / 6, the halfway line (0x6c452b, 0x6c4654); defending Back -> own goal mouth; defending Forward -> halfway line; Normal -> the tactic table cell for the restart (0x6c4520, 0x6c45ac, 0x6c4bfb, ...). They stay there while the countdown engine+0x8eb1 runs (3 after a corner, 7 after a free kick; get_player_target_cell 0x6c2cbd, 0x6c2ce0).

Who gets the ball: the corner / free kick receiver search (action 0x34 / 0x37) gives a receiver in the goal mouth `+4000 - 1000 d + 100 Jum_f` (0x6c7731..0x6c775e). Aerial contests use i21 `Jum^2/2` (42 per point) and headers i61 / i2 (Heading). Rule: attacking Forward for the highest Jumping (then Heading, Strength); Back for the weakest in the air (one or two stay back for cover). Defending Back for the best Jumping / Heading / Strength defenders; Forward for one quick forward. A keeper given attacking Forward goes up too (the keeper check comes after the Forward test).

## 14. Marking (Zonal, Man, None; man-marking target)

Marking type byte `+0x5b4`: low group 1 None, 2 Zonal, 4 Man (dialog strings 0xa8ba0c, 0xa8b9e8, 0xa8b984; set_marking_type 0x5b57d0 clears 0x7 or 0x18); a second group 8 / 0x10 (default 0x12 = Zonal + 0x10). assign_marking_targets 0x6bbf60 gives a Man slot with 0x10 the opponent from 0x6d4330 (0x6bbf91..0x6bbfec); inference: 0x10 = automatic target, 8 = the named target +0x5bf.

- None: no marking target (0x6ba1c1, choose_marking_target 0x6bc078).
- Man: the formation target (find_man_marking_target 0x7160f0), dropped when the opponent has a centre forward or a side counter > 1 and Decisions_cur != 0 (0x7161e8..0x716207). Stands in the target's cell (0x7154f2..0x7154f8).
- Zonal with a target (from choose_marking_target): stands one row goal-side and one column inside, unless the target's Jumping_f >= rand(21) (0x7154fa..0x715564).
- get_marking_rating 0x6f4600: Zonal returns Positioning_cur, Man and None return Marking_cur. Used by sum_cell_opponents 0x6bcc96 and choose_move_cell 0x6bce5d: how much an attacker avoids his cell.

Marking_cur base = `0.05 m^2.2 + 1 + 4 + fit/3` (m = group A float ~14.5..18.5, so 24..37); Positioning_cur base = `Pos_f + 4 + fit/3` (19..23). Rule: Man for a good Marking defender on the opponent's main threat; the rating difference favours Marking-based types for nearly everyone, but Man also gives up the goal-side position. No clear EV rule.

## 15. Team-level settings not in the earlier docs

The team word +0x584 has no through ball, cross, width or tempo bits (every engine read listed in the home-away doc 3; full list of `+0x9766` reads: 0x6ba108, 0x6ba207, 0x6bc7eb, 0x6bcff7, 0x6c2e1f, 0x6c71b2, 0x6c7450, 0x6c899f, 0x6d42f1, 0x6f2e3e, 0x6f3453, 0x6f34dc, 0x6f3f49, 0x711366, 0x7146af, 0x714f44, 0x7150d4, 0x715746, 0x71576d, 0x716410). Through balls and cross ball exist only per player. One more team setting the pass logic reads: the playmaker (Tactics::get_playmaker 0x897dc0): the first-choice playmaker, or the second when the first is off the pitch, gets +1000 as a receiver (0x6c702c..0x6c70f5); other receivers get `+5 Vis_f^2` on the short and type-60 options instead (0x6c70f7..0x6c7116).

## Not checked

- The base values of the shoot, run and hold scores in decide_ball_action, so the instruction increments cannot be turned into probabilities.
- MP+0x19c (in hold_ball), engine+0x8d46 (random closing down), choose_move_cell flags 2 and 8.
- Whether the tactics dialog lets a goalkeeper take attacking set pieces Forward.
- The MATCH_MAN reads (computer sides) and whether reassign_positions 0x6e1aa0 copies a human side's instructions after a red card.
