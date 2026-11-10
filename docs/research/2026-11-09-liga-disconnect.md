# Research: a human manager who drops during the league match (league host, GS Mod v8)

Date: 2026-11-09. No code change. Image `cm0102 - DB 2002-03.exe` (= `/home/claude/gsmod/cm0102_2002.exe`), read with
capstone (VA = file offset + 0x400000). Every function below was read in that image. Builds on
`2026-11-09-liga-network-host.md` (channels, records, ready byte, holiday stamp), `2026-11-09-liga-select-team.md`
(Manager Status, resume), `2026-11-09-liga-match-result.md` (MATCH_DAY entry) and `2026-10-27-network-code-reading.md`
(sections 3 and 7).

New requirement: during the friendly, when one of the two human managers drops, the host pauses the match at once;
when he joins again and takes his club back, the match goes on. Each drop is reported to the site's moderator.

## 1. Short answers

1. The host learns of a drop only from its own socket: a `recv` of 0 or an error in `Network::receive_packet`
   0x77af20 frees the player slot and calls the disconnect callback, which removes the channel and puts the manager
   on holiday (`setup_on_network_player_left` 0x838c00). The original has no timeout of its own on the host. A clean
   quit, a crash or a closed browser tab is seen at once; a lost line (Radmin, Wi-Fi, a phone asleep) is seen only
   when the system's TCP gives up (section 2).
2. Between days the club goes on holiday ("Away"): the days go on and its assistant plays. During the match the
   match goes on: the leaver is taken off the match's viewers, and the other human's match screen keeps running the
   engine. If the leaver was the only human of that match, the host plays the rest at once (0x6b6970). The manager
   is not removed: the row stays (state 1, holiday 1, held by no channel) and can be resumed on Manager Status.
3. A dropped manager can connect again at any time a screen loop runs on the host, also during the match (the
   accept is in the monitor's packet poll). He gets Manager Status and resumes his manager. The original has no step
   that puts him back into the running match by itself, but its own path does it when he presses Continue Game: on
   the match day his human record still points at the match entry, so 0x725ca0 offers "Proceed to the match?" and
   opens the match screen 0x718aa0 again. He is then not counted as a viewer (the viewer list is filled only once,
   in `play_matches`), so the runtime should add him (section 5).
4. The match screen has a pause of its own: the match control button "Pause Match" / "Resume Match" / "Paused"
   (0x725b18..0x725b91). It is a per-channel flag in the match's view block plus a count; while the count is not 0
   the engine of that match does not step (0x6b5657..0x6b565f). The runtime can hold the match by setting the flag
   of channel 0 (the host, never a viewer) from the existing input-poll hook `win_liga_poll`, and must also keep the
   host's own channel not ready so that the match day cannot end while nobody watches. No new RT_WRAP is needed.
5. Relay (`tools/web/relay/game-relay.js`, bridge mode): when the browser's WebSocket closes (tab closed, page
   reloaded, browser killed) the relay destroys its TCP connection to the host at once and the host sees the close
   within a second (run below). When the browser's line is lost without a close, the relay notices nothing (it sends
   pings but never checks the pongs), so the host's connection stays up: nothing for at least 236 s in the run.

## 2. How the host learns that a client dropped

### Runtime socket layer (pure build: `src/recomp_rt/win/net.c` -> `net_core.c` -> `src/recomp_rt/host/net_*.c`)

| Step | Where | What |
|---|---|---|
| WSOCK32 `recv` | `net.c` (ordinal import) -> `nc_recv` (`net_core.c`) | `hn_recv` 0 (peer closed) or an error that is not "would block" sets `told` and returns 0 / -1. |
| Broken send | `nc_send` / `send_to_gone` (`net_core.c`) | A send into a dead connection is taken and dropped until a `recv` reports the close, so the game's leave path always runs from its `recv` (the comment above `send_to_gone`). |
| Dead peer timers | `connected()` -> `hn_set_keepalive(20 s, 5 s, 4)` | Linux/mac: about 40 s, Windows: 20 s + 10 probes x 5 s, about 70 s (`net_win32.c` ignores the count). Only on a connection with nothing waiting to be sent. During the match the host sends screens all the time, so the retransmission limit decides instead: Linux `tcp_retries2` = 15, about 15 min; Windows `TcpMaxDataRetransmissions` = 5 (not measured here). |
| No PING in the mediator | `net_core.c` control packets need the join check (`identity`), which only `net_lobby_install` sets; `net.c` skips it under `RECOMP_PURE` | The pure/liga build has no runtime ping or kick message; `nc_kick` still works (it closes the socket). |
| Desktop joiners | the original game over Radmin | No runtime on that side, so no heartbeat can be added there. While a match screen is open the joiner sends nothing on its own: its keepalive 0x568470 goes only after 30 s with no new screen (0x7fe1f1..0x7fe24e). |

### The game's handling (all on the host)

| Address | Function (map name, read) | What changes |
|---|---|---|
| 0x77b4a8..0x77b508, 0x77b52f..0x77b583 | `Network::receive_packet` 0x77af20 | `TcpIp::receive_from_connection` 0x8ae9c0 returns -2 (recv 0 / error, socket closed) or -1: slot socket index s16 at Network +0x4b8 + 2*slot := -1 (0x77b4f3, 0x77b56e), then the disconnect callback [Network +0xc3a66](slot + 1). Same in `send_packet` 0x77ac30 (0x77ad61..0x77ad80). |
| 0x7ff7b0 | `scrman_remove_player_records` (the callback) | Only when host flag [0xb77c80] is set. For each channel whose record 0 player slot (s16 0xb74c24 + 0x300*ch) is that slot: `remove_manager_record` 0x7ff990 until the count is 0, then count s16 [0xb77c5a + 2*ch] := 0 (0x7ff7ee). |
| 0x7ff990 | `ScreenManager::remove_manager_record` | Current channel s16 [0xb77c7a] := ch (0x7ffa27); for record 0 the top screen's close callback (node +4, 0x7ffa3c..0x7ffa4e; the match screen's is 0x71b120, it only frees the 2D view), `0x7fef10` frees the screen nodes, `0x55f290` on the channel's Display, then the left callback [0xdd6bf4](slot) (0x7ffaa1..0x7ffab3) while record +2 still holds the staff; then the records move down and the count drops (0x7ffab8..0x7ffb3f). |
| 0x838c00 | `setup_on_network_player_left` | Staff = record +2 of the current channel (0xb74c26 + 0x300*ch). Staff byte +0x5f 0 or 5 (being made): := 0, row free (0x838c48). Else, not on holiday: `set_on_holiday` 0x5fd2f0(1, 0) -> dword +0x9a01 of the human row := 1 and holiday count [[0xb63c98] +0xc] + 1 (0x5fd38e..0x5fd39e). Then jumps to 0x6b6970. |
| 0x6b6970 | `match_day_drop_viewer_and_finish_match` | Human record R = 0xb73390 + 0xf6*i (`0x765480`(staff), per staff, not per channel); entry = R +0xe2. If another human row (state != 0) has the same entry: when that human is on this same channel, return; otherwise "someone else", do not finish (0x6b69d7..0x6b6a3d; note it does not test that the other human is still connected). Then removes this channel from the view block V = [entry +0x5b]: V+5[ch] / V+0x105, V+0x45[ch] / V+0x106, V+0x85[ch] / V+0x107, V+0xc5[ch] / V+0x108 (0x6b6a4c..0x6b6aec). Only when no other human has the entry: makes the engine if needed (0x6b7e50, 0x6b7f20), runs `run_match_steps` 0x6b98c0(-1) to the end (0x6b6b76..0x6b6ba2), `record_match` 0x7293f0 (0x6b6c70), frees the engine. |

Fields that the runtime can watch: the channel count s16 [0xb77c5a + 2*ch] goes to 0; no channel record holds the
staff any more (`find_manager_channel` 0x7fffa0 = -1); the staff's holiday dword (0x5fd210) is 1; V+5[ch] = 0.
`club_here()` of `liga_host.c` already turns 0 at once, because it walks the channel records.

Timeout in the game: none on the host. `receive_packet` only reacts to recv results. The timed Continue of the
monitor ([0xdd6bec], 0x7fcc54..0x7fccbf) is not a disconnect timeout and is unused. The joiner's 30 s keepalive is
not checked by the host.

## 3. What the original does with the club

| Moment | What happens (code) |
|---|---|
| Between days | Holiday (above). The day loop waits only for channels in use, so the days go on. The club's matches are played by its assistant: on the match day `human_manager_is_human_club` 0x600a50(club, 0, ...) refuses a manager on holiday (holiday dword test 0x600b7a), so `play_matches` 0x6b4360 opens no squad screen and makes no viewer for him (0x6b4553, 0x6b45bf). If neither club has a human, the friendly is a background match and is played with no stop, and `liga_host.c`'s result hook 0x6b5f00 would report it as a normal result. |
| Match day, before kick-off | The leaver was registered as a viewer (0x6b46ba..0x6b46ef). 0x6b6970 takes him off (V+0x105 - 1). The other human's match screen makes the engine when all remaining viewers are at the match screen (V+0x106 == V+0x105, `MATCH_DAY` 0x6b5260 at 0x6b52bf..0x6b52f8) and kicks off without him. |
| During the match, the other human watching | The match goes on for the other viewer (0x6b6970 only removes the viewer). The leaver's club is on holiday. Who makes its in-match changes was not traced: the engine re-tests the club with 0x600a50(club, 1, 1, 0, 0) (for example at 0x6ba783), and argument 1 = 1 skips the holiday test (0x600aab), so the side still counts as human there. |
| During the match, no other human of that match | The host plays it to the end at once and records it (0x6b6b76..0x6b6c70). |
| Both humans of the friendly drop | Neither finishes it (each finds the other's row with the same entry). Nobody steps the engine; the match day ends only when every channel in use is ready, and then `play_matches` plays the rest at once (0x6b488b..0x6b48ac) and records it. With the host on holiday on Latest Scores, the stamp is refreshed while [md+0x34]+0x67 != 2 (0x71b405..0x71b444), so only `liga_host.c`'s "10 s on a screen, mark ready" rule ends it (liga_host.c, P_RUN). |

## 4. The match loop on the host, and its pause

### Who advances a watched network match

| Address | Function | Role |
|---|---|---|
| 0x7fc7e0 | `ScreenManager::monitor` | Each pass: one packet (0x7fcaed) or, with none, the next channel 1..15 with records and not done (0x7fcb93..0x7fcbee), then channel 0 through the input poll 0x55f620 (0x7fcbf2..0x7fcc14). The chosen channel's input runs with the widget or -1. So a remote viewer's match screen gets -1 calls with no clicks, and the host's input poll (`win_liga_poll`) runs once per round. |
| 0x718aa0 | open match screen, cdecl(staff, entry) | Pushes build 0x718e90, input 0x71a240, close 0x71b120 (0x718ac6..0x718adf); param 0 = entry, param 1 = state 1 (0x718aec..0x718b08). Called from 0x725dbd (Continue -> "Proceed to the match?" Yes) and 0x7280a0 (waiting screen 0x727fb0). |
| 0x71a240 | match screen input | State (param 1): 1 Waiting (0x71a2fd: makes the engine through 0x6b5260 when all viewers are ready, then state 2), 2 Kick Off, 3 Re-start (half time), 4 running, 5 finished. In state 4 with no click it calls `MATCH_DAY` 0x6b55c0(entry) (0x71a4f2..0x71a4fd). Labels by 0x725a70. |
| 0x6b55c0 | `MATCH_DAY` step of a watched match, thiscall [0xb67a50], (entry), ret 4 | V = entry +0x5b, engine = entry +0x57. (a) An event not yet seen by every viewer (V[0] != 0, V+0x107 != V+0x105): shows it to this channel, return 1 (0x6b55f8..0x6b5654). (b) Pause: V+0x108 != 0 -> no engine step, plays a background match instead (0x6b5657..0x6b565f -> 0x6b5982: 0x6b5ce0(0), 0x6b5a70). (c) Speed: waits until ms 0x90c510 >= V+0x10d + V+0x109 (0x6b5680..0x6b56a8). (d) `run_match_steps` 0x6b98c0(engine, 1), entry +0x67 := state (0x6b572c..0x6b5740). |
| 0x6b48ac.. | `play_matches` after the monitor | Plays every watched match that is not finished to the end (0x6b488b..0x6b48ac). |

### View block V = [entry + 0x5b] (made in `play_matches`, cleared at 0x6b44a0..0x6b44db)

| Offset | Meaning | Read / written at |
|---|---|---|
| +0x00 | event flags of the last step (8 event, 0x20 period end, 0x40 finished, 1/2 goals, 4 time) | 0x6b57df..0x6b5884 |
| +0x05 + 4*ch, +0x105 (byte count) | viewer channels | set 0x6b46d3..0x6b46ef; removed 0x6b6a56..0x6b6a6b |
| +0x45 + 4*ch, +0x106 | at the match screen, ready for kick-off | 0x6b52bf..0x6b52f8 |
| +0x85 + 4*ch, +0x107 | has seen the current event | 0x6b560e..0x6b5639 |
| +0xc5 + 4*ch, +0x108 | paused by this channel / pause count | below |
| +0x109, +0x10d | delay ms, time of the last step | 0x6b5693..0x6b56a8 |

### The pause that the original already has

- Match control button (widget id 2) in state 4: toggles V+0xc5[ch] and V+0x108 +-1 (0x71aca5..0x71acf0).
- Label (0x725b18..0x725b91): own flag set -> "Resume Match"; else V+0x108 != 0 -> "Paused" (flag 0x40, not
  clickable); else "Pause Match".
- Also set by the original: half time (0x71a725..0x71a767), a click on a player (0x71aa95..0x71aabc), a side bar
  screen opened from the match (V+0xc5[ch] := 0xfffffc71, 0x71ade8..0x71ae14); Kick Off / Re-start clears the own
  flag (0x71ad0f..0x71ad4a); a holiday viewer is released at 0x71a47a..0x71a4cb.
- Nothing resets the whole array during the match (only the setup at 0x6b44b6), and every write uses the current
  channel's index. Channel 0 is the host, which sits on Latest Scores and is never a viewer of the friendly.

## 5. Rejoining during the match

| Need | Code |
|---|---|
| A free player slot and a screen loop running on the host | Accept only in `receive_packet` (0x77af5a, `TcpIp::accept_connection` 0x8ae840), which the monitor polls every pass (0x7fcaed): Manager Status before Finish, every day's monitor, and the match day's monitor 0x6b481a, so also during the match. While the host works out a day (no monitor) the connection waits in the listen backlog. |
| A channel and a first screen | `scrman_add_player_record` 0x7ff630 -> joined callback [0xdd6bf0] = `setup_on_network_player_joined` 0x838a80: holiday count > 0 -> Manager Status 0x81ff10 (0x838a85..0x838a95). |
| Take the club back | Row id 0x18 of a holiday manager held by no channel (0x82033e..0x8203d1) -> password box 0x8230b0 or resume 0x823660 -> `set_computer_controlled`(0), `set_on_holiday`(0), staff into the channel's record (0x823363..0x8233f0). `liga_host.c`'s wrap of 0x820950 lets it through for club A/B on a channel with neither. |
| Back into the match | Manager Status input in a running game passes every widget, -1 too, to the menu bar 0x7615d0 (0x820c6b..0x820d14). A click there goes to 0x725ca0 first (0x762070 -> 0x76234c..0x76238a). Continue Game (0x3e8) with R +0xe2 = entry (still set: it is cleared only after the monitor, 0x6b481f..0x6b485c) opens "Proceed to the match?" 0x725f70 (0x725f31..0x725f46); Yes -> 0x803d80, "Waiting for other players...", 0x718aa0(staff, entry) (0x725d6d..0x725dc5). Not run. |
| What is missing | The new channel is not in V+5 / V+0x105 (filled only at 0x6b46ba). 0x6b5260 is skipped because the engine exists (0x71a302..0x71a307), so he goes to state 2 "Kick Off Match". Without registration the event sync counts only the other viewer, and events stepped by one channel may not be shown on the other (0x6b55f8..0x6b5639). |

So rejoining mid-match works through the original's own screens, with two gaps that the runtime fills: the match
must not run while he is away, and his channel must be added as a viewer.

## 6. Relay behaviour (run)

Script: `/tmp/claude-0/-home-claude/cf9fd486-a964-574e-8b99-eb7a5918283c/scratchpad/relaydrop/test.js` (a TCP server
in place of the host sending 200 bytes a second, `game-relay.js --bridge 10.66.0.1=127.0.0.1:16667`, a Node
WebSocket client in place of the browser).

| Case | Host sees |
|---|---|
| Browser closes the WebSocket (tab closed, reload) | FIN at once (0.00 s after the close); the game's recv returns 0. |
| Browser process killed (crash) | FIN about 1 s later. |
| Line lost, no close (iptables DROP of the client's port both ways) | Nothing for 236 s, end of the run. The relay keeps writing pings and host data into the dead socket; `Ws` ignores pongs (`if (op === 10) continue;`). Its TCP gives up only at the system's retransmission limit (Linux about 15 min). On the Windows VPS behind Apache the limit is the system's too; not measured. |

Bridge code: `onBridge` ends the TCP with `tcp.destroy()` from `ws.onClose`, and `Ws` calls `onClose` on the socket's
`close` or `error` and on a close frame.

## Recommendation

All of it in `liga_host.c` (and one JS change), with the wraps it already has: the input poll hook `win_liga_poll`
(user32.c 1168) and `RT_WRAP(007615d0, liga_menu_bar)`. No regenerate.

### A. Hold (`liga_poll`, P_RUN, every call, before the 1 s throttle)

```c
/* our entry: MATCH_DAY [0xb67a50], entries [md+0x19], 0x69 bytes, count [md+0x21], is_our(entry+0) */
uint32_t e = our_entry();                         /* 0 when today has no match day or not ours */
int absent = !club_here(club_home) || !club_here(club_away);
int over = e && (g_mem[e+0x67] == 2 || g_mem[e+0x67] == 8);
hold_match(e && !over && absent);                 /* V = rd32(e+0x5b) */
hold_days(absent && !over && phase == P_RUN);     /* also before the match day */
```

- `hold_match(on)`: V = [e+0x5b]; on and V+0xc5 (channel 0) == 0 -> V+0xc5 := 1, byte V+0x108 + 1. Off and it is 1
  -> V+0xc5 := 0, V+0x108 - 1. The engine stops at its next step (0x6b5657); the remaining human sees "Paused"
  (0x725b54) and can still open his screens. Other matches of the day go on in the background (0x6b5982). Also
  clear the flag when the phase leaves P_RUN.
- `hold_days(on)`: keep the host's channel not ready so that neither the day nor the match day can end with a club
  missing: skip the "10 s on a screen, mark ready" and the "match over, 90 s" rules, write byte 0xb74c42 := 0, and
  refresh the host's holiday stamp (0x5fdd30 with ms 0x90c510, as Latest Scores does at 0x71b436..0x71b444) so the
  holiday continue (0x76222a..0x76228a) does not fire. This covers a drop before the match day (no assistant match)
  and both humans gone during the match (no "play the rest" at 0x6b488b).
- Release when both clubs are here and each human's channel has the match screen on top with state 4: node =
  [0xb74c32 + 0x300*ch] (record 0 +0x0e), build [node] == 0x718e90, param 0 [node+0x14] == entry, param 1
  [node+0x1c] == 4 (`get_screen_param` 0x7ff010 reads node + 0x14 + 8*i, 0x7ff0b2). Before the match day, release
  as soon as both clubs are here.

### B. Put the returning human back into the match (`liga_menu_bar`, wrap of 0x7615d0)

When `hold` is on and the current channel ch != 0 holds the staff of club A or B (resumed: state 1, not on holiday)
and its top screen is not the match screen, do as 0x725d6d..0x725dc5 does and return -4:

```c
call_this(0x803d80, 0xb74450, 0, NULL);                       /* back to the base screen */
uint32_t a[2] = {staff, entry}; call_c(0x718aa0, 2, a);       /* the match screen, state 1 -> 2 */
V+5[ch] := 1, V+0x105 + 1; V+0x45[ch] := 1, V+0x106 + 1;      /* viewer, ready (as 0x6b46d3, 0x6b52d1) */
rt_ret_cdecl((uint32_t)-4);
```

Manager Status of a running game calls 0x7615d0 with -1 at each monitor round (0x820d14), so this runs right after
he resumes, with no click. He then presses "Kick Off Match" (state 2 -> 4, 0x71ad0f), and A releases the hold. Also
check R +0xe2 = entry for his staff (0x765480); it is still set during the match day's monitor. If the joiner takes
the Continue path himself (section 5) the poll only has to add the viewer: V+5[ch] == 0 while his top screen is the
match screen.

### C. Report

- On each change of `club_here` in P_RUN (absent -> present and back), append one line to `desconexoes.txt` in the
  out folder and write status.txt at once, not every 10 s:
  `drop=<home|away>;<manager>;<game date>;<minute or ->;<UTC time>` and `back=<side>;<manager>;<seconds away>`. The
  minute is engine tick / 11 + 1: s16 [[e+0x57] + 0x8ed0] / 11 (0x6b5884..0x6b5897). status.txt: `paused=1`,
  `absent=home|away`, `msg=jogo pausado: <club> desconectou`. result.txt: `drops=<n>` and the lines, so the
  moderator sees them with the result.
- The sidecar `mediador.js` `pump()` reads status.txt every turn and can post the drop to the site at once.

### D. Faster detection of a lost line (no game change)

- Relay: in `Ws`, note the time of every frame (pong included); in the 20 s ping timer, close the connection (for
  example code 4408) when nothing came for 45 s. `ws.onClose` then destroys the TCP to the host, and the hold starts.
  Browsers answer pings by themselves.
- Runtime, accepted connections: cap the retransmission time in `hn_set_keepalive` (`host/net_win32.c`
  `TCP_MAXRT`, `host/net_posix.c` `TCP_USER_TIMEOUT`), for example 30 s, so a Radmin joiner whose line dies during
  the match is dropped in about 30 s on the Windows VPS. This is runtime C (no regenerate) but touches every network
  game; scope it to the liga build if wanted.
- Optional: a maximum wait (job key, for example `espera=600` s). After it the module stops the hold and the original
  goes on with the club on holiday (its assistant), and status/result say `abandono=<side>` for the moderator.

### Not recommended

- A new RT_WRAP of 0x6b55c0 (return 0 while held) would also work but needs the 25 min regenerate, and the native
  pause gives the remaining player the right label.
- Writing V+0x105 up by one to keep the match at "Waiting" before kick-off: it only works before the engine exists.

## Open points

- None of the hold was run. A test: two joiners on the friendly, kill one joiner's game at minute 20, check
  "Paused" on the other and that the minute does not move; rejoin, resume the manager, check that the match screen
  opens and that Kick Off resumes it; the same with both joiners gone.
- In-match decisions for a side whose manager is on holiday (section 3) were not traced.
- [0xb67a48] in 0x725ca0 (0x725e65) and [0xb77c84] (tested at 0x71a240 and 0x725cc0) were not identified; both are
  0 on the paths read here in the runs of the earlier notes.
- Windows retransmission time with the default settings was not measured.

# Part 2: end the friendly at a given minute ("interrupted" match and its rest)

Requirement: when a dropped manager does not come back, the host ends the friendly at the current minute (for example
60') so that the original records it normally (`record_match` 0x7293f0, `match_day_apply_match_result` 0x6b5f00,
statistics record and commentary with minutes 1..60 only, the post-match save opens for the screenshots). The
rescheduled rest is a new friendly that the host ends the same way at a limit (for example 30').

## 7. The match clock and the period end in the engine

Engine fields (CM3_MATCH_ENGINE, `this` of `run_match_steps` 0x6b98c0):

| Field | Meaning | Read / written at |
|---|---|---|
| s16 +0x8ed0 | match clock in ticks, 11 a minute; event minute = tick / 11 (stored 0-based, shown + 1) | +1 per tick at 0x6b9ed8; + a random count after a stoppage at 0x6b9f7b (also 0x6ba6c4, 0x6ba70f); := 495 at half time 0x6bd9d6 |
| s16 +0x8ed4 | end of the current period: 495 first half, 990 second half, 1155 / 1320 extra time, 1 / 0 after the end | set 0x6b82a8 (495), 0x6bda2b (990), 0x6bdb88 (0), 0x6bdc88 / 0x6bdd7e (1155), 0x6be0dc (1320) |
| s8 +0x8eb7 | added time of the period in ticks | += random at 0x6b9f96; := 0 at half time 0x6bd9df |
| u8 +0x8eb2 | kick-off pending (8 after half time / full time / goals) | 0x6bda34, 0x6bdb37 |
| u8 +0x8eb3 | extra time (4) / shoot-out (1) pending | 0x6bdaf7, 0x6bdb1c |
| u8 +0xf638 | abandon minute, 0xff none | 0x6b9e98..0x6b9ebc |
| byte +0xf5bd, +0xf5f3 | goals of each side | 0x6bd9a2, 0x6bda86 |
| ptr +0x4792 | the fixture copy (entry + 4); +0x38 word flags, +0x43/+0x44 score, +0x45/+0x46 half-time score, +0x47/+0x48 after extra time | |

Per tick, after the increment, `run_match_steps` calls `period_completed` 0x6bd930 (the assert string at 0xa158f8 names
it) and dispatches its result through the table at 0x6bab7c (0x6b9ee8..0x6b9ef9): 0 play on (0x6b9f00), 1..3 a
period ended, 4 the match ended (0x6ba94d).

`period_completed` 0x6bd930 switches on +0x8ed4 (0x6bd94b..0x6bd97b):

- 495: when tick > 495 + added (0x6bd981..0x6bd996): half-time score into the fixture +0x45/+0x46, event 433 "Half
  time" (0x20f1), tick := 495, added := 0, +0x8ed4 := 990, kick-off pending, players' half-time recovery 0x6f5810(0);
  returns 1.
- 990: when tick > 990 + added (0x6bda68..0x6bda7a): score into fixture +0x43/+0x44; extra time or a shoot-out only
  when the fixture flags +0x38 ask for it and the score is level (bit 1 -> +0x8eb3 4, bit 0x20 -> +0x8eb3 1, bits 2 and
  0x4000 the second-leg cases, 0x6bdaa4..0x6bdb1c); else 0x6be120 for each side, kick-off pending, players' full-time
  pass 0x6f5810(1), +0x8ed4 := 0, returns 4 (0x6bdb25..0x6bdb98). The clock is not reset at full time.
- 1155 / 1320: the extra time periods; the byte +0x1a8 ends them at once (golden goal, 0x6bdfed, 0x6bde64), with the
  score written to +0x47/+0x48 (after extra time) instead of +0x43/+0x44.

Case 4 (0x6ba94d): man of the match 0x6d0f80, aggregate, tactics 0x896290; with nothing pending 0x6d1cc0, then
0x6ce460, 0x6d4a20 and `run_match_steps` returns 2 (0x6ba824..0x6ba846). The "Final whistle" event (id 193) is
logged in this step.

A friendly does not go to extra time: its fixture flags +0x38 are 0 (read in both probe runs below), so the 990
branch always ends the match.

Other ways to stop that the original has, and why they do not fit:

- Abandon: +0xf638 = minute (not 0xff) -> before the next increment, when minute * 11 < tick (0x6b9e98..0x6b9ebc),
  goals := 0xfd, fixture +0x43 := 0xfd, event 571 "the match abandoned", returns 8 (0x6ba906..0x6ba94a). The result is
  void (0xfd skips the result handlers in 0x6b5f00) and `match_day_drop_viewer_and_finish_match` does not record a
  state-8 match (0x6b6ba4). Not a result.
- `match_day_drop_viewer_and_finish_match` 0x6b6970 and `play_matches` 0x6b488b: `run_match_steps`(-1), which plays
  the rest of the 90 minutes. Not "end now".
- +0x8eb7 alone cannot bring the end below 990 - 128 ticks (78'), and the half-time branch cannot end the match.

## 8. Recipe: jump the clock past the period end, then put it back

1. Trigger, inside the tick: `win_random_hook` (user32.c, called from the existing `RT_WRAP(0090cfc0, game_random)`,
   which is in the pure / liga build: `o_0090cfc0` is in build-liga's generated code). The engine calls random many
   times in every tick, after the increment and the period check. The hook is a function pointer that liga_host.c sets
   in its constructor; no regenerate.
2. At the first call with our match running (MATCH_DAY [0xb67a50] entry, engine [entry+0x57] != 0) and tick >= L * 11,
   and with +0x8ed4 == 990 or L <= 45 (in the first half's added time the tick passes 495..519 before the second half
   restarts at 495):
   - save tick and the log count (Match_Events [eng+0x8f7a], s16 +6);
   - when +0x8ed4 == 495 (first half): fixture +0x45/+0x46 := the goals now (the half-time score is otherwise -1);
   - tick := 990 + 127, +0x8ed4 := 990, +0x8eb7 := 0. The 127 keeps any added time drawn later in the same tick
     (0x6b9f96) below the jump; with a plain 990 the second probe run played 3 more ticks and the AI made two
     substitutions "in the 90th minute".
3. The next tick ends the match through the normal full-time path (state 2, `record_match`, `apply_result`).
4. Fix-up in the existing `RT_WRAP(007293f0, liga_record_match)`, first thing, before its card scan: tick := L * 11
   (so record +0x4d "last minute" = L, as a full match has 90); every log entry from the saved count on with minute >
   L - 1 gets minute L - 1 (in the runs only the "Final whistle"); MATCH_PLAYER minute bytes +0x17, +0x20, +0x21,
   +0x22 (eng + 0x4796 + k * 0x1be, k < 40) above L - 1 get L - 1 (`fill_match_record` 0x729ff0 builds the record rows
   and the events from these). The record and the saved log then hold only minutes shown 1..L.
5. In a watched match also put the clock back in `liga_poll` as soon as entry +0x67 == 2, so the match screen does not
   show 101' after the whistle (0x6b55c0 refreshes the live record with 0x729ff0 after each step, 0x6b590f..0x6b591c).

The interrupted match: the match is held (V+0x108, Part 1) and nobody comes back. From `liga_poll` (between two ticks,
so no hook is needed): L := tick / 11 + 1, then the same writes as step 2 (tick := 1117, +0x8ed4 := 990, +0x8eb7 := 0),
and release the hold. A remaining viewer's next step (0x6b55c0) ends it; with no viewer, release the host's channel
(Part 1, hold_days) so the monitor returns and `play_matches` runs `run_match_steps`(-1) at 0x6b4894, which ends it in
one tick. Then the fix-up of step 4 with the saved tick. During a half-time break (kick-off pending) the engine first
logs the kick-off at the jumped clock; the fix-up clamps it too.

The rest as a new friendly: the same hook with the job's limit (for example 30). The site adds the offset (61..90)
itself; the game's minutes are 1..30.

Granularity: the hook acts inside the first tick of minute L+1 (shown), so ticks 1..L*11-1 are played in full and the
whistle comes one tick later. From `liga_poll` alone this is not exact: a viewer's step is one tick, but the monitor
can step two viewers per round, events need no delay, and the clock jumps several ticks after a stoppage (0x6b9f7b).
The poll is enough for the interrupted case (the match is held).

## 9. Probe runs

A scratch copy of liga_host.c with the hook and the fix-up (`/tmp/claude-0/-home-claude/cf9fd486-a964-574e-8b99-eb7a5918283c/scratchpad/endmin/liga_probe_host.c`),
compiled with build-liga's flags and linked into a scratch binary (`.../endmin/cm0102_probe`); repo source and
build-liga untouched. Job `test=1` (both clubs count as present, the assistants play the friendly as a background
match, `run_match_steps`(-1)), wml.sav, Ophus FC x Xavante Club on 28/12/2002.

| Run | Trigger | Result |
|---|---|---|
| L = 30 (first half; clock := 990) | tick 330, +0x8ed4 495, added 24, from 0x6f44c6; flags +0x38 0 | ended at tick 991, state 2; 1-0; record +0x4d 30 after the fix-up; only the "Final whistle" after the jump |
| L = 60 (clock := 990) | tick 662 (from 0x6b9f8d, after a stoppage jump), added 5 | ended at tick 993: added time drawn after the jump; two substitutions logged at 89, clamped |
| L = 60 (clock := 1117) | tick 660, from 0x6f44c6 | ended at tick 1118; only the "Final whistle" after the jump; 2-0, an injury (16 days) at 16'; every stats line minute <= 60, +0x4d 60 |

For L = 30, the second run (report=1, record from report.txt) loaded the post-match save and took every screenshot:
Panorama Jogo shows 1-0 with Adriano 10 and a missed penalty 23; the Relatório Jogo commentary runs 1..30.
Files: `.../endmin/run30/out`, `.../endmin/run60b/out`.

Side effects seen or read:

- Players' condition: the full-time pass 0x6f5810(1) runs as at 90' (rest by minutes played, 0x6f5926..); fitness
  after the match reflects L minutes of running. Possession and the other team stats count only the ticks played.
- The second-half period arrays of the record (+0x0c..+0x33) are empty when L <= 45; the half-time score is the
  score at L (written by the recipe).
- Ratings and the man of the match come from the normal full-time code (0x6d0f80).
- liga_host.c's card scan in the record_match wrap must run after the fix-up (the probe did it the other way round).

## Recommendation (part 2)

- Job keys: `limite=<L>` (end the match at minute L; the rest of an interrupted match) and the module's own
  "interrupt" decision (drop not back within the wait, Part 1). Report `interrompido=<minute>` / `limite=<L>` in
  result.txt and status.txt.
- In liga_host.c: set `win_random_hook` in the constructor (extern from user32.c); in it, return the result untouched
  unless phase == P_RUN, a limit is armed and [0xb67a50] holds our entry (cache the entry; clear the cache when
  [0xb67a50] changes); then step 2. The fix-up in `liga_record_match` (step 4) and the clock restore in `liga_poll`
  (step 5). The interrupt from `liga_poll` while held.
- No regenerate: `game_random` 0x90cfc0 and `record_match` 0x7293f0 are already wrapped in the liga build.

Open points:
- A watched network match was not run with the recipe (the probe ran a background match); the step path differs only
  in who calls `run_match_steps` (0x6b55c0, one tick per call).
- An interrupt during the half-time break and a limit inside the first half's added time were not run.
