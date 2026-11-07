# How the match engine uses a human tactic (3.9.68)

Date: 2026-11-07. Source: `/home/claude/game/cm0102.exe` (3.9.68), disassembled with capstone from the file (VA = file offset + 0x400000), checked against the generated C in `build/recomp/gen`. Purpose: rules for a "tactic assistant" that marks each formation slot as perfect or says what is wrong. Every rule has its address. "Inference" marks a conclusion the code does not show directly. "Not checked" marks what I did not trace.

Notation: `PD` = player data record (70 bytes, staff +0x61, match player +0x6d). Position ratings 1..20: PD+0x0f GK, +0x10 SW, +0x11 D, +0x12 DM, +0x13 M, +0x14 AM, +0x15 F, +0x16 WB, +0x17 Right, +0x18 Left, +0x19 Centre, +0x1a Free role. Attributes PD+0x1b..+0x44 in the order of `2026-10-21-goalkeeper-attributes.md` (+0x33 Movement = Off The Ball, +0x39 Positioning, +0x42 Versatility, +0x43 Vision = Creativity). `trunc` = toward zero: the game's float-to-int 0x945640 sets the FPU to chop.

## Summary for the assistant

For each slot `s` of the tactic block, with the player `p` in it:

1. `pos = block+0x12d[s]`, `sec = block+0x14e[s]` (u16 position codes). The game keeps both up to date from the slot's coordinates (section 1.3). Read them; do not derive them from the screen.
2. Fit (calc_ratings 0x6eecb0, section 2): `fit = line(pos) + side(pos) + [pos != sec] * line2(sec) + side2(sec)`, all terms <= 0, then `fit = trunc(fit * (1.079 - 0.0395 * Versatility))`. A slot is perfect when `fit == 0`. Each non-zero term names the problem (wrong line rating, wrong side rating, wrong rating for the with-ball role).
3. Duplicates (recalc_side_score 0x6bbb60, section 3): two players on the pitch whose `pos` map to the same shape bit cost -500 each on the side modifier. Two equal codes always clash. DR (0x804) and SW right (0x802) also clash with each other (shared bit 0x400).
4. Extra checks worth showing: a D-line player whose other position is more than one line away loses 12.5% Positioning (5% one line away) (0x6ed6b3..0x6ed7c0); a pure goalkeeper in an outfield slot has most outfield attributes cut to 5..85% (0x6ee0b8..0x6ee1c4); a side with no wide DM/M/AM/F in any slot loses 7.5% Off The Ball and Vision for every DM/M/AM/F (0x6ed296..0x6ed2e3, 0x6eda66..0x6edab3).

## 1. Tactic data

### 1.1 The tactic block (0x18e3 bytes, a `Formation`)

| Offset | Size | Content | Evidence |
|---|---|---|---|
| +0x000 | 0x33 | name | `.pct` loader 0x5b5d10 |
| +0x12d | 11 x u16 | primary position code per slot ("general position") | get_slot_position 0x5b2ae0, engine 0x6b811b |
| +0x143 | 11 x u8 | flag: code changed by the coordinate fit, cleared on other slots with the same code | 0x5b38d7..0x5b3900 |
| +0x14e | 11 x u16 | secondary position code per slot ("extra position") | 0x5b2ae0 flag 1, engine 0x6b8133 |
| +0x164 | 11 x 2 x 3 x 4 x {s16 x, s16 y} | slot coordinate per phase and ball zone; index `((slot*2+phase)*3+zx)*4+zy` | get_slot_coordinate 0x5b3c70 (0x5b3cce..0x5b3cec) |
| +0x584 | u32 | team instructions | set_team_instruction 0x5b50d0, engine reads engine+0x9766+side*0x18e3 |
| +0x5b4 | 11 x u8 | marking type per slot (low 3 bits one group; bit 4 = man marking) | 0x5b57c0, 0x5b57d0, 0x7160f0 |
| +0x5bf | 11 x s32 | man-marking target, staff index or -1 | 0x5b58e0, 0x5b5910 |
| +0x5eb | 11 x 2 x 9 x 12 bytes | cell lookup: `[(slot*2+phase)*9+ballcol)*12+ballrow]`, low nibble column, high nibble row | build_position_lookup 0x5b7160 |
| +0xf33 | same size | the lookup rotated 180 degrees for the away side (col' = 8-col, row' = 11-row, also the ball index) | 0x5b72d1..0x5b72f0 |
| +0x187b | u32 | shape code (OR of shape bits, section 3) | update_shape_code 0x5b59a0 |
| +0x187f | u32 | dirty flag, cleared by edits | 0x5b3837, 0x5b5234 |
| +0x188b | 11 x u64 | player instructions per slot | get_player_instructions 0x5b5270 |

Position code (u16): one line bit 0x1 GK, 0x2 SW, 0x4 D, 0x8 DM, 0x10 M, 0x20 AM, 0x40 F, plus one side bit 0x80 Left, 0x100 Centre Left, 0x200 Centre, 0x400 Centre Right, 0x800 Right (names from 0x5b7ab0; split 0x5b73a0). 0x1000 is "Free Role" as a flag name only. The 31 valid slot codes are the table at 0x9cc368: GK 0x1 and line x side for SW..F (31 entries, read from the file).

Phase: 0 = without the ball, 1 = with the ball (section 1.4). Ball zone: zx 0..2 across (ball columns zx*3..zx*3+2), zy 0..3 along (ball rows zy*3..zy*3+2), both seen from the side's own goal (0x5b7179..0x5b7366). Coordinates: x 0..26 across, y 0..35 from own goal; engine cell = (x/3, y/3) on the 9 x 12 grid (0x5b7267..0x5b72c4).

Player instruction word (low dword, from the dialog 0x8a5330; group per option): passing Team 0x1, Mixed 0x2, Short 0x4, Direct 0x8, Long 0x10; pass to R/L/C 0x20, Left 0x40, Centre 0x80, Right 0x100; tackling Team 0x200, Normal 0x400, Easy 0x800, Hard 0x1000; pressing Team 0x2000, No 0x4000, Yes 0x8000; set pieces attacking Normal 0x10000, Forward 0x20000, Back 0x40000000; set pieces defending Normal 0x40000, Back 0x80000, Forward 0x80000000; free role No 0x100000, Yes 0x200000; forward runs No 0x400000, Yes 0x800000; run with ball No 0x1000000, Yes 0x2000000; hold up ball No 0x4000000, Yes 0x8000000; long shots No 0x10000000, Yes 0x20000000. Through balls and cross ball use the high dword (values not read).

Team instruction word +0x584 (dialog 0x8a2db0, groups from 0x5b50d0): passing Mixed 0x1, Short 0x2, Direct 0x4, Long 0x8 (inference from the push order 1/2/4/8 next to the labels); tackling Normal 0x10, Easy 0x20, Hard 0x40; pressing No 0x80, Yes 0x100; offside trap No 0x200, Yes 0x400; counter attack No 0x800, Yes 0x1000; men behind ball No 0x2000, Yes 0x4000; mentality Defensive 0x8000, Attacking 0x10000, Normal 0x20000.

### 1.2 Where the human tactic lives and how the match gets it

- Store `[0xB63C98]`; per human manager 5 tactic slots of 0x1ecd bytes, active index at record+0x9a69; `0x5fbd00(manager)` returns the active block (see `2026-10-16-tactics-inventory.md`).
- MATCH_MAN::init 0x6db500, human branch: 0x5fbe20(team index, club, manager), then `rep movsd` of 0x18e3 bytes from 0x5fbd00's block into side+0x2b = engine+0x91e2+side*0x18e3 (0x6db869..0x6db8a6). First team: place_selected_players 0x6dbb80 only; the human's tactic is not changed (the computer path 0x6dbc50 runs only for the reserve team). The lookup tables come with the copy; they are built when the block is made (0x5b2908, 0x5b2aa5), loaded (0x5b6817) or applied from the tactics screen (Tactics_Screen::apply_changes 0x8a80f2).
- init_match 0x6b7f20 sets the per-side pointers (0x6b80f7..0x6b8139): engine+0xf56e = engine+0x97cd (home +0x5eb table), engine+0xf572 = engine+0xb9f8 (away +0xf33 rotated table), engine+0x8ebc/0x8ec0 = home/away +0x12d, engine+0x8ec4/0x8ec8 = home/away +0x14e.
- Getters: player position 0x6c38c0 / 0x717410 = `[engine+0x8ebc+side*4][player+0x19]` (+0x19 = slot 0..10); secondary 0x6c38f0 / 0x717450 = `[0x8ec4 table][slot]`.
- In-match tactic edits: apply_changes 0x8a80d0 rebuilds the lookup (0x8a80f2) and calls recalc_side_score (0x8a8313).
- Quick result engine: compute_side_phase_strengths 0x6c0c60 is called only from quick_simulate_match 0x6beeb0 (0x6beede, 0x6beee7, 0x6bf595, 0x6bf67f), which runs only when engine byte +0 is set (run_match_steps 0x6b98ce). match_day_can_quick_simulate 0x6b66a0 refuses human clubs. So a human's match never uses section 4.

### 1.3 How the position codes follow the coordinates

Formation::set_slot_coordinate 0x5b3560 (called for every drag 0x8a9e90 and for every slot after a `.pct` load 0x5b67fa):

1. Store the coordinate (0x5b3645).
2. For each phase p (0, 1) and each candidate code c of the table 0x9cc368: `d(c) = sum over the 12 zones of |y_slot/3 - y_def/3| + |x_slot/3 - x_def/3|`, with the default coordinate from formation_get_default_coordinate 0x5b7e60 (0x5b36c6..0x5b3766); doubled for sweeper codes (0x5b3786). Keep every c with the lowest d (ties).
3. +0x12d: kept when it is among the best of either phase; else set to the first best of the phase with the lower d (phase 1 only when d1 < d0) (0x5b3827..0x5b38d2), then the shape code is rebuilt (0x5b59a0) and +0x143 marks the slot.
4. +0x14e: from the other phase's best list: +0x12d if it is in that list; else the first candidate with the same side as +0x12d; else, with exactly two candidates, line = middle of their two line indices and side = middle of their two side indices; else the first candidate (0x5b3911..0x5b3b33).

Default coordinates 0x5b7e60 (y by line, phase, zy; x by side index L,CL,C,CR,R):

| Line | y phase 0 (zy 0..3) | y phase 1 | x phase 0 | x phase 1 |
|---|---|---|---|---|
| GK | 0,1,2,3 | 0,2,4,6 | 13 | 13 |
| SW | 1,3,5,9 | 2,4,13,15 (+1, or +4 at zy 3, when wide) | zy0: 9,11,13,15,17; else 7,11,13,15,19 | zy0: 6,11,13,15,20; else 3,10,13,16,23 |
| D | 2,7,9,13 | 4,9,17,17 (wide as SW) | as SW | as SW |
| DM | 4,9,13,18 | 7,11,20,22 (+1 wide) | zy0: 9,11,13,15,17; else 7,11,13,15,19 | 3,10,13,16,23 |
| M | 6,11,16,22 | 9,14,23,26 (+1 wide) | as DM | as DM |
| AM | 9,13,19,26 | 12,19,27,30 (+1 wide) | as DM | as DM |
| F | 13,15,23,31 | 15,24,31,34 (+1 wide) | 7,11,13,15,19 | zy0-1: 2,8,13,18,24; zy2: 3,10,13,16,23; zy3: 6,11,13,15,20 |

Ball-side shift (0x5b8444..0x5b8507): zx 0 moves x by -5 (clamped 2..17), zx 2 by +5 (clamped 9..24); only +-1 for GK (zy > 0), for SW/D at zy 0, and for central F at zy 3 with the ball. Final clamp x 0..26, y 0..35.

### 1.4 How the engine reads the tactic during play

get_player_target_cell 0x6c2be0 (args: player, &col, &row):

- Ball cell clamped to 0..8, 0..11 (0x6c2be9..0x6c2c21).
- Phase (0x6c2c26..0x6c2ca5): 0 when the opponents have possession (engine+0x8eae); 1 when his side has it; with no possession side, 1 when the last player in contact (engine+0xf57a) is a team-mate, or when the ball is in the opponents' goal area (columns 2..6, the two end rows) and not in a keeper's hands (engine+0x8ea9 != 0xff); else 0.
- Set-piece countdown engine+0x8eb1 > 0 (3 after a corner 0x6c44a6, 7 after a free kick 0x6c4a77): a player with an attacking (phase 1, 0x716270) or defending (phase 0, 0x716310) set-piece role stays in his cell; others take the table cell. No instruction shifts (0x6c2cb1..0x6c2d88).
- Open play: cell = table[slot][phase][ballcol][ballrow] (0x6c2d8b..0x6c2df2). Goalkeeper (code 1): no shifts (0x6c2df4).
- Shifts from the team instructions, rows towards the own goal = "deeper" (0x6c2e03..0x6c2fce):
  - counter attack 0x1000 and side flag engine+6+side == 0: 1 row deeper; else
  - Attacking 0x10000 and phase 1: 1 row forward; else
  - Defensive 0x8000 and phase 0: 1 row deeper.
  - then men behind ball 0x4000: phase 1 and flag 0: 2 rows deeper; otherwise row = max(min(row, ballrow-2, 2), ballrow-4, 0) for the home side (mirrored for the away side: min(max(row, ballrow+2, 9), ballrow+4, 11)).
  - Clamp to the grid after each step.
- The flag engine+6+side is update_side_pressure_flag 0x6bd6b0: 1 when the weighted count of the side's players in its own half (rows nearer its goal weigh 6..1) exceeds 30 + rand(15).

get_reference_tactic_cell 0x6c2a40: table cell for a fixed ball cell; used when a keeper holds the ball (0x714032, 0x714e60), and the player is moved there directly. Possession home: home phase 1 at ball (4,3), away phase 0 at (4,0); possession away: away phase 1 at (4,8), home phase 0 at (4,11); none: phase 0 at (4,5).

Limits on with-ball moves: none in the engine beyond the grid clamp. The drag code snaps to the 27 x 36 grid and swaps with a slot already on that point (0x8a2344..0x8a24b3); I found no distance limit there. The cost of a far move is indirect: it can change +0x12d/+0x14e (1.3), the secondary code is rated (2.2), and section 2.4.

## 2. Out-of-position penalty

### 2.1 Where

MATCH_PLAYER::calc_ratings 0x6eecb0 runs calc_match_attributes 0x6ec010, then builds `fit` in the word player+0x37. Called from recalc_side_score (0x6bbe1b) and many match events (32 call sites).

### 2.2 The fit formula (player+0x37)

Primary `pos`, secondary `sec`. Line term of `pos`, `L1(r) = trunc(-1.5 * (20 - r))` (0x6ef08a):

| pos line | rating r | Address |
|---|---|---|
| GK | special: `g = 20` if GK > 15 else `trunc(0.75*GK + 5)`; term = `2*g - 40` | 0x6eecbe..0x6eed10 |
| SW | SW | 0x6eed29 |
| D | D (also DL/DR; wing-back rating is not used for D) | 0x6eed5c |
| DM centre | DM | 0x6eedcd |
| DM wide | WB when sec is wide and DM/M/AM/F; D when sec is wide and D/SW; else DM | 0x6eede8..0x6eef40 |
| M | max(M, AM - 5) | 0x6eef53..0x6eef7a |
| AM wide | AM | 0x6ef04a |
| AM central (CL/C/CR) | not L1: `trunc(-1.5 * (20.5 - 0.05 * AM * X))`, X = F, or Free Role when instruction bit 0x200000 (free role Yes) | 0x6eefd5..0x6ef048 |
| F | F | 0x6ef070 |

Side term of `pos` (exact integers, 0x6ef099..0x6ef184): L `Left - 20`; CL `max(Centre, Left/2) - 20`; C `Centre - 20`; CR `max(Centre, Right/2) - 20`; R `Right - 20`; free-role flag 0x1000 `FreeRole - 20` (0x6ef188, not in any slot code). GK code has no side term.

Secondary, line part only when `sec != pos` (0x6ef1df), `L2(r) = trunc(-0.75 * (20 - r))`: SW, D, DM (no wide rule), M max(M, AM-5), AM (no F product), F (0x6ef1e8..0x6ef437). Side part of `sec` always, even when `sec == pos` (0x6ef4d6..0x6ef5ab): `trunc(v/2) - 10` with v the same side rating as above. With `sec == 0`, nothing.

Scaling (0x6ef5af..0x6ef5d4): `fit = trunc(fit * (1.079 - 0.0395 * Versatility))` (Versatility = PD+0x42 as float at match player +0xed, 0x6edffb). Factor 1.04 at 1, 0.68 at 10, 0.29 at 20.

Side effect: with argument 1 and `sec` central AM (pos not AM/F) the side counter engine+0xaf+side += 1, central F += 2 (0x6ef3e0, 0x6ef4b9); recalc_side_score zeroes it (0x6bbb92). It is read by find_man_marking_target 0x7161f5 (opponent counter > 1 with the opponent shape having a centre forward, bit 0x10000000 of +0x187b, can drop a man-marking assignment).

### 2.3 What the fit changes

- Base rating bytes (0x6ef5d8..0x6ef7b2), clamped at >= 2: +0x110 = Positioning + 4 + fit/3; +0x111 = 0.9 x Off The Ball + 5 + fit/3; +0x112 = Marking + 4 + fit/3; +0x114 = 0.8 x Vision + 5 + fit/3; +0x115 = Anticipation + 5 + fit/3 (fit/3 truncated; attributes are the match floats of 0x6ec010). +0x10e, +0x10f, +0x113, +0x116, +0x117 have no fit term.
- 63 action ratings, words at +0x11a + 2i, by a category table (bytes 0x6f05e8, jump table 0x6f05c8, loop 0x6f0428..0x6f05b1). With base value r:
  - cat 0, i in {0,1,41}: `10*(fit+25) + 2.5r`
  - cat 1, i in {2,9,12,13,14,19,33..38,42..50,58,62}: `5*(fit+45) + 0.5r`
  - cat 2, i in {3,4,5,22..29,53,57}: `3*fit + 418 + 0.13r`
  - cat 3, i in {6,7,8,10,11,30,31,32,60,61}: `2.1r + 2.5*fit + 75`
  - cat 4, i in {15..18}: `2.25r + 2.5*fit + 75`
  - cat 7, i in {39,40}: `7*(fit+30) + 0.775r`
  - cat 5 (`1.8r + 50`) and cat 6 (`3.5r`): no fit.
- Then roll_current_ratings 0x6f44a0.

No other "unhappy in position" effect was found in the match code. The news line "has acknowledged the need for him to play out of position" is a media story (not traced).

### 2.4 Position-dependent attribute rules in calc_match_attributes 0x6ec010

Penalties a tactic causes:

- Positioning (PD+0x39, float +0xcd): when pos or sec is D and pos != sec, line indices GK 0, D 1, DM 2, M 3, AM 4, F 5 (SW also maps to 3): |index(pos) - index(sec)| > 1 gives x0.875, else x0.95 (0x6ed6b3..0x6ed7c0).
- Pure keeper (GK 20, D < 10, DM < 10, M < 15, AM < 10, F < 10) in an outfield slot: Flair x0.05; Vision, Dribbling, Decisions, Anticipation x0.25; Jumping x0.85; Heading x0.75; Positioning, Pace x0.5; +0xdd x0.75; Off The Ball x0.75 (0x6ee0b8..0x6ee1c4).
- Own side has no wide DM/M/AM/F in any slot, primary or secondary (0x6d5af0 -> 0x5b8960): every DM/M/AM/F (pos or sec) gets Off The Ball x0.925 (0x6ed296..0x6ed2e3) and Vision x0.925 (0x6eda66..0x6edab3).

Role weights (not errors, shown for completeness): Off The Ball base weight F 1.0, AM 0.95, DM/M 0.9 (0.85 when DM rating is 20), others 0.8 (0x6ed0a5..0x6ed158); wide pos and wide sec: M/AM x1.04, else DM x1.025 (0x6ed16a..0x6ed200). Wide AM/F (pos and sec wide) against an opponent with no wide defenders (0x6d5b20 -> 0x5b8dc0): Crossing x1.025 (0x6ecc16), Pace x1.0125 (0x6ed469), Off The Ball x1.025 (0x6ed213). Positioning: wide D x1.04, wide DM x1.0325 (0x6ed5a4..0x6ed61d). Dribbling x0.92 for wide pos and wide sec (0x6ece1a..0x6ece62). Original fault: for a wide M (or wide with a D/DM sec) the Positioning float is set from the Off The Ball float x1.025 (`fld [esp+0x18]` at 0x6ed655).

## 3. recalc_side_score 0x6bbb60 and team shape

### 3.1 The clash rule

For each of the side's 20 match players in squad order with slot >= 0 (0x6bbba7): `bit = formation_position_to_shape_bit(pos)` (0x5b5a60, 0x6bbbd2); if `mask & bit` then side modifier engine+0x1ce+side*2 += -500 (0xfe0c, 0x6bbbdd); then `mask += bit` (an add, not an or: 0x6bbbf1).

- A clash is two on-pitch players with the same position code. Distance, cell and coordinates play no part.
- Shape bits (decoded from 0x5b5a60): GK 0x1; SW L 0x2, CL 0x4, C 0x8, CR 0x10, R 0x400 (bit 0x20 unused); D L 0x40, CL 0x80, C 0x100, CR 0x200, R 0x400; DM L..R 0x800, 0x1000, 0x2000, 0x4000, 0x8000; M 0x10000..0x100000; AM 0x200000..0x2000000; F 0x4000000..0x40000000. Original fault: DR 0x804 and SW right 0x802 share 0x400, so they clash with each other.
- Because of the add, a second equal code carries into the next bit (two DC set the DCR bit): a third DC does not clash, but a later DCR does. Reproduce the add exactly.

The rest of the function: each non-captain player adds his influence 0x6ebd70 (0x6bbddf..0x6bbdea); loan/unsettled players and the captain can subtract 1x..3x influence with random draws (0x6bbbe7..0x6bbd79). Then calc_ratings(1) for every player on the pitch (0x6bbe1b).

Magnitude: calc_match_attributes uses the modifier M as `factor = 1 + 0.008 * (M - 100)` on the captain's leadership term (0x6ec3b7..0x6ec3ec), where that term is `(captain influence - 15) * 0.606`, scaled by the captain's age and status (0x6ec0c0..0x6ec346), and it enters each player's effective ability +0x3b with weight 1.75 (0x6ec681..0x6ec691, 0x6ec741..0x6ec767). One clash lowers the factor by 4.0, so it flips the sign of the captain bonus for the whole side. Init value 0x6e (110) at 0x6b8b13, rebuilt at kick-off (0x6b8bc5, 0x6b8bce) and after each change (0x6c586b, 0x6c5a10, 0x6cdcea, 0x6d0f4d, 0x6d16e3, 0x8a8313).

### 3.2 Other shape checks

- update_offside_lines 0x6c3aa0: away line engine+0x8eaf = max(6, highest row of away outfield players) + 1; home line engine+0x8eb0 = min(5, lowest row of home outfield players) - 1. Margins 0x6c4130, 0x6c4180 (0 for the ball holder). From the players' current cells, not from the tactic.
- update_defensive_lines 0x6cd660: deepest and most advanced outfield player per side (pointers at engine+0xf58e ...), used by is_behind_own_back_line 0x6cd5f0 and is_last_defender 0x70d630.
- has_no_wide_midfield_or_attack 0x5b8960 and has_no_wide_defenders 0x5b8dc0 (over +0x12d and +0x14e) feed the multipliers in 2.4.
- Editor: Formation::check_duplicate_position 0x5b3460 and check_duplicate_coordinate 0x5b4ee0 exist; the drag swaps two slots dropped on the same point. Whether the screen warns on duplicate codes was not checked.

## 4. compute_side_phase_strengths 0x6c0c60 (quick result engine only)

Not used in a human club's match (1.2). It zeroes seven words engine+0x1da/0x1de/0x1e2/0x1e6/0x1ea/0x1ee/0x1f2 (+side*2) (0x6c0c7b..0x6c0cab) and adds, per on-pitch player, terms from his match floats (for example Positioning, Strength, Anticipation, Jumping, Heading, Handling) and current ability PD+0x05 weighted by his primary line (branches on the position code bits 1, 2, 4, 8, 0x10, 0x20, 0x40 at 0x6c156e, 0x6c1687, 0x6c175f, 0x6c17df, 0x6c1869, 0x6c18f3, 0x6c19cb), with attribute bands (> 15, < 6, < 10) as multipliers, stamina drain 0x6f56c0, and an underdog bonus after the loop. Only the line counts; side and slot coordinates do not. The exact meaning of each of the seven totals was not traced.

## 5. Other manager-controlled settings in the full engine

| Setting | Read at | Effect (as far as read) |
|---|---|---|
| Mentality Attacking 0x10000 / Defensive 0x8000 | 0x6c2e5b, 0x6c2e92 | target row +1 with the ball / -1 without (1.4) |
| Counter attack 0x1000 | 0x6c2e26, 0x7146af, 0x716410 | target row -1 unless the side is packed in its own half; with it on, every player's forward-run flag = the pressure flag (has_marking_priority_flag 0x7163f0 instead of instruction 0x800000) |
| Men behind ball 0x4000 | 0x6c2ed6, 0x6ba185, 0x71576d, 0x6d42f8 | target row pulled back (1.4); outfield players pick a marking target (0x6ba207 -> 0x6bc030); closing down in the defensive off-ball move; 0x6d42a0 (true for this flag, or AI mentality byte 3/4) lets the ball holder waste time / clear when leading by 1..2 (0x7119d8, 0x711e21) |
| Offside trap 0x400 | 0x6bc7f2, 0x6bcffe, 0x714f44, 0x7150d4, 0x6f2e45, 0x6f345a, 0x6f34e3, 0x711366, 0x6c7457 | defenders step up when within 2 rows of the line (0x714f4d..0x714f5c); other reads not traced |
| Pressing Yes 0x100 | 0x715746, 0x6f3f50 | with player pressing Team (0x2000) the player closes down; player pressing Yes (0x8000) closes down regardless (0x7156e1..0x715753) |
| Tackling Easy 0x20 | 0x6c89a6 | in get_opposition_challenge; Hard 0x40 read not found by this search |
| Passing Direct 0x4 / Long 0x8 | 0x6c71b9, 0x6c71bd | in find_best_pass_receiver; Short/Mixed reads not found by this search |
| Free role Yes (player 0x200000) | 0x6ef000 | central AM fit uses Free Role instead of F rating (2.2) |
| Forward runs Yes (player 0x800000) | 0x716432 | forward-run flag when counter attack is off |
| Marking type / target (+0x5b4, +0x5bf) | 0x7160f0, 0x6f4600, 0x6bbf60 | man-marking target from the formation (bit 4) |

Not checked: the high-dword player instructions (through balls, cross ball), width (no width setting exists in this version), and whether reassign_positions 0x6e1aa0 after a red card (0x6cdbde) also rearranges a human side.

## Notes for the assistant

- The runtime picker (`src/recomp_rt/win/picker.c`, `fit_bit`) uses min(position, side) rating; the engine's rule above is different (sum of penalties, both codes, versatility scaling). Use the engine rule for "perfect or wrong".
- Read +0x12d and +0x14e from the human's active block (0x5fbd00); the game rewrites them on every coordinate change, so they always match the arrows.
- A "perfect" slot needs ratings of 20 in each line and side the formula reads; the formula subtracts from 20, so a natural 18 already costs -3 before the versatility scaling.
