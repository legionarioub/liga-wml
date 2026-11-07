# Hooks for an "Optimise tactic" button on the tactics screen

Date: 2026-11-07. Source: the generated C of 3.9.68 (`build/recomp/gen/fn_*.c`, instruction comments) and `/home/claude/game/cm0102.exe` for strings (VA = file offset + 0x400000). Every fact has an address. "Inference" marks a conclusion the code does not show directly. Runtime references are `src/recomp_rt/...:<line>` at commit e43fc2b. Companion docs: `2026-11-07-tactic-engine-rules.md` (block layout, fit rule, default coordinate table) and `2026-11-07-tactic-assistant-hooks.md` (Tactics_Screen fields, dots, tabs).

Names: `T` = the Tactics_Screen object (node slot 0 of the tactics node); `B` = the working block `T + 0xe44`; zone = a dword with s16 zx (0..2) in the low word and s16 zy (0..3) in the high word; coord = a dword with s16 x (0..26) low and s16 y (0..35) high.

## Summary

| Need | Function | Signature |
|---|---|---|
| Place slot s at the standard spots of a code (Overview drag) | `Formation::set_slot_position` 0x5b2ba0 | thiscall on B, `(s8 slot, u16 code, int secondary_only)`, ret 0xc, returns 1 (0 on a bad slot) |
| Set one zone of one phase, then refit both codes (With / Without Ball drag) | `Formation::set_slot_coordinate` 0x5b3560 | thiscall on B, `(s8 slot, s8 phase, zone, coord)`, ret 0x10, returns 1 (0 on bad args) |
| Same, as the screen does it (undo copy, flags) | `Tactics_Screen::set_slot_coordinate` 0x8a9e90 | thiscall on T, `(s8 slot, coord)`, ret 8; phase and zone from the current tab and +0x2729; refuses in Overview and when locked |
| Swap two slots (all their data) | `Formation::swap_slots` 0x5b2f30 | thiscall on B, `(s8 a, s8 b)`, ret 8 |
| Standard spot of a code | `formation_get_default_coordinate` 0x5b7e60 | cdecl, `(u16 code, s8 phase, zone, s16 out[2])`, returns 1; out[0] = x, out[1] = y |
| Shape code | `Formation::update_shape_code` 0x5b59a0 | thiscall on B, no args, plain ret |
| Lookup table | `Formation::build_position_lookup` 0x5b7160 | thiscall on B, no args, plain ret |
| Player instruction | `Formation::set_player_instruction` 0x5b5290 | thiscall on B, `(s8 slot, u32 lo, u32 hi)` = one option value, ret 0xc, returns 1 (0 on a bad value) |
| Redraw | return -0xb from the input 0x89f710 | as 0x8a2926 |
| Commit | nothing: OK (id 0x21) runs apply_changes 0x8a80d0, which rebuilds the lookup and copies B to the committed block | 0x8a2b07, 0x8a80f2..0x8a810a |
| New button | a 1-column area 0x55fba0 plus a cell button 0x8040a0, as Last Match (0x89bf81, 0x89bfc2) | see section 5 |

## 1. Setting coordinates and codes

### 1.1 `Formation::set_slot_coordinate` 0x5b3560

thiscall, ecx = block, ret 0x10 (0x5b39c2, 0x5b39ea, 0x5b3b1a, 0x5b3b45, 0x5b3c67). Arguments, all checked (failure: error dialog through 0x5e8290 and return 0, 0x5b3b48..0x5b3c67):

| Stack | Content | Check |
|---|---|---|
| [esp+4] | s8 slot | 0..10 (0x5b356c..0x5b3582) |
| [esp+8] | s8 phase, 0 without the ball, 1 with it | 0..1 (0x5b3588..0x5b3599) |
| [esp+0xc] | zone: low s16 zx, high s16 zy | zx 0..2, zy 0..3 (0x5b359f..0x5b35cf) |
| [esp+0x10] | coord: low s16 x, high s16 y | x 0..0x1a, y 0..0x23 (0x5b35d5..0x5b3604) |

What it does:

1. Stores coord at `B + 0x164 + 4*(((slot*2 + phase)*3 + zx)*4 + zy)` (0x5b360a..0x5b3645). Only that one zone of that one phase.
2. For phase 0 and 1 (the phase argument slot is reused as the loop counter, 0x5b361a, 0x5b3803..0x5b3821) and every code of the table 0x9cc368: `d = sum over the 12 stored zones of the phase of |y/3 - y_def/3| + |x/3 - x_def/3|` with `0x5b7e60(code, phase, zone, &def)` (0x5b369e..0x5b3769); doubled for SW codes (0x5b3786). Keeps the lowest d and its tie list per phase (0x5b378d..0x5b37c1).
3. Writes 0 to the dirty flag +0x187f, always (0x5b3837).
4. +0x12d[slot]: kept when it is in either tie list; else the first best of the phase with the lower d (phase 1 only when d1 < d0, `setg` at 0x5b383d). On a change: `0x5b59a0` (shape code, 0x5b38d2), +0x143[slot] = 1, +0x143 = 0 on every other slot with the same new code (0x5b38d7..0x5b390b).
5. +0x14e[slot] from the other phase's tie list (rules in the engine doc 1.3; 0x5b3911..0x5b3b33).
6. It does **not** rebuild the lookup table 0x5b7160 and does not touch the Tactics_Screen (no undo copy, no changed flag).

The fit reads all 12 stored zones of both phases, so one call refits the codes from the whole stored picture of the slot.

### 1.2 `Formation::set_slot_position` 0x5b2ba0: all 24 coordinates of a slot at once

thiscall on the block, ret 0xc (0x5b2e0b), returns 1. Args: s8 slot (0..10, else error and 0, 0x5b2ba0..0x5b2bb7), u16 code, int secondary_only.

- secondary_only != 0: `+0x14e[slot] = code` only (0x5b2bce..0x5b2bd8).
- secondary_only == 0: when `+0x12d[slot] != code`: `+0x12d[slot] = code`, shape code 0x5b59a0 (0x5b2c06), +0x143[slot] = 1, +0x143 = 0 on other slots with that code (0x5b2c0b..0x5b2c3b). Then `+0x14e[slot] = code` (0x5b2c3f).
- Then for every zx 0..2, zy 0..3 (loops 0x5b2c55..0x5b2dec) it writes both phases:
  - pos == sec: phase 0 = `0x5b7e60(pos, 0, zone)`, phase 1 = `0x5b7e60(pos, 1, zone)` (0x5b2c85..0x5b2ccf);
  - else it splits both codes with `0x5b73a0(code, &line_bit, &side_bit)` (cdecl; line bit 1 GK .. 0x40 F, side bit 0x80..0x800, 0x5b73a0..0x5b742b) and compares the line bits: sec line >= pos line gives phase 0 = default(pos, 0), phase 1 = default(sec, 1) (0x5b2d12..0x5b2d62); sec line < pos line gives phase 0 = default(sec, 0), phase 1 = default(pos, 1) (0x5b2d6b..0x5b2dbb). The more advanced code is the with-ball spot.
  - Address: phase 0 at `B + 0x164 + 4*(slot*24 + zx*4 + zy)`, phase 1 at +0x30 more (`+0x194`, 0x5b2cb3, 0x5b2ccf).
- +0x187f = 0 (0x5b2df4).
- It does **not** run the fit 0x5b3560 and does not rebuild the lookup. The codes are exactly the ones given; no duplicate check, no swap; no lock check.

There is no function that sets the 12 zones of one phase only. The original's ways to change coordinates are: 0x5b2ba0 (all 24 from codes), 0x5b3560 (one zone), swap 0x5b2f30 / 0x5b45b0, and the Edit menu copy/paste/reflect (0x5b3f90, 0x5b42a0, 0x8a9cb0, 0x5b47a0; not traced).

### 1.3 What a drag calls (input 0x89f710)

A drag is a click on the dot (id 0x1d, data = slot) dropped on the pitch (id 0x1c). Source slot = byte of widget +0x48 (`[esp+0x2c]`, 0x8a2064..0x8a2086); drop rectangle from the dragged widget +0x60..+0x6c and the pitch widget +0x10..+0x1c (0x8a208c..0x8a20df).

Overview (tab byte T+0x2727 == 1, 0x8a20e3):

1. Nearest code: for every code of 0x9cc368, its pitch point `0x8ad780(code, playing area, &x, &y, 0x5b2e80(code, match records or 0))`, distance to the drop centre; keep the nearest under 800 px (0x8a20f0..0x8a21ea).
2. `j = 0x5b2f10(code)` thiscall on B: the first slot whose +0x12d equals code, else 0xff (0x5b2f10..0x5b2f2d; call 0x8a2201).
3. j is another slot: refuse when locked (+0xe40, 0x8a222f); copy 0x3c1f bytes T+0xe44 -> T+0x4a63 (undo copy, 0x8a223d..0x8a2256); T+0xc4de = 1; `0x5b2f30(slot, j)` on B; T+0x4a5f = 1 (0x8a2257..0x8a226b).
4. j == 0xff: same lock check and undo copy; T+0xc4de = 1; `0x5b2ba0(slot, code, 0)` on B; T+0x4a5f = 1 (0x8a22b0..0x8a22ff).
5. Return -0xb (0x8a2912..0x8a2926).

Overview, dragging the outline (id 0x1e, data = slot, unlocked only): same nearest-code search, then undo copy, T+0xc4de = 1, `0x5b2ba0(slot, code, 1)` (secondary only), T+0x4a5f = 1, -0xb (0x8a2507..0x8a275f). That is how the arrow (secondary code) is set.

With Ball / Without Ball (tab 2 or 3):

1. Snap: every grid point (x 0..26, y 0..35) is scored by `0x5e7f00(...)` against the drop rectangle; keep the best (0x8a2344..0x8a2446).
2. `j = 0x5b4410(phase, zone, coord)` thiscall on B, ret 0xc: the slot already at that coordinate, else 0xff (phase = `tab == 2`, zone = T+0x2729; 0x8a2454..0x8a2477).
3. j is another slot: `Tactics_Screen 0x8a9d70(slot, j)` (thiscall on T, ret 8: undo copy, T+0xc4de = 1, `0x5b45b0` swap of the coordinates in this phase and zone, T+0x4a5f = 1; 0x8a9db0..0x8a9dff) (0x8a2484..0x8a2496).
4. j == 0xff: `Tactics_Screen::set_slot_coordinate 0x8a9e90(slot, coord)` (0x8a24a4..0x8a24ae).
5. Return -0xb.

`Tactics_Screen::set_slot_coordinate` 0x8a9e90, thiscall on T, ret 8, args s8 slot, coord: returns 0 when T+0xe40 (locked) or tab == 1 (0x8a9eaa..0x8a9ebf); else copies 0x3c1f bytes T+0xe44 -> T+0x4a63 (0x8a9ec6..0x8a9ee5), T+0xc4de = 1, calls `0x5b3560(slot, tab == 2, [T+0x2729], coord)` on B (0x8a9ee6..0x8a9f08), T+0x4a5f = 1, returns 1 (0x8a9f0e..0x8a9f25).

Zone order (open point of the assistant doc): a zone button (id 0x1f) has data `zy + 100*zx`; its click writes `data/100` to the low word and `data%100` to the high word of T+0x2729 (old value to T+0x272d, tab to T+0x2728) (0x8a2818..0x8a28a7). 0x5b3560 checks low <= 2 and high <= 3. So low = zx, high = zy.

### 1.4 Replaying from the runtime

T flags (all set by every edit above):

| Offset | Meaning | Evidence |
|---|---|---|
| T+0x4a63 | undo copy of 0x3c1f bytes from T+0xe44 (block and screen state up to T+0x4a62) | 0x8a223d..0x8a2256; Undo (id 0xf) copies it back and clears T+0xc4de (0x8a130c..0x8a1332) |
| T+0xc4de | 1 = Undo enabled (the build makes the Undo item with id 0xf, else greyed with id 0) | 0x89c04d..0x89c0ed |
| T+0x4a5f | 1 = changes made; Cancel (id 0x20) then asks "Changes have been made to the current tactics. Cancel all changes ?" (0xa8bfb8) | 0x8a296f..0x8a299d |
| T+0xe40 | locked: every edit path refuses | 0x8a222f, 0x8a9eaa, 0x8a80d6 |

Recommended sequence for the optimiser (ecx = B for the Formation calls, as rt_callback with `cpu.ecx = B`):

```c
uint32_t T = node slot 0;                    /* 0x7ff010(0) on 0xb74450, as 0x89f748 */
if (rd32(T + 0xe40)) return;                 /* locked: the original refuses */
memmove(g_mem + T + 0x4a63, g_mem + T + 0xe44, 0x3c1f);   /* undo copy, as 0x8a223d */
wr32(T + 0xc4de, 1);
uint32_t B = T + 0xe44;
for each slot s:
    0x5b2ba0(B; s, pos, 0);                  /* +0x12d, +0x14e = pos, 24 standard spots */
    if (sec != pos) 0x5b2ba0(B; s, sec, 1);  /* +0x14e = sec, spots of both codes */
    /* to give slot s the code another slot holds, the Overview drag swaps instead: 0x5b2f30(B; s, j) */
wr32(T + 0x4a5f, 1);
return -0xb from the input;
```

This is exactly the Overview drag (1.3) with the code chosen by the optimiser instead of the nearest pitch point. The codes stay as given (no fit). Avoid two slots with the same primary code: the engine charges -500 per clash, and the Overview then draws one dot for both (assistant doc A.5).

For custom coordinates instead of standard spots: write the 24 dwords at `B + 0x164 + slot*0x60` directly, then call `0x5b3560(B; slot, 1, zone(2,3), the coord already stored there)` once: it stores the same value and refits +0x12d/+0x14e from all 24 stored zones (1.1, step 2). Or call 0x5b3560 for each zone, as the With Ball tab does (the last call decides; +0x12d is sticky while it stays in a tie list).

## 2. Default coordinate 0x5b7e60

cdecl (callers clean the stack: `add esp, 0x10` at 0x5b36cf, 0x5b2ccc). Pure: it reads only its arguments (no global address in the body; one call, the split 0x5b73a0 at 0x5b7ec5).

```c
int formation_get_default_coordinate(u16 code, s8 phase, u32 zone /* zx | zy << 16 */, s16 out[2]);
```

- Checks phase 0..1, zx 0..2, zy 0..3; on failure an error dialog and return 0 (0x5b7e60..0x5b7eab, 0x5b8588..0x5b85f5). The code is not checked.
- out[1] = y (written at 0x5b81cc), out[0] = x (0x5b8507 and the clamp 0x5b850a..0x5b852f); final clamp x 0..26 (0x5b850e..0x5b852f), y 0..35 (0x5b8532..0x5b8577); returns 1.
- Values: the table in `2026-11-07-tactic-engine-rules.md` section 1.3 (y by line, phase and zy; x by side, phase and zy; ball-side shift for zx 0 and 2, 0x5b8444..0x5b8507).

From the runtime: `call_cdecl(0x5b7e60, 4, {code, phase, zx | zy << 16, scratch})` and read two s16 at scratch. 0x5b2ba0 already calls it for all 24 spots, so the optimiser does not need it unless it builds coordinates itself.

## 3. What to rebuild, redraw and commit

- Shape code +0x187b (0x5b59a0): rebuilt by 0x5b2ba0, 0x5b3560 and 0x5b2f30 whenever +0x12d changes (0x5b2c06, 0x5b38d2, 0x5b2f98, 0x5b2fee). Only a direct write of +0x12d needs `0x5b59a0` (thiscall on B, no args): it ORs `0x5b5a60(code)` of the 11 codes and maps a few whole shapes to fixed values (0x5b59aa..0x5b5a5c).
- +0x143 flags: set by the same functions; with direct writes, set +0x143[s] = 1 and clear it on other slots with the same code, as 0x5b2c0b..0x5b2c3b. They choose which dot the Overview draws for a clash (0x5b3460).
- Lookup +0x5eb / +0xf33 (0x5b7160, thiscall on B, no args, `ret` at 0x5b739e): the screen does not use it (dots come from 0x5b3c70 and 0x8ad780). apply_changes 0x8a80d0 rebuilds it on B before the copy (0x8a80e9..0x8a80f2). So the runtime need not call it; calling it is harmless.
- Commit: OK (id 0x21, 0x8a2a82): `0x8a8630(&text)` check, then `0x8a80d0` (thiscall on T): returns 0 when locked (0x8a80d6); else 0x5b7160 on B, `rep movsd` 0x638 dwords + 3 bytes (0x18e3) from B to `[T+0xdec]` (0x8a80f7..0x8a810a), stores the tab and zone settings and the selection (0x8a810b..). The leave function 0x8a2d70 also applies (assistant doc A.1). Cancel (id 0x20) drops B. So changing B is enough; the human's tactic changes only on OK.
- Redraw: return -0xb (0xfffffff5) from the input, as every edit does (0x8a2912..0x8a2926). The main loop rebuilds the current screen (0x7fd3a9, `2026-10-13-screen-stack-inventory.md`), which runs the build 0x899ea0 (and the runtime wrap `columns.c:285`) and draws from B.
- In a match (T+4 != 0) the same paths apply; apply_changes also recalculates the side score (0x8a8313, engine doc 1.2). The row-to-slot map of a match is 0x8aa9d0 / 0x8ab670 (assistant doc A.6).

## 4. Player instructions +0x188b

- Getter `0x5b5270(s8 slot)`, thiscall on B, ret 4: returns the u64 in edx:eax (0x5b5270..0x5b5283).
- Setter `Formation::set_player_instruction 0x5b5290(s8 slot, u32 lo, u32 hi)`, thiscall on B, ret 0xc. The value must be exactly one option. It clears that option's group and ORs the value: `[B+0x188b+slot*8] = (old & ~group) | value`, and +0x187f = 0 (0x5b5383..0x5b53ae). Bad slot or value: error dialog, return 0 (0x5b56e8..0x5b57ba).

Groups (mask cleared, address):

| Values (lo) | Cleared | At |
|---|---|---|
| 1, 2, 4, 8, 0x10 | 0x1f | 0x5b5394 |
| 0x20, 0x40, 0x80, 0x100 | 0x1e0 | 0x5b53fe |
| 0x200, 0x400, 0x800, 0x1000 | 0x1e00 | 0x5b5473 |
| 0x2000, 0x4000, 0x8000 | 0xe000 | 0x5b54d9 |
| 0x10000, 0x20000, 0x40000000 | 0x40030000 | 0x5b569a |
| 0x40000, 0x80000, 0x80000000 | 0x800c0000 | 0x5b56c2 |
| **0x100000 (free role No), 0x200000 (Yes)** | **0x300000** | **0x5b557b** |
| 0x400000, 0x800000 | 0xc00000 | 0x5b55ab |
| 0x1000000, 0x2000000 | 0x3000000 | 0x5b55f4 |
| 0x4000000, 0x8000000 | 0xc000000 | 0x5b5610 |
| 0x10000000, 0x20000000 | 0x30000000 | 0x5b567e |
| hi 1, 2 (lo 0) | hi 0x3 | 0x5b574b |
| hi 4, 8 (lo 0) | hi 0xc | 0x5b572d |

Who calls it on the tactics screen:

- The instruction dialog: build 0x8a5330, input 0x8a6f80 (pushed by id 0x16 at 0x8a1762..0x8a177f, node slot 0 = T itself, slot 1 = row, slot 2 = a copy of T made by 0x8a7e00 for Cancel). Free role buttons: cell buttons id 4, data 0x100000 (No) / 0x200000 (Yes), column 1 / 2, row 6 (0x8a630f..0x8a6335, 0x8a6383..0x8a63a9); the current value is a label instead (0x8a62d9..0x8a6308). Its id 4 handler: slot from `0x8aa9d0(row, &slot, 0)`, undo copy, T+0xc4de = 1, `0x5b5290(slot, data, 0)` on B, T+0x4a5f = 1 on success (restore on failure), return -0xb (0x8a7237..0x8a72ec).
- The list's instruction cell (id 0x1a): data packs slot `(data >> 6) & 0x1f` and option index `data & 0x3f`, `0x8ade80(index)` gives the u64; same undo, call and flags (0x8a1d79..0x8a1e6c).

Direct writes work: the setter only masks, ORs and clears +0x187f, and +0x187f has no reader in the translated code (every access found is a write: 0x5b2910, 0x5b2abc, 0x5b2df4, 0x5b30ec, 0x5b3837, ..., 0x5b7135). So `lo = (lo & ~0x300000) | 0x200000` on `B+0x188b+slot*8` equals `0x5b5290(slot, 0x200000, 0)`. Calling the setter is as simple and validates the value. Swapping slots (0x5b2f30) also swaps the instructions (0x5b30a0..0x5b30b6), the marking type and target.

## 5. A button next to Last Match

### 5.1 The Last Match button

The build 0x899ea0 makes, unconditionally (no branch between 0x89bf52 and 0x89c001):

- Area `0x55fba0` thiscall on the Display `[0xb74c4c + s16[0xb77c7a]*0x300]` at 0x89bf81 (return 0x89bf86): `(0x212, 0x50, 0x30c, 0x64, 2, 0, 1, 0, 1, 0, -1)` = (530, 80)-(780, 100), 2 columns, 1 row, flags 1, no owner.
- Last Match at 0x89bfc2 (return 0x89bfc7): text `0x66f4e0(0xde1f64, "Last Match" 0x98e828)` (the game's text formatter, the Portuguese "Último Jogo"), then cell button `0x8040a0` thiscall on 0xb74450: `(area, 0, 0, 0x30, u16[0xae317e], 0xc, 1, u16[0xae3184], 0xde1f64, 0xe, 0)` = (area, column 0, row 0, style 0x30, colour, text flags 0xc, font 1, text colour, text, id 0xe, data 0). Its handler: id 0xe at 0x8a0ef9.
- Column 1 is the Edit drop-down: cell button "Edit" 0xa8be68 with id 0 (0x89c001), a popup area `0x55fba0(0,..,0, 0x130, u16[0xae31aa], button)` (0x89c037) and items `0x55f990(2, 0,0,0,0,0,0, 0x10, [0xae31aa], [0xaebdec], text flags, 1, [0xaebdea], text, 0, id, 0, popup)`: Undo id 0xf (0x89c0ed), Copy 0x10, Copy All 0x11, Paste 0x12, Reflect 0x13, Show/Hide Runs 0x14 (0x89c0f2..0x89c446); an unavailable item has text flags 0x21 and id 0.

The cell button signature is the one in `src/recomp_rt/win/assistant.c:100..102`, which uses the same colours (`BUTTON_COLOUR 0xae317e`, `BUTTON_TEXT 0xae3184`, `assistant.c:42..43`).

Neighbours on the row y 80..100: the left area (110, 80)-(360, 100), 2 columns, drop-down buttons (0x89a1c9: Team Instructions id 1, Penalty Takers id 0x22, Set To Default, ...); the right area above. Between x 360 and 530 the build makes no area (all area creates listed: 0x89a1c9, 0x89bf81, 0x89c5ef (tabs 450..780 x 105..140), 0x89c84b.. (list), 0x89f616 (bottom bar 100..790 x 555..590)); the formation name label is at (110, 105)-(440, 140) (0x803fd0 at 0x89c56d). Inference: x 365..525, y 80..100 is free (not seen on screen).

### 5.2 Adding the button

In the build wrap `RT_WRAP(00899ea0, tactics_build)` (`columns.c:285`), after `o_00899ea0()` and `columns_off()`, when `!rt_unwinding`:

```c
uint32_t d = rd32(0xb74c4c + (int16_t)rd16(0xb77c7a) * 0x300);
uint32_t a[11] = {405, 80, 525, 100, 1, 0, 1, 0, 1, 0, (uint32_t)-1};    /* 800x600 numbers */
int16_t area = call_this(0x55fba0, d, 11, a);
uint32_t b[11] = {area, 0, 0, 0x30, rd16(0xae317e), 0xc, 1, rd16(0xae3184), text, OPT_ID, 0};
call_this(0x8040a0, 0xb74450, 11, b);
```

- Coordinates: pass 800x600 numbers. `RT_WRAP(0055fba0, area_create)` (`display.c:82`) scales args 0..3 with `scale_rect_args(0)`; RT_WRAP defines `f_<addr>` (`rt.h:292`), the entry that `rt_callback` reaches, so calls from the runtime are scaled too. The cell button has no coordinates (it fills the cell).
- Text: a runtime heap string made once at first use, whatever the option (`rt_alloc_str`, as `assistant.c:66..69` explains: the game's results depend on its heap layout).
- Locked tactic (T+0xe40): the original shows unavailable cells as labels with text flags 0x2c (the tabs, `0x804100(area, col, 0, 0x30, colour, 0x2c, 1, text colour, text)`, 0x89c706); do the same, or leave the button and ignore the click.
- Alternative with no layout risk: an item in the Edit popup, as `assistant.c` adds popup items (`popup_item`, `assistant.c:84`), after the Show/Hide Runs item (call site 0x89c446 or 0x89c497).
- Alternative inside the Last Match area: a call-site entry for 0x89BF81 (0x55FBA0) to change arg 5 from 2 to 3, and one for 0x89BFC2 (0x8040A0) to add a cell in column 2 after it (`tools/recomp/callsites.py`). Each cell becomes 83 px wide; Inference: "Otimizar Tática" may not fit.

### 5.3 Catching the click: wrap of the input 0x89f710

- 0x89f710 is cdecl with one argument, the s16 widget index, and a plain `ret` (0x8a2c53): the frame is 0x6ec + 4 pushes + the SEH frame, and the widget is read at `[esp+0x70c]` (0x8a01b7, 0x8a24bf). It is the input of both the first team (build 0x899ea0) and the reserves (0x89f700) (assistant doc A.1). The runtime does not wrap it yet.
- Dispatch: `id = w != -1 ? s16 [Display + 0xba966 + w*0x18c] : 0` (widget +0x08); when the id is 0 it uses s16 `[0xdd6bde]` (0x8a01b7..0x8a01fd). Then a chain of compares, ids 1 .. 0x22 (0x8a0200 .. 0x8a2a82); others go to the side bar `0x7615d0(w)` and the links `0x7643d0(w)` (0x8a2bd7..0x8a2c23). Data is the dword at widget +0x48 (`Display + 0xba9a6 + w*0x18c`, for example 0x8a2077).
- Ids in use: 1..0x22 by this input; 0x3e8..0x434 and 0x426 by the side bar and the links, 0x7d0..0x7e7 by the names (immediate compares in 0x7615d0 and 0x7643d0; the side bar also compares small values 1, 2, 5, 7, 0x10, 0x19, 0x2a, 0x37, 0x3a, 0x3e, whose meaning I did not trace). A free id: 0x61 (not compared by any of the three; `PICK_ID 0x60` of `assistant.c:36` is on the squad screen only).

```c
RT_WRAP(0089f710, tactics_input)
{
    int16_t w = (int16_t)rt_arg(0);
    if (w >= 0) {
        uint32_t at = display() + 0xba966 + (uint32_t)w * 0x18c;
        if ((int16_t)rd32(g_mem, at) == OPT_ID) {
            uint32_t T = node_slot(0);
            if (T && !rd32(g_mem, T + 0xe40)) optimise(T);   /* section 1.4 */
            rt_ret_cdecl(0xfffffff5);                         /* -0xb, as 0x8a2926 */
            return;
        }
    }
    o_0089f710();
}
```

Leave w < 0 to the original: with no widget it uses the id in `[0xdd6bde]`. node slot 0 is set by the time a click arrives (the build makes T when it is 0, 0x89a05e..0x89a0f0).

## Not checked

- On screen: that x 365..525 at y 80..100 is free, and how wide "Otimizar Tática" draws in font 1.
- The meaning of the high-dword instruction groups (hi 1/2, hi 4/8): through balls or cross ball.
- The bodies of 0x5b3f90, 0x5b42a0, 0x8a9cb0, 0x5b47a0 (Copy, Copy All, Paste, Reflect) and 0x5b45b0 (coordinate swap), and 0x8ade80 (option index to u64).
- The id of Set To Default (pushed from a register at 0x89a333).
