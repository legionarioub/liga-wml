# Hooks for the tactic assistant: tactics screen, profile colours, Pick best team

Date: 2026-11-07. Source: the generated C of 3.9.68 (`build/recomp/gen/fn_*.c`, instruction comments) and `/home/claude/game/cm0102.exe` for strings. Every fact has an address. "Inference" marks a conclusion the code does not show directly. Runtime references are `src/recomp_rt/win/<file>:<line>` at commit 36e81a7. Companion docs: `2026-11-07-tactic-engine-rules.md` (what makes a slot perfect), `2026-10-20-best-xi-original-look.md` (widget args of the pitch and markers), `2026-10-16-tactics-inventory.md` (tactic store, presets), `2026-10-15-assistant-pick-inventory.md` (selection store).

## Summary of the hooks

| Need | Hook | Where |
|---|---|---|
| Tactics screen built | the existing wrap `RT_WRAP(00899ea0, tactics_build)`; extend it after `o_00899ea0()` | `columns.c:285` |
| Tactics screen input | 0x89f710 (cdecl, s16 widget, returns -0xb to rebuild); not wrapped yet | push at 0x899ba1 / 0x899c81 |
| Tactics screen on top | current node `[0xb74450 + 0x7e2]`, node +0 = 0x899ea0 (first team) or 0x89f700 (reserves thunk) | `pitch2d.c:38`, `views.c:31` |
| Tactics_Screen object | node slot 0: `rd32(node + 0x14)`, or `0x7ff010(0)` on 0xb74450 | 0x89a03b, 0x7ff0b2 |
| Working tactic block | Tactics_Screen + 0xe44 (0x18e3 bytes); committed block Tactics_Screen + 0xdec (= 0x5fbd00 for a human) | 0x8a7a49, 0x8a79fd, 0x8a80f7 |
| Current tab | byte Tactics_Screen + 0x2727: 1 Overview, 2 With Ball, 3 Without Ball | 0x89c605..0x89c723 |
| Dot of formation slot s | widget id (+0x08) 0x1d, data (+0x48) = s, style 0x10030, area -1 | 0x89ea29..0x89eae4, 0x89f4a6..0x89f54f |
| Player in slot s (outside a match) | `0x8ab480(s, 0)` thiscall on Tactics_Screen, or the selection store | 0x8ab5e4, 0x8968f0 |
| Gold ring | (a) a ring widget 0x10020 after the build, or (b) `draw_circle` in the widget drawn hook | `views.c:252`, `draw.c:39` |
| Mouse | game globals x `[0xb67a20]`, y `[0xb67a14]` (screen pixels); runtime `mouse_x/mouse_y` | `names.c:24`, `user32.c:61` |
| Per poll | `names_after_poll()` after `o_0055f620()` | `user32.c:1139` |
| Overlay draw | `draw_frame` calls `names_draw` / `pitch2d_draw` | `user32.c:385..405`, dumps `user32.c:424..432` |
| Tooltip helper | none exists | grep tooltip/hover: nothing in `src/recomp_rt/win` |
| Profile attribute value | label create wrap at site `profile_value` (return 0x87ac1a); cell = `rd32(esp + 0x3c)`, staff = `rd32(esp + 0x48)` | `columns.c:460..468` |
| Pick best team | `picker_pick` -> `compute` -> `store` | `assistant.c:140`, `picker.c:447`, `picker.c:520` |

## A. The tactics screen

### A.1 Screen functions

- Open: `tactics_screen_open` 0x899a50 builds a Tactics_Screen (ctor 0x8a7440, 0xc4e2 bytes) and pushes it with `0x7fe600(build, 0x89f710, flag, leave, 0)` on 0xb74450: build `ecx = 0x899ea0` (or 0x89f700, a jump thunk to 0x899ea0 for the reserve tactics, 0x899b85), input 0x89f710, leave 0x8a2c60 when locked (+0xe40 != 0) or 0x8a2d70 (close and apply) (0x899b98..0x899c8c).
- Build 0x899ea0: reads node slot 0 (the Tactics_Screen, 0x89a03b; it makes one when the slot is 0, 0x89a05e..0x89a0f0) and node slot 10 (the View drop-down, byte `[esp+0x1b]`, 0x89a04d). Wrapped by the runtime at `columns.c:285` (match columns, tactics positions). A second `RT_WRAP` of the same address is not possible: add the new work to that wrap, before or after `o_00899ea0()`.
- Input 0x89f710: reads node slot 0 the same way (0x89f748), then compares the clicked widget's id (`[Display + 0xba966 + w*0x18c]`, widget +0x08) with fixed ids (0x8a01e6..0x8a2a82). After an edit it returns -0xb (0x8a2926), so the screen builds again. The runtime does not wrap it yet.
- Close and apply: `Tactics_Screen::apply_changes` 0x8a80d0 rebuilds the lookup (0x5b7160 on +0xe44), copies +0xe44 to the block at +0xdec (`rep movsd`, 0x8a80f7..0x8a810a) and stores the tab byte +0x2727, +0x2728, the ball zone +0x2729, +0x272d and +0x2731 in the human manager's settings (0x8a810b..0x8a8172).

### A.2 Tactics_Screen fields used here

| Offset | Content | Evidence |
|---|---|---|
| +0x0 | club | 0x8a75c5, 0x8ab5e7 |
| +0x4 | match, 0 outside a match | 0x8a75c8, 0x8aa9fc |
| +0x8 | team index for the selection store (0 first team) | 0x8a75d2, 0x8ab5e4 |
| +0x10 | network team, -1 normally | 0x8ab4b5 |
| +0xdea | own side in a match | 0x8ab4c3 |
| +0xdeb | kit index for the colours | 0x8a773b, 0x89f7ee |
| +0xdec | the committed tactic block: `0x5fbd00(manager)` for a human club (0x8a79fd), else `0x896660(club, 0)` | 0x8a7a16 |
| +0xe40 | locked (non-zero: dots are not draggable, flags 1) | 0x89e4e4, 0x8a80d6 |
| +0xe44 | the working copy of the tactic block, 0x18e3 bytes, what the screen draws and edits | 0x8a7a49, 0x89e58e |
| +0x2727 | tab: 1 Overview, 2 With Ball, 3 Without Ball | 0x89c605, 0x89c67c, 0x89c71a, ctor default 1 at 0x8a7a5d |
| +0x2729 | ball zone shown in tabs 2 and 3, two s16 (whole dword passed to 0x5b3c70 and 0x5b4ee0) | 0x89ed85, 0x89f246 |
| +0x272d | previous ball zone | 0x89efe7 |
| +0x2731 | Show Runs / Hide Runs flag | 0x89c3cf |
| +0x2735 | 20 match player records of 0x1be bytes (copy used in a match) | 0x8ab5ae |

### A.3 The tabs

Area (450, 105)-(780, 140), 3 columns, call 0x89c5ef. One cell per tab: the tab of the current mode is a label `0x804100(area, col, 0, style 0x830, [0xaebdd6], 0xc, font 1, [0xae3184], text)`; the others are cell buttons `0x8040a0(..., style 0x30, ..., id 0x15, data 1/2/3)` (or labels with text flags 0x2c when locked). Texts: "Overview" 0xa8be0c (column 0, data 1), "With Ball" 0xa8be00 (column 1, data 2), "Without Ball" 0xa8bdf0 (column 2, data 3) (0x89c5f4..0x89c79a). The Portuguese "Vista Geral / Com Bola / Sem Bola" are the same strings through the text formatter 0x66f4e0. Phase passed to the coordinate getters is `mode == 2` (0x89ed94 `cmp byte [ebx+0x2727], 2; sete`), so With Ball = phase 1, Without Ball = phase 0, matching the engine doc.

### A.4 The pitch and the position dots

Pitch: `draw_pitch 0x8ac600(450, 145, 780, 545, &l, &t, &r, &b, 0, -1, 4.0f)` at 0x89e434 (800x600 numbers). The playing area comes back as (458, 153)-(772, 537). Then a drop-target widget id 0x1c over the playing area (flags 6, or 1 when locked; 0x89e4e2..0x89e55a for Overview, 0x89f18e..0x89f206 for the ball tabs).

Overview (mode 1, loop 0x89e8c2..0x89ebc5, slot counter `[esp+0x10]` and edi):

1. First loop 0x89e564..0x89e8b1: for each slot with a secondary code different from the primary, a dashed line (style 0x2400) from the primary point to the secondary point and two arrow-head lines (style 0x400) (0x89e774, 0x89e828, 0x89e8a0). Points from `get_pitch_point_for_position_flags 0x8ad780(code, playing area, &x, &y, 0x5b2e80(...))`.
2. Second loop: `row = 0x8ab670(slot, &pending, 0)` (find_slot_at_position; outside a match it returns slot itself, 0x8ab750). Skip when -1. `0x5b3460(slot, &dup)` on +0xe44 must return non-zero (see A.5). Point `0x8ad780(primary code, ...)` (0x89e947). Then:
   - with `dup` set: a filled ellipse (x-17, y-22)-(x+9, y+4), no text (0x89ea29) — a "stack" shadow;
   - the dot: `0x55f990(0x246 or 1 when locked, x-13, y-18, x+13, y+8, 0, 0, style 0x10030, bg, bg, 0, font 1, fg, text, 0, id 0x1d, data slot, -1)`. Unlocked: the dot is the call at 0x89ea87, then the call at 0x89eae4 adds an outline ellipse (style 0x10020, flags 0x346, id 0x1e, data slot, same box). Locked: only the call at 0x89eae4, which is then the dot (flags 1, id 0x1d) (0x89ea2e..0x89eae4);
   - a customised slot (`0x8a9fa0(slot)`): a black ring 0x10020 at (x-14, y-19)-(x+14, y+9), flags 1 (0x89eb42);
   - the name: `0x8aa550(row, buf, 2000, 1, 5, 0)`, then `0x55f990(1, x-45, y+6, x+45, y+16, 0, 0, style 1, 0, 0, 0xc, font 1, colour, name, 0, 0, 0, -1)` (0x89ebb3).
   - Dot text: `0x8aa200(row, buf, 2000, 0, 0)` (0x89e9cc): the squad number, else the position abbreviation (GO, DC, ...) or the SB label. That is why a save with no squad numbers shows GO/DC on the dots and in the list.

With Ball / Without Ball (modes 2 and 3):

1. 12 zone buttons (3 across x 4 along), style 0x2220, colour `[0xde1e1e]`, id 0x1f, data `zy + 100 * zx` (0x89ebd0..0x89ed43). The chosen zone gets an outline in `[0xde1e1c]` (0x89f189) and the previous one in `[0xde1e22]` (0x89f0c4).
2. With Show Runs (+0x2731): a dashed line per slot from the other phase's point (0x89ed65..0x89efe1).
3. Dot loop 0x89f219..0x89f5c6: `0x8ab670(slot, ...)`, then `0x5b4ee0(slot, phase, zone, &dup)` (check_duplicate_coordinate) must be non-zero, coordinate `0x5b3c70(slot, phase, zone, &c)` on +0xe44 (0x89f2a3), centre of the grid cell: `x = l + c.x*(r-l)/27` .. next cell, `y = b - c.y*(b-t)/36` (magic 0x4bda12f7 = /27, 0x38e38e39 = /36, 0x89f313..0x89f37d), then the midpoint.
   - `dup`: a filled ellipse offset by -17/+9 (0x89f477);
   - the dot: `0x55f990(0x246 or 1, x-13, y-13, x+13, y+13, 0, 0, 0x10030, bg, bg, 0, font 1, fg, text, 0, id 0x1d, data slot, -1)` (0x89f4a6..0x89f54f, slot = `[esp+0x4c]` counter);
   - custom slot: ring 0x10020 at ±14 (0x89f5ab). No name label in these tabs.

Dot colours (both tabs): kit colours of `0x53b640(club, kit +0xdeb)` via `0x8a8330` at build start; goalkeeper (primary code bit 1, `and eax,1` at 0x89f39d / 0x89e95e) uses `[0xde1e18]` = RGB(0, 0x90, 0) or yellow, text black `[0xaebdea]`; a pending substitution uses `[0xde1d0e]` / `[0xde1f32]` (0x89f3d6, 0x89e993). Widget fields: fill +0x72 (arg 9), second colour +0x74 (arg 10), text colour +0x78 (arg 13), text +0x80, rect +0x10..+0x1c in screen pixels after the widescreen scale of `display.c` (widget create wrap scales args 2..5, `display.c:118`).

So the runtime finds the dot of slot s after the build: scan widgets 0 .. s16 `[Display + 0x12e9a0]`-1 of the player slot's Display (`[0xb74c4c + s16[0xb77c7a]*0x300]`), keep those with id (+0x08) == 0x1d; data +0x48 is the formation slot 0..10. The ids 0x1d and 0x1e are used only by the pitch (input handler 0x8a1fe5, 0x8a2507).

### A.5 Two slots with the same position code share one dot (Overview)

`Formation::check_duplicate_position` 0x5b3460(slot, &dup), thiscall on the block: it looks for the first other slot j with the same code at +0x12d. None: returns 1, dup 0. Found: when `+0x143[j] < +0x143[slot]` it returns 1 and sets dup 1; else it returns 0 (0x5b348e..0x5b3547). So of two clashing slots only one dot is drawn, with the shadow ellipse; with equal +0x143 bytes neither is drawn (inference from the code; not seen on screen). The With/Without Ball tabs do the same by coordinate (0x5b4ee0). A ring or tooltip keyed by "dot widget data" therefore covers only the drawn slot of a clash; the assistant should mark the clash (engine doc section 3.1) on that dot.

### A.6 Which player is in each slot

Outside a match the list row index equals the formation slot: `get_slot_pitch_position 0x8aa9d0` returns `row < 11` with position = row (0x8aaa77..0x8aaa8c), and `find_slot_at_position 0x8ab670` returns the slot itself (0x8ab750). Swapping two pitch rows swaps the formation slots' data in +0xe44 (`0x5b2f30`, 0x8ab9a1..0x8ab9e1), not the players.

- Player of row r: `Tactics_Screen::get_slot_player 0x8ab480(r, 0)`, thiscall, ret 8. Outside a match (+4 == 0, +0x10 == -1) it calls `0x8968f0(club, r, team +0x8)` on `[0xde1d08]` (0x8ab5e4). In a match it reads the match record copy +0x2735 + r*0x1be (person at +0x69, 0xfb at +0x19 = empty; formation slot at +0x19, 0xfe = pending substitution with the new position at +0x1a, 0x8aaa46..0x8aaa6c). The runtime already calls it (`columns.c:262`).
- The selection store (Assistant pick inventory): `[[0xde1d08] + 0x601] + idx*0x91`, idx = `0x8982b0(club, team)` (club index `rd32(club)` for the first team, as `best_xi.c:146` reads it). +2 + 4*slot: s32 staff index, -1 empty. Slots 0..10 = formation slots, 11..19 = substitutes (SB1..SB9), +0x52 captain slot. Staff record `[0xae23bc] + id*0x6e`, player data staff +0x61.
- Caution: `0x8968f0` writes -1 into a slot whose player has no player data or left a national squad (0x8969b1, 0x8969fe). The screen does the same on every build, so calling it from the build wrap changes nothing new; a read from a present-time overlay should read the store directly.
- List widgets of row r (area with 9 columns, 0x89c93c / 0x89c894): number box id 0x19, data row (drag source); name id 0x7d7 (0x7dc national side), data = staff record, column 4 (call 0x89e3eb, site `tactics_name`); second area row items id 0x16 open the player instructions (0x8a16e2..0x8a17b7).
- There is no persistent "selected slot". Clicks are drags (0x1d dot onto 0x1c pitch: move or swap, 0x8a2454..0x8a24b3; 0x19 onto 0x19: `swap_slots 0x8ab7e0`, 0x8a1d22) or open a dialog (0x16). The name under each dot (Overview) is the slot's player. A runtime "selected" slot must come from hover.

### A.7 The human's tactic block

- On the tactics screen: Tactics_Screen + 0xe44 (live edits, preset loads 0x8a9950, drags 0x8a9e90). Primary code `u16 [+0x12d + 2*s]`, secondary `u16 [+0x14e + 2*s]`, getter `0x5b2ae0(s, which)` thiscall on the block (used at 0x89e5a8/0x89e5b4). Coordinates per phase and zone `0x5b3c70(s, phase, zone, &out)` or the screen's own `0x8a94d0(s, &out)` for the shown tab and zone.
- Elsewhere: `0x5fbd00(manager)` on `[0xb63c98]` (the active of 5 slots, human only; `tactics.c:42`, `picker.c:453`). It equals +0xdec of an open Tactics_Screen, and gets +0xe44 only on close (0x8a80f7).
- The match copies the committed block at kick-off (engine doc 1.2). So an assistant on the tactics screen must read +0xe44; the picker (which reads 0x5fbd00) does not see unsaved edits of an open tactics screen.

### A.8 Gold ring: three ways

(a) A widget of the original, added in the build wrap after `o_00899ea0()` (`columns.c:298`): for each dot (id 0x1d) whose slot is perfect, `0x55f990(1, x1-3, y1-3, x2+3, y2+3, 0, 0, style 0x10020, gold, gold, 0, 1, gold, 0, 0, 0, 0, -1)` thiscall on the player slot's Display. This is the same item as the original's custom-slot ring (0x89eaf9..0x89eb42: style 0x10020, flags 1, colours 0, text 0). Two details:
   - the widget create wrap scales the rect (`display.c:118..135`), so pass 800x600 numbers: either record the dot's own args at creation (new call sites in `tools/recomp/callsites.py`, all to 0x55F990: 0x89EA87 Overview unlocked dot, 0x89EAE4 Overview locked dot or unlocked 0x1e outline (tell them apart by arg 16, the id), 0x89F54F the With/Without Ball dot, locked or not) or divide the screen rect back;
   - widgets come from the fixed array of 1200 (no text, so inference: no heap block); still run the same-save check (on and off give equal saves), as the attribute groups slice found that layout can change later game decisions (`2026-10-15-attribute-groups.md`).
(b) Draw into the game's picture after the game draws the dot: `views_widget_drawn(w)` is called by the widget draw wrap `RT_WRAP(005ee590)` (`names.c:97..112`, `views.c:252`). Check the top node build (0x899ea0 / 0x89f700), id 0x1d, then `draw_circle` (`draw.c:39`, 1 px; draw two radii for a thicker ring) on the draw surface `[0xaebde4]` (+0x14 pixels, +0x10 pitch, +8 w, +0xc h; as `views.c:262..264`). No game memory changes, and screen dumps hold it. Widescreen dots are ellipses (42x35 px from 26x26), so an ellipse helper in `draw.c` would look better than `draw_circle`. A ring larger than the dot can be overdrawn by the name label below it in Overview (y+6..y+16).
(c) The SDL overlay, as `names_draw`: drawn at present time over the picture (`user32.c:385..405`), not in the game's pixels; add a `*_draw_surface` twin for dumps (`user32.c:431`).

Changing the dot's fill (+0x72/+0x74) after the build also works (the game draws it), but it loses the kit colour.

Recommendation: (b) or (a) for the ring (persistent, part of the screen); (c) for the hover tooltip (transient).

### A.9 Mouse and tooltip

- The game's mouse: x `[0xb67a20]`, y `[0xb67a14]`, set from WM_MOUSEMOVE by the window procedure (0x68d922, 0x68d928; input inventory). In the runtime these are screen pixels (the SDL logical size is `rt_screen_w x rt_screen_h`), the same space as widget rects. `names.c:334` reads them. The runtime's own copy: `static int mouse_x, mouse_y` (`user32.c:61`, set in `post_mouse` `user32.c:83`).
- Per-poll hook: `RT_WRAP(0055f620, input_poll)` calls `names_after_poll()` after the game's poll (`user32.c:1139`). A tooltip module can do the same: find the dot (id 0x1d) or list name (id 0x7d7) under the mouse with a plain rect scan (dots of a locked tactic have flags 1 and are not buttons, so do not filter on flags & 2 as `names.c:178` widget_under does), set `win_screen_dirty = 1` on a change.
- Draw: `draw_frame` (`user32.c:385`) draws `names_draw(renderer)` and `pitch2d_draw(renderer)` after the picture; add the tooltip there and in `win_dump_screen` (`user32.c:424`).
- No tooltip or text helper for the overlay exists. The only overlay text renderer is private to `pitch2d.c` (`text_width`, `draw_text`, `label`, DejaVu Sans Bold from `pitch2d_font.h`, sizes 13 and 17, cp1252, drawn into an ARGB SDL_Surface then a texture, `pitch2d.c:907..937`). A tooltip needs that code moved to a shared helper, or its own copy.
- Screen check at present time: `rd32(rd32(0xb74450 + 0x7e2)) == 0x899ea0 || == 0x89f700` (current node build, channel 0 as in `pitch2d.c:38`), Tactics_Screen = `rd32(node + 0x14)` (node slot 0; 0x7ff0b2 reads `[node + slot*8 + 0x14]`). Pure reads, no game call.

## B. Profile attribute colours

### B.1 How the existing colours work

- The Profile tab panel is `0x87a510` (called by the profile screen build 0x870700). Staff = node slot 0 (0x87a619..0x87a636, kept at the build's `[esp+0x20]`, 0x87a644).
- Cells: table 0xddf570, 36 cells of 0x65 bytes (name 100 bytes, value byte at +0x64). Attributes 1..31 with names from `0x5428a0(k, text, 100, 0)` (in the game's language) and values from `0x543440(viewer, staff, k)` or `0x543540` (0x87a725..0x87a776), then sorted by name (qsort 0x945333, 0x87a786), then five extra rows (0xff foot, 0xfe form, 0xfd morale, 0xfc condition, 0xfb on loan).
- Cell loop 0x87a863..0x87acc0: `[esp+0x14]` points at the value byte of the current cell. Name label 0x87aa09 (site `profile_name`, text "  %s"). Value label 0x87ac15 (site `profile_value`): an attribute (value byte >= 0) prints "%d" (0x98806c) in `[0xaebdec]` (0x87abde..0x87ac15); a hidden one (0xf9) prints 0x98e8c8 in orange.
- `RT_WRAP(00804100, label_create)` (`columns.c:460`): at sites `profile_value` and `squad_attribute` with `attribute_colours` on, it parses the text, and a whole number 1..20 gets its band colour (`attribute_colour` `columns.c:84`, `columns_attribute_colour` `columns.c:95`), written into arg 8 (`esp + 4 + 4*7`). It does not know which attribute or which player: it colours by the text alone. `condition_colours` works the same way on the next label after a condition or morale getter (`columns.c:406..454`). Options: `options.c:36`, `options.c:46` (both default "off" in the table), enum `options.h:25`, `options.h:30`.
- With `attribute_groups` on, the build walks a runtime table instead (`rt_groups_cells`, `groups.c:113`, called from the patched constant 0x87a81e on every build; the option check is inside). Its cells are copies of the game's cells, so the name and value layout is the same; heading and blank cells start with byte 1 and get an empty value text (`groups.c:167..182`). Two runtime-only cells, One On Ones and Consistency, carry English names (`groups_layout.c`).

### B.2 Identifying the attribute and the player at the value label

In the label create wrap, at return address `rt_site_profile_value` (0x87ac1a), 9 arguments are on the stack, so the caller's frame starts at `cpu.esp + 0x28`:

- value byte of the cell: `cell = rd32(cpu.esp + 0x28 + 0x14)` (the build's `[esp+0x14]`, 0x87a85b, 0x87acb2); its name is `cell - 0x64`;
- staff record: `rd32(cpu.esp + 0x28 + 0x20)` (the build's `[esp+0x20]`; edi at 0x87a842 is the player), or node slot 0;
- row and column: args 2 and 1 (`rt_arg(2)`, `rt_arg(1)`).

Attribute number k (1..31): match the cell name against `0x5428a0(k)` as `attribute_cell` does (`groups.c:74`). Cheaper: build a map cell address -> k once per build in `rt_groups_cells` (it runs after the sort and before the loop, `groups.c:113`), before its option check; for the runtime's group table the layout already holds k per cell (`groups_layout`, `l.cell[c][r]`). k uses the enum of `groups_layout.h` (alphabetical English order, `ATTR_ACCELERATION = 1` .. `ATTR_WORK_RATE = 31`), the same numbering as `picker.c:147`.

The positions line ("Meia-atacante (Esquerda/Centro)") is drawn by the profile frame 0x870700: `0x53ee50(player data, 0xde1f64, 2000, style 2)` at 0x87545e. It is a text of the ratings >= 15 (threshold rules in `groups_layout.c`, `groups_is_keeper`). The best position for a colour rule comes from the player data: line ratings +0x0f GK .. +0x15 F, +0x16 wing back, sides +0x17 right, +0x18 left, +0x19 centre, +0x1a free role.

### B.3 Where a "relevant attributes" colour goes

In `label_create` after the band colour (`columns.c:464..468`): with the new option on and `ret == rt_site_profile_value`, find k and the staff as above, compute the player's best role, and write green into arg 8 when k is in that role's key list, else keep (or set) the neutral colour. The key lists exist in `picker.c:156` (`keys[ROLE_GK..ROLE_FC]`, static) with the role choice `role_of` (`picker.c:207`); export them rather than copy them, so the profile and the pick agree. Hidden values (text from 0x98e8c8) are not numbers and stay orange. The squad list Attributes view (site `squad_attribute`, 0x45c7ca) has no cell table: its column gives the attribute (not traced here).

## C. Pick best team (picker.c, assistant.c, best_xi.c)

### C.1 Entry points

- Squad screen Assistant drop-down: `RT_WRAP(008040a0, cell_button)` turns Clear Squad (site `squad_clear` 0x458ad0) into an Assistant button with items id 0x60, data 1 best, 2 most match-fit, 3 under-21, 4 Team views (`assistant.c:104..137`). `RT_WRAP(004671f0, squad_input)` runs `picker_pick(club, team, kind)` for id 0x60 and returns -0xb (`assistant.c:140..162`).
- `picker_pick` (`picker.c:625`) = `picker_compute` (`picker.c:546`) + `store` (`picker.c:520`).
- Best XI and squad depth (Team views): `best_xi_build` (`best_xi.c:501`) calls `picker_compute_view(club, team, 1, formation masks, human manager, &p)` (`best_xi.c:512`) and `picker_depth` (`best_xi.c:388`); never stored. Formation list `tactics_list` (`tactics.c:42`).
- Test: `picker_check_turn` (`picker.c:635`, `RECOMP_PICK_CHECK`).

### C.2 How it chooses

1. Slots (`compute`, `picker.c:447`): 11 masks from the active tactic `0x5fbd00(club manager)` +0x12d (primary code only; +0x14e is ignored), or the given formation; subs = fixture +0x4d low nibble (next fixture in 30 days via 0x5acbe0, `picker.c:109`) or 5, at most 9, with fixed masks GK, D, M, M, F, M, D, F, M (`picker.c:83`).
2. Candidates (`load`, `picker.c:417`): squad club +0xd7 (50 pointers), real players only (staff id < `[0xae2364]`), not injured (0x62c400 == 2), not on national duty (0x7757d0), passing the squad screen test 0x45cbe0 for the fixture. Attributes from `0x5431e0(staff, k)` with the viewer mask 0x543280 (`picker.c:386..398`). Condition from 0x62c590. The daily fitness update 0x62c680 is skipped during the pick (`picker.c:137`).
3. Fit (`fit_bit`, `picker.c:183`): `min(position rating, side rating)` where the position rating is the highest of the mask's line bits (GK +0x0f .. F +0x15; wing back +0x16 also counts for a wide D/DM), the side rating is left +0x18 for 0x80, right +0x17 for 0x800, centre +0x19 for 0x100/0x200/0x400, none for GK.
4. Value (`value`, `picker.c:222`; `pick_value`, `pick_score.h:17`): the role from the bit that gave the fit (`role_of`, `picker.c:207`), then `sum(key attributes shown) * fit * 60 / count`; a GK slot needs GK rating >= 10, else -1. Key lists `picker.c:156`: GK Handling, Reflexes, Agility, Positioning, Jumping; DC Tackling, Marking, Heading, Positioning, Strength, Jumping; DL/DR Tackling, Marking, Pace, Positioning, Crossing; DM Tackling, Positioning, Passing, Teamwork, Work Rate; MC Passing, Decisions, Teamwork, Work Rate, Technique; ML/MR Crossing, Dribbling, Pace, Passing, Technique; AM Passing, Creativity, Decisions, Technique, Flair; FC Finishing, Off The Ball, Anticipation, Technique, Pace. Shown score = value / 1200 (`pick_shown`).
5. Order (`weight`, `picker.c:242`): empty slot worst, then fit < 10, then outside the kind's first group (kind 2: condition >= 90%; kind 3: age < 21), then value. Exact best total by the Hungarian method over the 11 slots (`assign`/`hungarian`, `picker.c:253..305`), then the subs from the players left (`solve`, `picker.c:309`).
6. Store (`store`, `picker.c:520`): `0x896fe0` (drop undo, clear), `0x896a90(club, slot, staff, team)` per slot, captain = best `0x6e1cf0` of the eleven via `0x897760`.

### C.3 What to change for the engine's rule

The engine (calc_ratings 0x6eecb0, see the engine doc section 2) rates a slot by the primary and the secondary code, sums line and side penalties, and scales by Versatility; it also punishes duplicate codes (recalc_side_score 0x6bbb60). The picker's `fit_bit` (min of two ratings, primary only) and its role keys differ. To make the pick "perfect" by the engine:

- replace `fit_bit`/`fit` (`picker.c:183..204`) with the engine fit (read `+0x14e` too; masks now come only from `+0x12d` at `picker.c:462`, so pass both codes);
- keep `value`/`weight` (`picker.c:222`, `picker.c:242`) but rank by the engine fit (0 = perfect) before the attribute score;
- the pick never changes the tactic, so clashes come from the tactic, not the pick: show them in the assistant, not in the picker;
- from the tactics screen, pass the working block +0xe44's codes as `formation` (`picker_compute_view`, `picker.c:554`), because `compute` otherwise reads the committed 0x5fbd00 block.

## Not checked

- The order of the two s16 in the ball zone +0x2729 (x first or y first).
- Whether two clashing slots with equal +0x143 bytes really show no dot (A.5); a screenshot of a 4-4-2 with two DC codes would settle it.
- Whether the runtime can switch the tab by writing +0x2727 itself. The game's tab click (id 0x15, data 1..3, checked at 0x8a1603..0x8a160d) keeps the old tab in +0x2728, writes the new one to +0x2727 and the old zone to +0x272d (0x8a1684..0x8a169c), then rebuilds; a runtime switch should do the same writes.
- The squad list Attributes view's column-to-attribute mapping (site `squad_attribute`).
