/* The tools build (RECOMP_TOOLS): the engine marks of the tactics screen and "Otimizar Tática", made by this
 * program alone from the screen it shows, so they work also as a joiner of a network game whose host is another
 * program (the original GS Mod). The host builds the screen; the joiner only replays it (net_focus.c). Here:
 *
 * Reading the Overview tab (docs/research/2026-11-07-tactic-assistant-hooks.md A.4, A.6):
 * - the playing area: the drop target widget id 0x1c (458, 153)-(772, 537) in 800x600;
 * - one dot per formation slot: widget id 0x1d, data = slot, box (x-13, y-18)-(x+13, y+8) round the point (x, y) of
 *   the slot's primary code; the point of a code is get_pitch_point_for_position_flags 0x8ad780 (cdecl: code, l, t,
 *   r, b, &x, &y, centre_in_line), centre_in_line = another slot of the line has a centre code (0x5b2e80);
 * - a secondary code different from the primary: a dashed line (style 0x2400) from the primary point to the
 *   secondary point (0x89e774);
 * - the player of slot s: the list row s (outside a match the row is the slot): number box id 0x19 data s, the
 *   name in column 4 of the same area and row. The player data come from the save on this computer (net_focus.c).
 * The Overview is the tab whose cell is a label: the other two are buttons id 0x15 with data 2 and 3.
 *
 * Marks: a gold ring round each dot whose player has no engine penalty there (engine_fit.c), and on the mouse a box
 * with what is missing, as tactic_assistant.c draws them in Bosman Edition. The instructions are not on the
 * Overview, so the box speaks of positions only.
 *
 * Otimizar Tática (a button drawn by this program left of Last Match, where the original has none): the same
 * eleven players stay; each gets the code pair (without ball, with ball) where the engine likes him best, by
 * exchanging places among them and by moving places near their own (fit_positions of tactic_assistant.c, with no
 * player change). The changes are made as a person makes them, with the mouse on the Overview: a dot dropped on
 * the point of a code makes it the slot's code, or swaps the two slots when another slot has it (input 0x89f710:
 * 0x5b2ba0 / 0x5b2f30, 0x8a20f0..0x8a22ff); the dashed outline (id 0x1e) dropped on a point sets the secondary code
 * only (0x8a2507..0x8a275f). After each drop the host sends the new screen, and the next step is planned from it.
 * Nothing is saved until the person clicks Ok, as after his own drags. */
#include "win.h"
#include "engine_fit.h"

#include <SDL.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b);
int p2_text_width(const char *t, int big);
int p2_text_height(int big);
int netsave_players(const char *const *names, int n, int base, int *found);
void win_macro_mouse(uint32_t msg, int x, int y);
extern int (*win_click_hook)(uint32_t msg, int x, int y);
extern void (*win_liga_poll)(void);

#define W_BASE 0xba95eu
#define W_SIZE 0x18cu
#define W_COUNT 0x12e9a0u
#define MOUSE_X 0xb67a20u
#define MOUSE_Y 0xb67a14u
#define SCRATCH (0xde1f64u + 1400u)
#define PITCH_POINT 0x8ad780u
#define WM_MOUSEMOVE 0x200u
#define WM_LBUTTONDOWN 0x201u
#define WM_LBUTTONUP 0x202u
#define WM_RBUTTONDOWN 0x204u
#define WM_RBUTTONUP 0x205u

static const uint16_t codes[31] = {0x1, 0x82, 0x102, 0x202, 0x402, 0x802, 0x84, 0x104, 0x204, 0x404, 0x804, 0x88,
                                   0x108, 0x208, 0x408, 0x808, 0x90, 0x110, 0x210, 0x410, 0x810, 0xa0, 0x120, 0x220,
                                   0x420, 0x820, 0xc0, 0x140, 0x240, 0x440, 0x840};   /* the table 0x9cc368 */

static int logging(void)
{
    static int on = -1;
    if (on < 0) { const char *v = getenv("RECOMP_FOCUS_LOG"); on = v ? atoi(v) : 0; }
    return on;
}

/* ---------- the shown Overview ---------- */

typedef struct {
    int on, x, y;          /* the dot and its point */
    int x1, y1, x2, y2;
    int ox, oy;            /* the outline (id 0x1e) centre */
    uint16_t pos, sec;
    char name[64];
    int player;            /* engine_fit_local row found */
    int perfect;
    char text[4000];
} Slot;

static struct {
    int on;                /* the Overview of a tactics screen is shown */
    uint32_t display;
    int l, t, r, b;        /* the playing area */
    int locked;
    int button;            /* our button: free place left of Last Match */
    int bx1, by1, bx2, by2;
    Slot s[11];
    unsigned seq;          /* counts the screens read */
    char names_key[11 * 64];
} T;

static uint32_t wid(uint32_t w) { return rd32(g_mem, w + 8) & 0xffff; }
static const char *wtext(uint32_t w) { return (const char *)g_mem + w + 0x80; }

static int line_of(uint16_t c)
{
    return (c & 1) ? 0 : (c & 2) ? 1 : (c & 4) ? 2 : (c & 8) ? 3 : (c & 0x10) ? 4 : (c & 0x20) ? 5 : (c & 0x40) ? 6 : -1;
}

/* The point of a code on the pitch, as the original draws it. */
static void point(uint16_t c, int centre, int *x, int *y)
{
    uint8_t keep[8];
    memcpy(keep, g_mem + SCRATCH, 8);
    Cpu saved = cpu;
    uint32_t a[8] = {c, (uint32_t)T.l, (uint32_t)T.t, (uint32_t)T.r, (uint32_t)T.b, SCRATCH, SCRATCH + 4, (uint32_t)centre};
    rt_callback(PITCH_POINT, 8, a);
    cpu = saved;
    *x = (int)rd32(g_mem, SCRATCH);
    *y = (int)rd32(g_mem, SCRATCH + 4);
    memcpy(g_mem + SCRATCH, keep, 8);
}

/* 0x5b2e80 without a match: another slot of the line of c has a centre code. */
static int centre_in_line(const uint16_t *pos, int except, uint16_t c)
{
    for (int s = 0; s < 11; s++)
        if (s != except && (pos[s] & c & 0x7f) && (pos[s] & 0x200)) return 1;
    return 0;
}

/* The code whose point is nearest (x, y), with either centre flag. */
static uint16_t code_at(int x, int y, int *dist)
{
    uint16_t best = 0;
    int bd = 1 << 30;
    for (int i = 0; i < 31; i++)
        for (int f = 0; f < 2; f++) {
            int px, py;
            point(codes[i], f, &px, &py);
            int d = (px - x) * (px - x) + (py - y) * (py - y);
            if (d < bd) bd = d, best = codes[i];
        }
    if (dist) *dist = bd;
    return best;
}

/* A player of the save as the game's own records in memory, for the game's attribute getter 0x5431e0 (it reads
 * the player data at staff +0x61, 0x5431ff) and instr_advice.c: the staff row and the player row copied into a
 * scratch place of the game's memory, kept there only during the call. */
extern uint8_t netsave_staff[16][110];
void instr_summary(uint32_t staff, uint16_t pos, char *out, size_t size);
#define FAKE (0xde1f64u + 1600u)          /* 70 bytes of player data, then 110 of staff */
static void advice(int k, uint16_t pos, char *out, size_t size)
{
    uint8_t keep[180];
    memcpy(keep, g_mem + FAKE, sizeof keep);
    memcpy(g_mem + FAKE, engine_fit_local[k], 70);
    memcpy(g_mem + FAKE + 70, netsave_staff[k], 110);
    wr32(g_mem, FAKE + 70 + 0x61, FAKE);
    instr_summary(FAKE + 70, pos, out, size);
    memcpy(g_mem + FAKE, keep, sizeof keep);
}

static void append(char *out, size_t size, const char *s)
{
    size_t n = strlen(out);
    if (n + 1 < size) snprintf(out + n, size - n, "%s", s);
}

static uint32_t shape_bit(uint16_t c)
{
    int side = (c & 0x80) ? 0 : (c & 0x100) ? 1 : (c & 0x200) ? 2 : (c & 0x400) ? 3 : (c & 0x800) ? 4 : 2;
    if (c & 1) return 1;
    if (c & 2) { static const uint32_t sw[5] = {0x2, 0x4, 0x8, 0x10, 0x400}; return sw[side]; }
    if (c & 4) return 0x40u << side;
    if (c & 8) return 0x800u << side;
    if (c & 0x10) return 0x10000u << side;
    if (c & 0x20) return 0x200000u << side;
    if (c & 0x40) return 0x4000000u << side;
    return 0;
}

static int lindex(uint16_t c)
{
    return (c & 1) ? 0 : (c & 4) ? 1 : (c & 8) ? 2 : (c & 0x12) ? 3 : (c & 0x20) ? 4 : (c & 0x40) ? 5 : 3;
}

/* What the engine charges the players for their places (tactic_assistant.c compute, positions only). */
static void marks(void)
{
    int clash[11] = {0}, wide_any = 0;
    uint32_t mask = 0;
    for (int s = 0; s < 11; s++) {
        if (!T.s[s].on) continue;
        uint32_t bit = shape_bit(T.s[s].pos);
        if (mask & bit) clash[s] = 1;
        mask += bit;
        uint16_t p = T.s[s].pos, q = T.s[s].sec;
        if (((p & 0x78) && (p & 0x880)) || ((q & 0x78) && (q & 0x880))) wide_any = 1;
    }
    for (int s = 0; s < 11; s++) {
        Slot *sl = &T.s[s];
        if (!sl->on) continue;
        char *t = sl->text, line[300];
        t[0] = 0;
        snprintf(line, sizeof line, "%s\n", sl->name[0] ? sl->name : "Sem jogador");
        append(t, sizeof sl->text, line);
        uint16_t a = sl->pos, b = sl->sec;
        uint16_t without = lindex(a) <= lindex(b) ? a : b, with = without == a ? b : a;
        snprintf(line, sizeof line, "Sem bola: %s\n", engine_position_name(without));
        append(t, sizeof sl->text, line);
        snprintf(line, sizeof line, "Com bola: %s\n", engine_position_name(with));
        append(t, sizeof sl->text, line);
        int problems = 0;
        if (sl->player >= 0) {
            char why[600];
            int f = engine_fit(ENGINE_FIT_LOCAL + (uint32_t)sl->player, sl->pos, sl->sec, 0, why, sizeof why);
            if (f < 0) { append(t, sizeof sl->text, why); problems++; }
            if (((sl->pos | sl->sec) & 4) && sl->sec != sl->pos) {
                int gap = lindex(sl->pos) - lindex(sl->sec);
                if (gap < 0) gap = -gap;
                append(t, sizeof sl->text, gap > 1 ? "Defensor que sobe 2+ linhas: Posicionamento x0,875\n"
                                                   : "Defensor que muda de linha: Posicionamento x0,95\n");
                problems++;
            }
        } else {
            append(t, sizeof sl->text, "Jogador n\xe3o achado no save deste PC\n");
            problems++;
        }
        if (clash[s]) {
            append(t, sizeof sl->text, "Mesma posi\xe7\xe3o de outra bolinha: o time perde b\xf4nus (-500)\n");
            problems++;
        }
        if (!wide_any && (sl->pos & 0x78)) {
            append(t, sizeof sl->text, "Time sem jogador aberto: -7,5% Sem Bola e Vis\xe3o\n");
            problems++;
        }
        if (!problems) append(t, sizeof sl->text, "Posi\xe7\xe3o perfeita: nenhuma penalidade do motor\n");
        sl->perfect = !problems;
        if (sl->player >= 0) {
            char inst[2400] = "";
            advice(sl->player, sl->pos, inst, sizeof inst);
            append(t, sizeof sl->text, inst);
        }
    }
}

void net_tactics_analyse(uint32_t d)
{
    int n = (int16_t)rd16(g_mem, d + W_COUNT);
    int was = T.on;
    T.on = 0;
    if (n <= 0 || n > 1200) return;
    int pitch = -1, tab2 = 0, tab3 = 0, lmx = 0, lmy1 = 0, lmy2 = 0, has_ours = 0;
    for (int i = 0; i < n; i++) {
        uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
        uint32_t id = wid(w);
        if (id == 0x1c) pitch = i;
        if (id == 0x15 && rd32(g_mem, w + 0x48) == 2) tab2 = 1;
        if (id == 0x15 && rd32(g_mem, w + 0x48) == 3) tab3 = 1;
        if (id == 0x61) has_ours = 1;          /* the Bosman Edition button, built by the host */
        if (id == 0x0e) {                        /* Last Match */
            lmx = 1;
            (void)lmy1, (void)lmy2;
        }
    }
    if (pitch < 0 || !tab2 || !tab3) {
        if (was) T.seq++;
        return;
    }
    uint32_t pw = d + W_BASE + (uint32_t)pitch * W_SIZE;
    T.l = (int)rd32(g_mem, pw + 0x10), T.t = (int)rd32(g_mem, pw + 0x14);
    T.r = (int)rd32(g_mem, pw + 0x18), T.b = (int)rd32(g_mem, pw + 0x1c);
    T.locked = (rd32(g_mem, pw + 0xc) & 0xffff) == 1;
    Slot old[11];
    memcpy(old, T.s, sizeof old);
    memset(T.s, 0, sizeof T.s);
    for (int s = 0; s < 11; s++) T.s[s].player = -1;
    /* dots and outlines */
    for (int i = 0; i < n; i++) {
        uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
        uint32_t id = wid(w);
        int s = (int)rd32(g_mem, w + 0x48);
        if ((id != 0x1d && id != 0x1e) || s < 0 || s > 10) continue;
        int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), x2 = (int)rd32(g_mem, w + 0x18);
        int y2 = (int)rd32(g_mem, w + 0x1c);
        Slot *sl = &T.s[s];
        if (id == 0x1d) {
            sl->on = 1, sl->x1 = x1, sl->y1 = y1, sl->x2 = x2, sl->y2 = y2;
            sl->x = (x1 + x2) / 2, sl->y = y1 + (y2 - y1) * 18 / 26;
        } else {
            sl->ox = (x1 + x2) / 2, sl->oy = (y1 + y2) / 2;
        }
    }
    int dots = 0;
    for (int s = 0; s < 11; s++) dots += T.s[s].on;
    if (dots < 10) return;
    /* primary codes, then the dashed lines give the secondary ones */
    for (int s = 0; s < 11; s++) {
        Slot *sl = &T.s[s];
        if (!sl->on) continue;
        sl->pos = sl->sec = code_at(sl->x, sl->y, NULL);
    }
    for (int i = 0; i < n; i++) {
        uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
        if ((rd32(g_mem, w + 0x38) & 0xffff) != 0x2400) continue;
        int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), x2 = (int)rd32(g_mem, w + 0x18);
        int y2 = (int)rd32(g_mem, w + 0x1c);
        for (int s = 0; s < 11; s++) {
            Slot *sl = &T.s[s];
            if (!sl->on) continue;
            int px, py;
            int ex = -1, ey = -1;
            for (int f = 0; f < 2 && ex < 0; f++) {
                point(sl->pos, f, &px, &py);
                if (abs(px - x1) <= 2 && abs(py - y1) <= 2) ex = x2, ey = y2;
                else if (abs(px - x2) <= 2 && abs(py - y2) <= 2) ex = x1, ey = y1;
            }
            if (ex >= 0) { sl->sec = code_at(ex, ey, NULL); break; }
        }
    }
    /* the players: list row s, name in column 4 next to the number box id 0x19 data s */
    for (int i = 0; i < n; i++) {
        uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
        if (wid(w) != 0x19) continue;
        int s = (int)rd32(g_mem, w + 0x48);
        if (s < 0 || s > 10) continue;
        int16_t area = (int16_t)rd16(g_mem, w + 0x7a);
        int32_t row = (int32_t)rd32(g_mem, w + 0x24);
        for (int j = 0; j < n; j++) {
            uint32_t v = d + W_BASE + (uint32_t)j * W_SIZE;
            if ((int16_t)rd16(g_mem, v + 0x7a) == area && (int32_t)rd32(g_mem, v + 0x24) == row &&
                rd32(g_mem, v + 0x20) == 4 && memchr(wtext(v), 0, 64)) {
                snprintf(T.s[s].name, sizeof T.s[s].name, "%s", wtext(v));
                break;
            }
        }
    }
    char key[sizeof T.names_key];
    key[0] = 0;
    for (int s = 0; s < 11; s++) { append(key, sizeof key, T.s[s].name); append(key, sizeof key, "|"); }
    static int found[11];
    if (strcmp(key, T.names_key)) {
        const char *names[11];
        for (int s = 0; s < 11; s++) names[s] = T.s[s].name;
        int got = netsave_players(names, 11, 0, found);
        snprintf(T.names_key, sizeof T.names_key, "%s", key);
        if (logging()) fprintf(stderr, "recomp: tactics: %d of 11 players found in a save\n", got);
    }
    for (int s = 0; s < 11; s++) T.s[s].player = found[s] ? s : -1;
    marks();
    /* our button: left of Last Match (0x89bf81), only where the host made no button */
    T.button = lmx && !has_ours && !T.locked;
    T.bx1 = 365, T.by1 = 80, T.bx2 = 525, T.by2 = 100;
    T.on = 1;
    T.display = d;
    T.seq++;
    if (logging() > 1)
        for (int s = 0; s < 11; s++)
            fprintf(stderr, "recomp: tactics: slot %d [%s] %s / %s%s\n", s, T.s[s].name, engine_position_name(T.s[s].pos),
                    engine_position_name(T.s[s].sec), T.s[s].perfect ? " perfect" : "");
}

/* ---------- Otimizar Tática: the plan ---------- */

static const uint16_t line_bits[6] = {0x2, 0x4, 0x8, 0x10, 0x20, 0x40};
static const uint16_t side_bits[5] = {0x80, 0x100, 0x200, 0x400, 0x800};
static int line6(uint16_t c) { for (int i = 0; i < 6; i++) if (c & line_bits[i]) return i; return -1; }
static int side5(uint16_t c) { for (int i = 0; i < 5; i++) if (c & side_bits[i]) return i; return 2; }
static uint16_t make_code(int line, int side)
{
    if (line < 0 || line > 5 || side < 0 || side > 4) return 0;
    if (line == 0 && side != 2) return 0;
    return (uint16_t)(line_bits[line] | side_bits[side]);
}

static int fit_of(int s, uint16_t p, uint16_t q)
{
    return T.s[s].player >= 0 ? engine_fit(ENGINE_FIT_LOCAL + (uint32_t)T.s[s].player, p, q, 0, NULL, 0) : 0;
}

/* The targets: first the best exchange of places among the eleven (each player takes one of the slots' own code
 * pairs; the assignment of the highest total fit, by trying swaps until none helps), then for each one the code pair
 * near his own that the engine likes best with no clash (fit_positions of tactic_assistant.c). */
static void plan(uint16_t *tp, uint16_t *ts)
{
    int who[11];                 /* the player (slot index of the row) that takes the code pair of slot k */
    for (int k = 0; k < 11; k++) who[k] = k;
    for (int round = 0; round < 20; round++) {
        int better = 0;
        for (int a = 0; a < 11; a++)
            for (int b = a + 1; b < 11; b++) {
                if (!T.s[a].on || !T.s[b].on) continue;
                int now = fit_of(who[a], T.s[a].pos, T.s[a].sec) + fit_of(who[b], T.s[b].pos, T.s[b].sec);
                int then = fit_of(who[b], T.s[a].pos, T.s[a].sec) + fit_of(who[a], T.s[b].pos, T.s[b].sec);
                if (then > now) { int x = who[a]; who[a] = who[b]; who[b] = x; better = 1; }
            }
        if (!better) break;
    }
    for (int k = 0; k < 11; k++) tp[who[k]] = T.s[k].pos, ts[who[k]] = T.s[k].sec;
    /* places near each one's own */
    uint32_t mask = 0;
    for (int s = 0; s < 11; s++) {
        if (!T.s[s].on || T.s[s].player < 0 || (tp[s] & 1)) { mask += shape_bit(tp[s]); continue; }
        uint16_t p0 = tp[s], q0 = ts[s];
        int l0 = line6(p0), k0 = side5(p0), run = line6(q0) - l0, best = -1000000;
        uint32_t others = 0;
        for (int t2 = 0; t2 < 11; t2++) if (t2 != s && T.s[t2].on) others += shape_bit(t2 < s ? tp[t2] : tp[t2]);
        (void)others;
        for (int dl = -1; dl <= 1; dl++)
            for (int k = 0; k < 5; k++) {
                uint16_t c = make_code(l0 + dl, k);
                if (!c || (line6(c) == 0 && l0 != 0)) continue;
                for (int keep_run = 0; keep_run < 3; keep_run++) {
                    uint16_t q = keep_run == 1 ? make_code(line6(c) + run, k)
                               : keep_run == 2 ? make_code(line6(c) + 1, k) : c;
                    if (!q || (keep_run == 1 && !run) || (keep_run == 2 && (line6(c) < 3 || line6(c) > 4))) continue;
                    if (keep_run == 2 && fit_of(s, c, q) < fit_of(s, c, c)) continue;
                    int fit = fit_of(s, c, q);
                    int score = fit * 100 - (dl < 0 ? -dl : dl) * 30 - (k > k0 ? k - k0 : k0 - k) * 10
                              + (keep_run ? 6 : 0) + (c == p0 && q == q0 ? 3 : 0);
                    /* no clash with the slots before (their new places) or after (their places so far) */
                    uint32_t m = 0;
                    for (int t2 = 0; t2 < 11; t2++) if (t2 != s && T.s[t2].on) m |= shape_bit(tp[t2]);
                    if (m & shape_bit(c)) score -= 100000;
                    if (((c | q) & 6) && q != c) score -= 60;
                    if (score > best) best = score, tp[s] = c, ts[s] = q;
                }
            }
        mask += shape_bit(tp[s]);
    }
    /* at least one wide player between DM and F */
    int wide_any = 0;
    for (int s = 0; s < 11; s++)
        if (T.s[s].on && ((tp[s] | ts[s]) & 0x78) && ((tp[s] & 0x880) || (ts[s] & 0x880))) wide_any = 1;
    if (!wide_any) {
        int bs = -1, bf = -1000;
        uint16_t bc = 0;
        for (int s = 0; s < 11; s++) {
            if (!T.s[s].on || T.s[s].player < 0 || !(tp[s] & 0x78)) continue;
            for (int k = 0; k < 5; k += 4) {
                uint16_t c = make_code(line6(tp[s]), k);
                uint32_t m = 0;
                for (int t2 = 0; t2 < 11; t2++) if (t2 != s && T.s[t2].on) m |= shape_bit(tp[t2]);
                if (!c || (m & shape_bit(c))) continue;
                int f = fit_of(s, c, c);
                if (f > bf) bf = f, bs = s, bc = c;
            }
        }
        if (bs >= 0 && bf >= -4) tp[bs] = ts[bs] = bc;
    }
}

/* ---------- Otimizar Tática: the drags ---------- */

static struct {
    int on;
    int step, steps;
    int phase;              /* 0 plan the next drag, 1 dragging, 2 waiting for the host's new screen */
    uint64_t at;
    unsigned seq_at_drop;
    int fx, fy, tx, ty, k;  /* the drag */
    int right;              /* the outline (id 0x1e, flag 0x100) drags with the right button */
    uint16_t tp[11], ts[11];
    int planned;
    char report[200];
    uint64_t report_until;
} M;

static void say(const char *text, int ms)
{
    snprintf(M.report, sizeof M.report, "%s", text);
    M.report_until = SDL_GetTicks64() + (uint64_t)ms;
    fprintf(stderr, "recomp: tactics: %s\n", text);
}

/* The next drop: a slot whose primary code is not its target (its dot onto the target's point), else a slot whose
 * secondary code is not its target (its outline onto the target's point). 0 when all are done. */
static int next_drag(void)
{
    uint16_t pos[11];
    for (int s = 0; s < 11; s++) pos[s] = T.s[s].pos;
    for (int s = 0; s < 11; s++) {
        Slot *sl = &T.s[s];
        if (!sl->on || sl->pos == M.tp[s]) continue;
        point(M.tp[s], centre_in_line(pos, s, M.tp[s]), &M.tx, &M.ty);
        M.fx = (sl->x1 + sl->x2) / 2, M.fy = (sl->y1 + sl->y2) / 2;
        M.ty += M.fy - sl->y;           /* the host measures from the centre of the dropped box */
        M.right = 0;
        if (logging()) {
            char a[48];
            snprintf(a, sizeof a, "%s", engine_position_name(sl->pos));
            fprintf(stderr, "recomp: tactics: drag slot %d %s -> %s\n", s, a, engine_position_name(M.tp[s]));
        }
        return 1;
    }
    for (int s = 0; s < 11; s++) {
        Slot *sl = &T.s[s];
        if (!sl->on || sl->sec == M.ts[s]) continue;
        point(M.ts[s], centre_in_line(pos, -1, M.ts[s]), &M.tx, &M.ty);
        /* the outline has the dot's box and takes the right button (widget flag 0x100, 0x560490) */
        M.fx = (sl->x1 + sl->x2) / 2, M.fy = (sl->y1 + sl->y2) / 2;
        M.ty += M.fy - sl->y;
        M.right = 1;
        if (logging()) {
            char a[48];
            snprintf(a, sizeof a, "%s", engine_position_name(sl->sec));
            fprintf(stderr, "recomp: tactics: drag run of slot %d %s -> %s\n", s, a, engine_position_name(M.ts[s]));
        }
        return 1;
    }
    return 0;
}

static void macro_poll(void)
{
    if (!M.on) return;
    uint64_t now = SDL_GetTicks64();
    if (!T.on) { M.on = 0; say("Otimizar T\xe1tica parou: a tela de t\xe1ticas saiu", 5000); return; }
    switch (M.phase) {
    case 0:
        if (now < M.at) return;
        if (M.step >= 40 || !next_drag()) {
            M.on = 0;
            int bad = 0;
            for (int s = 0; s < 11; s++) bad += T.s[s].on && !T.s[s].perfect;
            char t[200];
            snprintf(t, sizeof t, "Otimizado (%d mudan\xe7""a(s)). %s Clique Ok para gravar.", M.step,
                     bad ? "Alguns jogadores ainda t\xeam penalidade." : "Todos sem penalidade.");
            say(t, 9000);
            return;
        }
        M.step++;
        M.phase = 1, M.k = 0, M.at = now;
        win_macro_mouse(WM_MOUSEMOVE, M.fx, M.fy);
        win_macro_mouse(M.right ? WM_RBUTTONDOWN : WM_LBUTTONDOWN, M.fx, M.fy);
        return;
    case 1:
        if (now < M.at + 60) return;
        M.at = now;
        if (M.k < 6) {
            M.k++;
            win_macro_mouse(WM_MOUSEMOVE, M.fx + (M.tx - M.fx) * M.k / 6, M.fy + (M.ty - M.fy) * M.k / 6);
            return;
        }
        win_macro_mouse(M.right ? WM_RBUTTONUP : WM_LBUTTONUP, M.tx, M.ty);
        M.seq_at_drop = T.seq;
        M.phase = 2;
        return;
    case 2:
        /* the new screen, then a short pause; a host that sends nothing in 6 s ends the run */
        if (T.seq == M.seq_at_drop) {
            if (now > M.at + 6000) { M.on = 0; say("Otimizar T\xe1tica parou: o host n\xe3o respondeu", 6000); }
            return;
        }
        if (now < M.at + 250) return;
        M.phase = 0, M.at = now + 150;
        return;
    }
}

static int click_hook(uint32_t msg, int x, int y)
{
    static int pressed;
    if (msg == WM_LBUTTONUP && pressed) { pressed = 0; return 1; }
    if (msg != WM_LBUTTONDOWN || !T.on || !T.button || M.on) return 0;
    if (x < T.bx1 || x > T.bx2 || y < T.by1 || y > T.by2) return 0;
    pressed = 1;
    int found = 0;
    for (int s = 0; s < 11; s++) found += T.s[s].on && T.s[s].player >= 0;
    if (found < 11) { say("Otimizar T\xe1tica: nem todos os jogadores est\xe3o no save deste PC", 6000); return 1; }
    plan(M.tp, M.ts);
    if (logging())
        for (int s = 0; s < 11; s++)
        {
            char a[48], b[48], c[48];
            snprintf(a, sizeof a, "%s", engine_position_name(T.s[s].pos));
            snprintf(b, sizeof b, "%s", engine_position_name(T.s[s].sec));
            snprintf(c, sizeof c, "%s", engine_position_name(M.tp[s]));
            fprintf(stderr, "recomp: tactics: plan slot %d [%s] %s/%s -> %s/%s\n", s, T.s[s].name, a, b, c, engine_position_name(M.ts[s]));
        }
    M.on = 1, M.step = 0, M.phase = 0, M.at = SDL_GetTicks64();
    say("Otimizando...", 60000);
    return 1;
}

static void (*next_poll)(void);
static void poll(void)
{
    macro_poll();
    if (next_poll) next_poll();
}

__attribute__((constructor)) static void install(void)
{
    win_click_hook = click_hook;
}

/* ---------- drawing ---------- */

static SDL_Surface *layer;
static SDL_Texture *layer_tex;

static void put(int x, int y, uint32_t c)
{
    if (x < 0 || y < 0 || x >= layer->w || y >= layer->h) return;
    ((uint32_t *)((uint8_t *)layer->pixels + y * layer->pitch))[x] = c;
}

static void ring(int cx, int cy, float r, uint32_t c)
{
    for (int y = (int)(cy - r - 2); y <= (int)(cy + r + 2); y++)
        for (int x = (int)(cx - r - 2); x <= (int)(cx + r + 2); x++) {
            float dx = x + 0.5f - cx, dy = y + 0.5f - cy, dd = dx * dx + dy * dy;
            if (dd >= (r - 1.2f) * (r - 1.2f) && dd <= (r + 1.2f) * (r + 1.2f)) put(x, y, c);
        }
}

static void box(int x, int y, int w, int h, uint32_t fill, uint32_t edge)
{
    for (int j = 0; j < h; j++)
        for (int i = 0; i < w; i++) put(x + i, y + j, (i == 0 || j == 0 || i == w - 1 || j == h - 1) ? edge : fill);
}

static void tip(int ax, int ay, int ar, const char *text, int good)
{
    int sw = layer->w, sh = layer->h;
    char lines[40][200];
    int n = 0, w = 0;
    const char *p = text;
    while (*p && n < 40) {
        const char *e = strchr(p, '\n');
        size_t len = e ? (size_t)(e - p) : strlen(p);
        if (len > 199) len = 199;
        memcpy(lines[n], p, len);
        lines[n][len] = 0;
        int lw = p2_text_width(lines[n], 0);
        if (lw > w) w = lw;
        n++;
        p += len + (e ? 1 : 0);
    }
    int lh = p2_text_height(0) + 2, bw = w + 16, bh = n * lh + 10;
    int bx = ax + ar + 8, by = ay - bh / 2;
    if (bx + bw > sw - 4) bx = ax - ar - 8 - bw;
    if (bx < 4) bx = 4;
    if (by < 4) by = 4;
    if (by + bh > sh - 4) by = sh - 4 - bh;
    box(bx, by, bw, bh, 0xf0181c24u, good ? 0xffffc832u : 0xffd05050u);
    for (int k = 0; k < n; k++) {
        int r = 230, g = 230, b = 230;
        if (k == 0) r = 255, g = 220, b = 80;
        else if (strstr(lines[k], "perfeita") || !strcmp(lines[k], "Coloque:")) r = 120, g = 230, b = 120;
        else if (!strcmp(lines[k], "Evite:")) r = 255, g = 150, b = 140;
        else if (strstr(lines[k], "(-") || strstr(lines[k], "Mesma") || strstr(lines[k], "Defensor") ||
                 strstr(lines[k], "sem jogador") || strstr(lines[k], "achado"))
            r = 255, g = 150, b = 140;
        p2_text(layer, bx + 8, by + 5 + k * lh, lines[k], 0, r, g, b);
    }
}

int net_tactics_active(void) { return T.on || M.on || SDL_GetTicks64() < M.report_until; }

static int paint(void)
{
    int on = T.on, rep = SDL_GetTicks64() < M.report_until;
    if (!on && !rep) return 0;
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h;
    if (!layer || layer->w != sw || layer->h != sh) {
        if (layer) SDL_FreeSurface(layer);
        if (layer_tex) SDL_DestroyTexture(layer_tex);
        layer_tex = NULL;
        layer = SDL_CreateRGBSurfaceWithFormat(0, sw, sh, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!layer) return 0;
    }
    SDL_FillRect(layer, NULL, 0);
    int mx = (int)rd32(g_mem, MOUSE_X), my = (int)rd32(g_mem, MOUSE_Y);
    if (on) {
        for (int s = 0; s < 11; s++) {
            Slot *sl = &T.s[s];
            if (!sl->on || !sl->perfect) continue;
            int cx = (sl->x1 + sl->x2) / 2, cy = (sl->y1 + sl->y2) / 2, r = (sl->x2 - sl->x1) / 2 - 1;
            ring(cx, cy, (float)r + 3.0f, 0xffffc832u);
            ring(cx, cy, (float)r + 4.5f, 0xffb08010u);
        }
        if (T.button) {
            int hot = mx >= T.bx1 && mx <= T.bx2 && my >= T.by1 && my <= T.by2;
            box(T.bx1, T.by1, T.bx2 - T.bx1, T.by2 - T.by1, hot ? 0xff3a4a6au : 0xff7b7b7bu, 0xff202020u);
            const char *t = M.on ? "Otimizando..." : "Otimizar T\xe1tica";
            int tw = p2_text_width(t, 0);
            p2_text(layer, (T.bx1 + T.bx2 - tw) / 2, T.by1 + 2, t, 0, 255, 255, 255);
        }
        if (!M.on)
            for (int s = 0; s < 11; s++) {
                Slot *sl = &T.s[s];
                int cx = (sl->x1 + sl->x2) / 2, cy = (sl->y1 + sl->y2) / 2, r = (sl->x2 - sl->x1) / 2;
                if (!sl->on || (mx - cx) * (mx - cx) + (my - cy) * (my - cy) > (r + 3) * (r + 3)) continue;
                tip(cx, cy, r, sl->text, sl->perfect);
                break;
            }
    }
    if (rep && M.report[0]) {
        int w = p2_text_width(M.report, 0) + 20, h = p2_text_height(0) + 10;
        int bx = sw * 58 / 100 - w / 2, by = sh * 19 / 100;
        if (bx < 4) bx = 4;
        box(bx, by, w, h, 0xf0181c24u, 0xffffc832u);
        p2_text(layer, bx + 10, by + 5, M.report, 0, 255, 220, 80);
    }
    return 1;
}

void net_tactics_draw(SDL_Renderer *renderer)
{
    if (!paint()) return;
    if (layer_tex) SDL_DestroyTexture(layer_tex);
    layer_tex = SDL_CreateTextureFromSurface(renderer, layer);
    if (!layer_tex) return;
    SDL_SetTextureBlendMode(layer_tex, SDL_BLENDMODE_BLEND);
    SDL_RenderCopy(renderer, layer_tex, NULL, NULL);
}

void net_tactics_draw_surface(SDL_Surface *s)
{
    if (!s || !paint()) return;
    SDL_SetSurfaceBlendMode(layer, SDL_BLENDMODE_BLEND);
    SDL_BlitSurface(layer, NULL, s, NULL);
}

/* The poll hook (user32.c calls win_liga_poll at each input poll; the tools build has no league host). */
__attribute__((constructor)) static void install_poll(void)
{
    next_poll = win_liga_poll;
    win_liga_poll = poll;
}
