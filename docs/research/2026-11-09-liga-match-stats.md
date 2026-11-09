# Liga: team stats, player stats and the commentary of a played match (2026-11-09)

What the league mediator can send to the site, besides the result (`2026-11-09-liga-match-result.md`): the team
statistics of the "Estatísticas Jogo" panel, possession of the "Zonas Acção" panel, every column of the
"Dados <clube>" panel for each player, and the full commentary ("Relatório Jogo") as text lines with minute, in the
game's language. Code reading of the GS image `cm0102 - DB 2002-03.exe` (capstone), and one probe run (section 5).
No code change.

All offsets are in the **match record** (0xd7a bytes, `Match_Stats::fill_match_record` 0x729ff0). Team block of
side s (0 home, 1 away): `tb = rec + 0x11f + s*0x625`. Player row of slot r (0..19): `row = tb + 0x71 + r*0x49`.
Both are available in the wrap of `Match_Stats::record_match` 0x7293f0 **after** the call of the original
(`rt_arg(1)`), and in the wrap of `match_day_apply_match_result` 0x6b5f00 (`[entry+0x5f]`).

## 1. Match details tabs

The tab switch (0x719f12..0x719fcf, jump table 0x71a214) calls, each cdecl (int *x, int *y[, side]):

| Tab | Function |
|---|---|
| Panorama Jogo | 0x71c270 |
| Estatísticas Jogo | 0x71e040 (labels) then 0x71e750 (values) |
| Zonas Acção | 0x71f500 |
| Relatório Jogo | 0x721000 |
| Dados <mandante> / <visitante> | 0x7217a0 (headers; arg 0 home, 1 away) then 0x721cd0 (rows) |
| Classificações Jogadores | 0x722ed0 (rows by 0x723350) |

## 2. Team stats ("Estatísticas Jogo", values by 0x71e750)

`ebx` = record (`[x+0x5f]`, 0x71e7a2). Labels from 0x71e040 (English source strings at 0xa16870..0x99cae8; the GS
data shows them in Portuguese). Home value at `tb0`, away at `tb1` (= rec + 0x744):

| Label (EN / PT) | Team block | Shown as |
|---|---|---|
| Shots On Goal / Remates à Baliza | +0x08 u8 | %d (0x71e7bd) |
| On Target / No Alvo | +0x09 u8 | %d |
| Off Target / Ao Lado | +0x08 - +0x09 | %d (0x71e8d6..0x71e8f4) |
| Corners / Cantos | +0x0a u8 | %d |
| Free Kicks / Livres | +0x0b u8 | %d |
| Throw-Ins / Lançamentos | +0x0c u8 | %d |
| Fouls / Faltas | +0x0d u8 | %d |
| Offsides / Foras de Jogo | +0x0e u8 | %d |
| Passes Completed / Passes Acertados | s16 +0x13 * 100 / s16 +0x11 (attempted) | `%d%%`, `-` when +0x11 = 0 (0x71ec1e..0x71ec5b) |
| Tackles Won / Cortes Ganhos | s16 +0x17 * 100 / s16 +0x15 | same (0x71ed2c, 0x71edb3) |
| Headers Won / Cabeceamentos Ganhos | home: s16 +0x1b * 100 / s16 +0x19; **away: 100 - the home value** (0x71eed1..0x71eef8, the original reads the home block for the away side) | same |
| Yellow Cards / Cartões Amarelos | +0x0f u8 | %d (0x71ef4f) |
| Red Cards / Cartões Vermelhos | +0x10 u8 | %d (0x71efd3) |

Integer division (truncated). Other team block bytes: +0 goals, +1 shoot-out goals, +2 conceded, +0x1d s16 (engine
side +0x34, not shown), +0x33 kit/colour byte (used with the club by 0x53b640), +0x34 s8 captain slot (the " (c)" of
0x722045). The block is copied from the engine side block `engine + 0xf5bc + side*0x36` (0x72a50d..0x72a622).

**Possession and zones** ("Zonas Acção" 0x71f500, period index p from its drop-down; p = 3 is "Global", checked in
the probe; 0 first half and 1 second half sum to 3; 2 presumably extra time):

- Possession home % = `tb0 + 0x1f + p` (u8); 50 when it or the away byte is 0; away % = 100 - home (0x720a32..0x720aef).
- Zone shares (whole match, not per side): s16 `rec + 0x0c + 2p` (defensive third), `rec + 0x16 + 2p` (middle),
  `rec + 0x20 + 2p` (attacking third), each * 100 / their sum; the middle one is shown as 100 - the other two
  (0x720503..0x7205f4).
- "Tempo útil" (playing time): s16 `rec + 0x2a + 2p` in ticks of 1/11 minute (probe: 742 = 67' 27").
- `tb + 0x24 + p`, `+0x29 + p`, `+0x2e + p`: the three per-zone bars (0x72070b..); not needed.

## 3. Player stats ("Dados <clube>", rows by 0x721cd0)

Columns are ids 0..24; header strings at `[0xa16118 + id*4]`; page 1 shows ids {0..16, 22, 23, 24} (byte list
0xa16178), page 2 (the arrows) {0..4, 10..24} (0xa1618c). Each id is a case of the jump table 0x722d58
(`row + disp - 0x190`). A sub who never came on (slot >= 11 and row +0x32 == 0xff) shows no numbers (0x722326).

| Id | Header EN (PT on screen) | Row offset | Case |
|---|---|---|---|
| 0 | shirt | +0x1c u8; slot+1 when 0 | 0x721e03 |
| 1, 2 | card icons | +0x2c yellow count, +0x2d red | 0x721e9f, 0x721f51 |
| 3 | name | ids +0x08/+0x0c/+0x10 via `database_format_name_from_ids` 0x53e140; " (c)" when slot == tb +0x34 | 0x721fd3 |
| 4 | sub info | first of: +0x33 "inj %d", +0x34 "off %d" (sent off), +0x30 "sub %d", +0x32 "on %d" (PT on screen: "les 16", "sub 49", "ent 29"); minute = byte + 1 | 0x7221c8 |
| 5 | Pas (passes) | +0x3e | 0x7222f1 |
| 6 | Cmp (passes completed) | +0x3f | 0x722366 |
| 7 | Key (key passes; blank header in PT) | +0x40 | 0x7223dc |
| 8 | Tck / Crt (tackles) | +0x41 | 0x722452 |
| 9 | Won / Gnh (tackles won) | +0x42 | 0x7224c8 |
| 10 | Key (key tackles) | +0x43 | 0x72253e |
| 11 | Hea / Cab (headers) | +0x44 | 0x7225b4 |
| 12 | Won / Gnh (headers won) | +0x45 | 0x72262a |
| 13 | Key (key headers) | +0x46 | 0x7226a0 |
| 14 | Ast (assists) | +0x27 | 0x722716 |
| 15 | Sho / Rem (shots) | +0x25 | 0x72278c |
| 16 | On / Bal (on target) | +0x26 | 0x722802 |
| 17 | Int (interceptions) | +0x47 | 0x722878 |
| 18 | Run (runs with the ball) | +0x28 | 0x7228ee |
| 19 | Off (offsides) | +0x2b | 0x722964 |
| 20 | Fou (fouls committed) | +0x29 | 0x7229da |
| 21 | Fld (fouled) | +0x2a | 0x722a50 |
| 22 | Con (condition %) | +0x20 s8 | 0x722ac6 |
| 23 | rating (no header) | +0x35 | 0x722b58 |
| 24 | goals (no header, only when > 0) | +0x21 | 0x722bcb |

All u8 unless noted. So **assists exist** (+0x27; the result doc's "no assists" is wrong). Other row bytes: +0x00
staff id, +0x1d tactic position at the end (0 = goalkeeper; 0xfc went off, 0xff did not play, 0xfb empty row,
0x721dd6), +0x1f injured flag, +0x22 1 for the goalkeepers in the probe, +0x30/+0x32/+0x33/+0x34 minutes (0xff none).
No panel shows a playing position; slots 0..10 are the starting eleven (slot 0 the goalkeeper), 11..19 the bench.
Minutes played: on = +0x32 (0xff: 0 for a starter), off = first of +0x30, +0x33, +0x34 (0xff: full time, record
+0x4d is the last minute).

## 4. Commentary ("Relatório Jogo" 0x721000)

`Match_Events::format_event_line` **0x6d8d10**, thiscall, `ret 0x10`:

```
char *0x6d8d10(this = any (unused: ecx is overwritten at 0x6d8d1a),
               log_entry *e, MatchRecord *rec, int32 fixture_id, int16 line)
```

returns the static buffer 0xb67ea0 (cp1252, game language) or 0 when the entry has no text or no line `line`.
One entry can give several lines (segments split by `|` in the template, 0x6d8da7..0x6d8dc4): call with line =
0, 1, 2... until 0 (0x721412..0x72143d). Template: event table 0xb68790 + (id-8000)*18, variant = entry +2
(clamped in place at 0x6d8d72). Player names come from the record rows via `match_events_format_player_name`
0x6db2d0 (0x6d8e4d), so the record must be filled: call it after `o_007293f0()` returns, while the engine's log
`[engine+0x8f7a]` is still alive (the callers free it only after `record_match` returns).

The panel (0x721387..0x721693) walks log entries 0..count-1 (`log + 0x720 + 14*i`, count s16 log+6), with this =
the log, fixture_id = `[entry+4]` (the fixture copy's id; the hook can use `[fixture]`), and:

- skips entries when s16 `rec+0x4f` (engine +0x8ed4) is 0x1ef (all), 0x3de and minute >= 45, 0x483 and the
  previous minute >= 90, 0x528 and >= 105 (0x7213c5..0x721407); it was 0 in the probe.
- prints `"<minute+1> min"` (`<%d - minutes> min` 0xa168ec) in the left column only when the minute changes
  (0x7215d2..0x721604), and each line as `" %s"`.
- colours by event id (ids 8181..8184 red, 0x7214e6; others by the table 0x721724); not needed.

After the match day the log is gone; the panel then reloads it from `CM3_TEMP\human events1.tmp` /
`events2.tmp` (`computer events*.tmp` for a match no human watched) by `Match_Events::load` 0x6d9c40 with
`rec + 0xd69` (+8 id, +0xc human flag): only the last two matches are kept, so read the log in the record_match wrap.

The live match screen formats the same templates itself (0x6d7b00, table 0xb68790 at 0x6d7c0f..0x6d8bb7), one
segment per line delay, so the text is the same.

## 5. Probe run

A temporary block in the 0x7293f0 wrap of liga_host.c (removed; build-liga rebuilt from the clean source) wrote
the team blocks, rows and, for every log entry, `call_this(0x6d8d10, log, 4, {e, rec, [fix], line})`.
Run: job ligarun1 (test=1), Ophus FC 1-1 Xavante Club, 28.12.02; screens from the second (report=1) run.

- Team stats: shots 12/4, on 5/2, off 7/2, corners 2/0, free kicks 7/13, throw-ins 4/9, fouls 8/5, offsides 5/2,
  passes 186/270 = 68% / 253/339 = 74%, tackles 14/22 = 63% / 5/13 = 38%, headers 21/37 = 56% / 44%, cards 0.
  Possession tb+0x1f+3: 57 / 43; zones 125/327/164 = 20% / 54% / 26%; playing time 742 ticks = 67' 27".
  All equal to 02_estatisticas_jogo.png and 03_zonas_acao.png.
- Rows: Tim Flowers shirt 1, Con 97, Pas 10, Cmp 3, Tck 2, Won 1, rating 7, captain; Kieron Dyer shirt 8, Con 82,
  goals 1, Pas 27, Cmp 21, Key 2, Tck 1, Won 1, Key 1, Hea 5, Won 2, Ast 0, Sho 3, On 2, fouls 1, offsides 1,
  rating 8. Equal to 05_dados_mandante.png.
- Commentary: 139 log entries, 140 lines, the same as 04_relatorio_jogo.png line by line:

```
  1' Ophus FC montou a sua equipe para atacar
  1' Xavante Club teve um início muito cauteloso parecendo contente em apenas defender
 15' A bola foi recuperada por Asamoah / Cygan empurrou Asamoah / Foi marcada uma falta
 15' Litmanen ajeitou a bola para bater a falta
 16' Asamoah sofreu uma entrada dura e teve de sair / Ophus FC fez uma substituição
 16' Boa Morte substituiu Asamoah lesionado / Litmanen cobrou a falta / ...
 24' Ronaldo chutou em esforço / Ronaldo marcou gol !!
 84' Dyer marcou!! / E que golaço! (id 217, lines 0 and 1) / Ophus FC empatou a partida
 90' Soou o apito final
```
