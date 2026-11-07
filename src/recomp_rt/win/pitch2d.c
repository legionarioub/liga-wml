/* 2D match view: a pitch with a dot for each player and the ball, drawn over the match screen.
 *
 * The original's match engine already plays on a grid. Each MATCH_PLAYER has a cell, and the engine keeps
 * the ball's cell, height and holder. This view only reads those values and draws them. It never writes
 * game memory and calls no function of the original, so a match result cannot depend on it.
 *
 * Addresses (3.9.68, read in the disassembly):
 *   engine           MATCH_DAY_ENTRY + 0x57: step_live_match 0x6b55c0 loads it into ebp (0x6b55f5) and
 *                    calls run_match_steps 0x6b98c0 with it as this (0x6b5731).
 *   players          engine + 0x4796 + side * 0x22d8, 20 records of 0x1be bytes per side
 *                    (count_players_on_pitch 0x6cbbb0, update_defensive_lines 0x6cd660).
 *   player + 0x00    squad number (MATCH_PLAYER::setup 0x6eaea0 stores its 4th argument there)
 *   player + 0x19    pitch slot: < 0 not on the pitch (0x6cbbd9)
 *   player + 0x27    side (0x6f4729)
 *   player + 0x102   cell column 0..8, player + 0x103 cell row 0..11 (move_to_grid_cell 0x6f46b0,
 *                    place_player_at_entry_cell 0x6cdd00 puts column 8 row 6)
 *   player + 0x19e   the engine (0x6eaec0)
 *   engine + 0x8ea7  ball column, + 0x8ea8 ball row, + 0x8ea9 ball height (0x700320..0x700340)
 *   engine + 0xf582  the player on the ball (MATCH_PLAYER::take_possession 0x6f0630 clears the old one and
 *                    stores the new one at 0x6f08d1)
 *   engine + 0x8ebc  per side: the table of position codes per slot; code 1 = goalkeeper (0x6cd685)
 * The goal ends are the rows 0..1 and 10..11 between columns 2 and 6 (get_ball_goal_end 0x6d58f0).
 *
 * The cells are coarse (9 x 12), so the view moves each dot smoothly towards its cell, and spreads the
 * players of one cell around its centre by their slot. Setting "match_2d = off" in settings.txt hides it,
 * and the key F2 shows or hides it during a match. */
#include "win.h"
#include "options.h"
#include "pitch2d_frame.h"

#include <SDL.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define SCREENS 0xb74450u
#define TOP_NODE (SCREENS + 0x7d4u + 0x0eu)
#define MATCH_BUILD 0x718e90u

#define E_PLAYERS 0x4796u
#define E_SIDE_SIZE 0x22d8u
#define E_HOLDER 0xf582u
#define E_BALL_COL 0x8ea7u
#define E_BALL_ROW 0x8ea8u
#define E_BALL_HEIGHT 0x8ea9u
#define E_POSCODES 0x8ebcu
#define P_SIZE 0x1beu
#define P_NUMBER 0x00u
#define P_SLOT 0x19u
#define P_SIDE 0x27u
#define P_COL 0x102u
#define P_ROW 0x103u
#define P_ENGINE 0x19eu
#define COLS 9
#define ROWS 12
#define PER_SIDE 20


static uint32_t engine;          /* the engine of the watched match, from the commentary step */
static int hidden = -1;          /* -1: not read from the settings yet */
static int in_client;            /* a joiner's network session runs (pitch2d_client, net_session.c) */

static void play_reset(void);
static char line_now[256];      /* the commentary line in the grey bar (pitch2d_set_line) */
static uint64_t last_tick;

/* The kit colours of both clubs, RGB565: shirt (the bar colour of the club heading) and number (its text).
 * The fixture is engine + 0x4792; its +0x1c is the home club and +0x20 the away club (MATCH_PLAYER::setup
 * 0x6eaee6..0x6eaefe reads them for the name of a player's club). CLUB_COLOURS 0x53b640 is the call of the
 * club screens' heading (views.c). */
#define E_FIXTURE 0x4792u
#define CLUB_COLOURS 0x53b640u
static int kit_ok;
static uint16_t kit_shirt[2], kit_text[2];

static int far565(uint16_t a, uint16_t b)
{
    int dr = (a >> 11) - (b >> 11), dg = ((a >> 5) & 63) / 2 - ((b >> 5) & 63) / 2, db = (a & 31) - (b & 31);
    return dr * dr + dg * dg + db * db > 60;
}

static void read_kits(void)
{
    static uint32_t scratch;
    kit_ok = 0;
    uint32_t fixture = rd32(g_mem, engine + E_FIXTURE);
    if (!fixture) return;
    if (!scratch) scratch = rt_alloc_zero(16);
    for (int side = 0; side < 2; side++) {
        uint32_t club = rd32(g_mem, fixture + 0x1c + side * 4u);
        if (!club) return;
        for (int kit = 1; kit <= 2; kit++) {
            wr32(g_mem, scratch, 0);
            wr32(g_mem, scratch + 4, 0);
            uint32_t a[4] = {club, (uint32_t)kit, scratch, scratch + 4};
            Cpu saved = cpu;
            rt_callback(CLUB_COLOURS, 4, a);
            cpu = saved;
            kit_text[side] = (uint16_t)rd16(g_mem, scratch);
            kit_shirt[side] = (uint16_t)rd16(g_mem, scratch + 4);
            if (side == 0 || far565(kit_shirt[0], kit_shirt[1])) break;   /* the away kit when the shirts clash */
        }
    }
    if (!far565(kit_shirt[0], kit_text[0]) || !far565(kit_shirt[1], kit_text[1])) {
        /* a number that does not show on its shirt: white or black, whichever stands out */
        for (int side = 0; side < 2; side++)
            if (!far565(kit_shirt[side], kit_text[side]))
                kit_text[side] = ((kit_shirt[side] >> 11) + ((kit_shirt[side] >> 6) & 31) > 34) ? 0x0000 : 0xffff;
    }
    kit_ok = 1;
}

/* The shirt numbers: SQUAD_MANAGER::get_squad_number 0x85a760 (person, club), the call of the tactics screen
 * (0x8aa200). It does not read this. The staff of a match player is player + 0x69 (0x6eaece). The numbers are
 * read here, in the commentary step of the game, never while drawing. A player with no number shows his slot + 1. */
#define P_STAFF 0x69u
#define SQUAD_NUMBER 0x85a760u
static uint32_t shirt_staff[2][PER_SIDE];
static int shirt[2][PER_SIDE];
static char shirt_name[2][PER_SIDE][16];

static void read_numbers(void)
{
    uint32_t fixture = rd32(g_mem, engine + E_FIXTURE);
    for (int side = 0; side < 2; side++) {
        uint32_t club = fixture ? rd32(g_mem, fixture + 0x1c + side * 4u) : 0;
        for (int i = 0; i < PER_SIDE; i++) {
            uint32_t p = engine + E_PLAYERS + side * E_SIDE_SIZE + i * P_SIZE;
            uint32_t staff = rd32(g_mem, p + P_STAFF);
            if (staff == shirt_staff[side][i]) continue;
            shirt_staff[side][i] = staff;
            shirt[side][i] = 0;
            shirt_name[side][i][0] = 0;
            if (staff) {   /* the common name, else the second name (staff +0xc, +0x8), as best XI shows it */
                uint32_t common = rd32(g_mem, staff + 0xc), second = rd32(g_mem, staff + 0x8);
                uint32_t at = common && common < 0x7fff0000u && g_mem[common] ? common : second;
                if (at && at < 0x7fff0000u) snprintf(shirt_name[side][i], 16, "%.15s", (const char *)(g_mem + at));
            }
            if (!staff || !club) continue;
            uint32_t a[2] = {staff, club};
            Cpu saved = cpu;
            int n = (int8_t)rt_callback(SQUAD_NUMBER, 2, a);
            cpu = saved;
            shirt[side][i] = n > 0 ? n : 0;
        }
    }
}

void pitch2d_set_engine(uint32_t e)
{
    if (e != engine) {
        engine = e;
        play_reset();
        memset(shirt_staff, 0, sizeof shirt_staff);
        if (getenv("RECOMP_PITCH2D_LOG")) fprintf(stderr, "recomp: pitch2d engine %08x\n", e);
        if (engine && rd32(g_mem, engine + E_PLAYERS + P_ENGINE) == engine) read_kits();
        else kit_ok = 0;
    }
    if (engine && rd32(g_mem, engine + E_PLAYERS + P_ENGINE) == engine) read_numbers();
}

/* The view shows only on the Match Overview tab: the match screen build 0x718e90 counts its builds, and the
 * overview panel 0x71c270 notes the build that drew it. Another tab is another build without the panel. */
static unsigned builds, overview_build;
void o_00718e90(void);
void o_0071c270(void);
RT_WRAP(0071c270, overview_panel) { overview_build = builds; o_0071c270(); }

/* The commentary goes to the grey bar at the bottom, as on the other tabs of the match screen. On the Match
 * Overview tab the panel 0x71c270 makes the commentary box in its middle (0x71c844, rect 140, y, 750, y + 70 in
 * 800 x 600) and keeps its widget in node slot 8 (0x71c881); every line goes to the widget of slot 8 (match screen
 * input 0x71a2d4, show_event_text at 0x71a5c3). The view gives that widget the rect of the grey bar (the venue
 * label, the wide widget at the bottom) and hides the venue label under the pitch. Only rects of the shown
 * screen change: the game's data and the line texts stay as they are. A joiner's screen gets the same move after
 * each packet of the host (pitch2d_after_packet). */
#define WIDGETS_AT 0xba95eu
#define WIDGET_BYTES 0x18cu
#define WIDGET_COUNT 0x12e9a0u
#define DISPLAYS 0xb74c4cu
#define PLAYER_SLOT 0xb77c7au
#define NODE_SLOT 0x7ff010u

static void view_box(int *x, int *y, int *w, int *h);

static int relocate(uint32_t d, int comm)
{
    if (!d) return 0;
    int n = (int16_t)rd16(g_mem, d + WIDGET_COUNT);
    if (comm < 0 || comm >= n) return 0;
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h, bar = -1;
    if ((int)rd32(g_mem, d + WIDGETS_AT + (uint32_t)comm * WIDGET_BYTES + 0x14) > sh * 88 / 100) return 1;   /* moved */
    for (int i = 0; i < n; i++) {
        uint32_t w = d + WIDGETS_AT + (uint32_t)i * WIDGET_BYTES;
        int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), x2 = (int)rd32(g_mem, w + 0x18);
        if (i != comm && y1 > sh * 88 / 100 && x2 - x1 > sw / 2) { bar = i; break; }
    }
    if (bar < 0) return 0;
    uint32_t wc = d + WIDGETS_AT + (uint32_t)comm * WIDGET_BYTES, wb = d + WIDGETS_AT + (uint32_t)bar * WIDGET_BYTES;
    for (uint32_t k = 0; k < 16; k += 4) wr32(g_mem, wc + 0x10 + k, rd32(g_mem, wb + 0x10 + k));
    int bx, by, bw, bh;
    view_box(&bx, &by, &bw, &bh);              /* the venue label: a dot under the middle of the pitch */
    wr32(g_mem, wb + 0x10, (uint32_t)(bx + bw / 2));
    wr32(g_mem, wb + 0x14, (uint32_t)(by + bh / 2));
    wr32(g_mem, wb + 0x18, (uint32_t)(bx + bw / 2 + 1));
    wr32(g_mem, wb + 0x1c, (uint32_t)(by + bh / 2 + 1));
    return 1;
}

void pitch2d_net_screen_built(void);
int pitch2d_net_join_tick(void);
int pitch2d_net_active(void);

RT_WRAP(00718e90, match_build)
{
    builds++;
    o_00718e90();
    if (!rt_unwinding) pitch2d_net_screen_built();     /* a host: the frames for a Bosman joiner (pitch2d_net.c) */
    if (rt_unwinding || hidden > 0 || !options_bool(OPT_MATCH_2D) || overview_build != builds) return;
    Cpu saved = cpu;
    uint32_t a[1] = {8};
    cpu.ecx = SCREENS;
    int comm = (int16_t)rt_callback(NODE_SLOT, 1, a);
    cpu = saved;
    uint32_t d = rd32(g_mem, DISPLAYS + (uint32_t)(int32_t)(int16_t)rd16(g_mem, PLAYER_SLOT) * 0x300u);
    relocate(d, comm);
}

/* A joiner: after each packet of the host, the same move for the commentary widget that the commentary mode
 * found (pitch2d_ghost.c). Returns 1 when the commentary is in the grey bar. */
int pitch2d_ghost_line_widget(void);
extern uint32_t keys_display;
static int ghost_native;
void pitch2d_after_packet(void)
{
    if (!in_client || hidden > 0) return;
    int comm = pitch2d_ghost_line_widget();
    if (comm >= 0) ghost_native = relocate(keys_display, comm);
}
int pitch2d_ghost_native(void) { return ghost_native; }

void pitch2d_toggle(void)
{
    if (hidden < 0) hidden = 0;
    hidden = !hidden;
}

static int match_on_top(void)
{
    uint32_t n = rd32(g_mem, TOP_NODE);
    return n && rd32(g_mem, n) == MATCH_BUILD;
}

/* The engine is still the one of a live match: the first player's back pointer names it. */
static int engine_ok(void)
{
    if (!engine || engine < 0x1000u) return 0;
    return rd32(g_mem, engine + E_PLAYERS + P_ENGINE) == engine;
}


static int mode;                 /* what the last check found: 0 nothing, 1 the engine, 2 the commentary */
static int ghost_forced = -1;    /* RECOMP_PITCH2D_GHOST=1: the commentary mode in a game of one's own, for tests */

uint32_t win_primary_pixels(void);
int pitch2d_ghost_tick(void);
int pitch2d_ghost_visible(void);


static int ghost_allowed(void)
{
    if (ghost_forced < 0) { const char *v = getenv("RECOMP_PITCH2D_GHOST"); ghost_forced = v && *v == '1'; }
    return in_client || ghost_forced;
}

int pitch2d_active(void)
{
    if (hidden < 0) {
        hidden = !options_bool(OPT_MATCH_2D);
    }
    mode = 0;
    if (hidden) return 0;
    if (!ghost_forced && match_on_top() && engine_ok() && builds && overview_build == builds) mode = 1;
    else if (ghost_allowed() && pitch2d_ghost_visible()) mode = 2;
    return mode != 0;
}

int pitch2d_on_match(void) { return (match_on_top() && engine_ok()) || (ghost_allowed() && pitch2d_ghost_visible()); }

/* Called around ScreenManager::run_network_client 0x7fdc00, the whole session of a joiner (net_session.c). */
void pitch2d_client(int on) { in_client = on; }

/* ---- the picture: a software surface, then onto the window or a dump ---- */

static SDL_Surface *canvas;
static SDL_Texture *canvas_tex;
static SDL_Renderer *canvas_owner;

static void fill(int x, int y, int w, int h, uint32_t c)
{
    SDL_Rect r = {x, y, w, h};
    SDL_FillRect(canvas, &r, c);
}

static uint32_t argb(int a, int r, int g, int b) { return (uint32_t)a << 24 | (uint32_t)r << 16 | (uint32_t)g << 8 | (uint32_t)b; }

static void put(int x, int y, uint32_t c)
{
    if (x < 0 || y < 0 || x >= canvas->w || y >= canvas->h) return;
    ((uint32_t *)((uint8_t *)canvas->pixels + y * canvas->pitch))[x] = c;
}

static void hline(int x1, int x2, int y, uint32_t c) { for (int x = x1; x <= x2; x++) put(x, y, c); }
static void vline(int x, int y1, int y2, uint32_t c) { for (int y = y1; y <= y2; y++) put(x, y, c); }

static void rect_outline(int x1, int y1, int x2, int y2, uint32_t c)
{
    hline(x1, x2, y1, c); hline(x1, x2, y2, c); vline(x1, y1, y2, c); vline(x2, y1, y2, c);
}

static void circle(float cx, float cy, float r, uint32_t c)
{
    int n = (int)(r * 7) + 16;
    for (int i = 0; i < n; i++) {
        double a = 2 * M_PI * i / n;
        put((int)lround(cx + r * cos(a)), (int)lround(cy + r * sin(a)), c);
    }
}

/* A filled disc with a soft edge and a dark rim. */
static void disc(float cx, float cy, float r, int cr, int cg, int cb)
{
    for (int y = (int)floorf(cy - r - 2); y <= (int)ceilf(cy + r + 2); y++)
        for (int x = (int)floorf(cx - r - 2); x <= (int)ceilf(cx + r + 2); x++) {
            float d = sqrtf((x + 0.5f - cx) * (x + 0.5f - cx) + (y + 0.5f - cy) * (y + 0.5f - cy));
            if (d > r + 1.2f) continue;
            if (d > r - 0.6f) put(x, y, argb(255, 20, 20, 20));
            else put(x, y, argb(255, cr, cg, cb));
        }
}

/* A player: a ball-like disc lit from the top left, with an anti-aliased dark rim, as the 2D pitch of CM 03/04. */
static void blend(int x, int y, int r, int g, int b, float a)
{
    if (a <= 0 || x < 0 || y < 0 || x >= canvas->w || y >= canvas->h) return;
    if (a > 1) a = 1;
    uint32_t *d = (uint32_t *)((uint8_t *)canvas->pixels + y * canvas->pitch) + x;
    int r0 = (*d >> 16) & 255, g0 = (*d >> 8) & 255, b0 = *d & 255;
    *d = argb(255, (int)(r0 + (r - r0) * a), (int)(g0 + (g - g0) * a), (int)(b0 + (b - b0) * a));
}

static int clamp255(float v) { return v < 0 ? 0 : v > 255 ? 255 : (int)v; }

static void shaded_disc(float cx, float cy, float r, int cr, int cg, int cb, int rim)
{
    /* the shadow on the grass */
    for (int y = (int)floorf(cy - r); y <= (int)ceilf(cy + r + 3); y++)
        for (int x = (int)floorf(cx - r); x <= (int)ceilf(cx + r + 3); x++) {
            float dx = x + 0.5f - (cx + 1.6f), dy = y + 0.5f - (cy + 2.0f), d = sqrtf(dx * dx + dy * dy);
            if (d < r) blend(x, y, 0, 25, 0, 0.35f * (1 - d / r) + 0.1f);
        }
    for (int y = (int)floorf(cy - r - 1); y <= (int)ceilf(cy + r + 1); y++)
        for (int x = (int)floorf(cx - r - 1); x <= (int)ceilf(cx + r + 1); x++) {
            float dx = x + 0.5f - cx, dy = y + 0.5f - cy, d = sqrtf(dx * dx + dy * dy);
            if (d > r + 0.5f) continue;
            float cover = r + 0.5f - d;                       /* anti-aliased edge */
            if (cover > 1) cover = 1;
            float edge = d - (r - 1.3f);                      /* the rim */
            /* light from the top left: brighter there, darker at the bottom right */
            float l = 1.0f + 0.45f * (-(dx + dy) / (r * 1.41f)) - 0.25f * (d / r) * (d / r);
            float hl = (dx + r * 0.38f) * (dx + r * 0.38f) + (dy + r * 0.38f) * (dy + r * 0.38f);
            float spec = hl < r * r * 0.09f ? 0.35f * (1 - hl / (r * r * 0.09f)) : 0;
            int R = clamp255(cr * l + 255 * spec), G = clamp255(cg * l + 255 * spec), B = clamp255(cb * l + 255 * spec);
            if (edge > 0 && rim) { float k = edge / 1.3f; if (k > 1) k = 1; R = (int)(R * (1 - k) + 15 * k); G = (int)(G * (1 - k) + 15 * k); B = (int)(B * (1 - k) + 15 * k); }
            blend(x, y, R, G, B, cover);
        }
}

/* A small name label: yellow text with a dark shadow, as CM 03/04 shows the players on the ball. */
static void label(float x, float y, const char *name, int r, int g, int b);

/* Digits 3 x 5 for the squad numbers. */
static const uint16_t digit[10] = {0x7b6f, 0x2c97, 0x73e7, 0x73cf, 0x5bc9, 0x79cf, 0x79ef, 0x7249, 0x7bef, 0x7bcf};

static void number(int cx, int cy, int n, uint32_t c)
{
    char s[4];
    snprintf(s, sizeof s, "%d", n % 100);
    int len = (int)strlen(s), w = len * 4 - 1, x0 = cx - w / 2, y0 = cy - 2;
    for (int k = 0; k < len; k++) {
        uint16_t bits = digit[s[k] - '0'];
        for (int r = 0; r < 5; r++)
            for (int q = 0; q < 3; q++)
                if (bits >> (14 - (r * 3 + q)) & 1) put(x0 + k * 4 + q, y0 + r, c);
    }
}

/* The box of the view: the pitch alone, in the upper middle of the Match Overview panel (1280 x 800: centre
 * x 712, y 176..536), with the screen's own background around it. The date, the competition, the scorers, the
 * possession bar and the referee row stay in view; the commentary box of the panel moves to the grey bar
 * (relocate). 800 x 600: the same box scaled. */
static void view_box(int *x, int *y, int *w, int *h)
{
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h;
    *y = 176 * sh / 800;
    *h = 536 * sh / 800 - *y;
    *w = (*h - 12) * 105 / 68 + 12;
    *x = 712 * sw / 1280 - *w / 2;
}

/* The grey bar at the bottom of the match screen (the venue, 1280 x 800: x 161..1263, y 742..786). */
static void bar_box(int *x, int *y, int *w, int *h)
{
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h;
    *x = 163 * sw / 1280;
    *y = 743 * sh / 800;
    *w = 1262 * sw / 1280 - *x;
    *h = 785 * sh / 800 - *y;
}

/* ---- text: DejaVu Sans Bold glyphs (pitch2d_font.h), cp1252 ---- */
#include "pitch2d_font.h"

static int text_width(const char *t, int big)
{
    const uint32_t (*meta)[3] = big ? font17_meta : font13_meta;
    int w = 0;
    for (const unsigned char *p = (const unsigned char *)t; *p; p++)
        if (*p >= 0x20) w += (int)meta[*p - 0x20][2];
    return w;
}

static void draw_text(SDL_Surface *s, int x, int y, const char *t, int big, int cr, int cg, int cb)
{
    const uint32_t (*meta)[3] = big ? font17_meta : font13_meta;
    const uint8_t *px = big ? font17_px : font13_px;
    int h = big ? font17_h : font13_h;
    for (const unsigned char *p = (const unsigned char *)t; *p; p++) {
        if (*p < 0x20) continue;
        const uint32_t *m = meta[*p - 0x20];
        for (int gy = 0; gy < h; gy++)
            for (int gx = 0; gx < (int)m[1]; gx++) {
                int a = px[m[0] + (uint32_t)(gy * (int)m[1] + gx)];
                int X = x + gx - 1, Y = y + gy;
                if (!a || X < 0 || Y < 0 || X >= s->w || Y >= s->h) continue;
                uint32_t *d = (uint32_t *)((uint8_t *)s->pixels + Y * s->pitch) + X;
                int r0 = (*d >> 16) & 255, g0 = (*d >> 8) & 255, b0 = *d & 255;
                *d = 0xff000000u | (uint32_t)((r0 * (255 - a) + cr * a) / 255) << 16
                     | (uint32_t)((g0 * (255 - a) + cg * a) / 255) << 8 | (uint32_t)((b0 * (255 - a) + cb * a) / 255);
            }
        x += (int)m[2];
    }
}

static void label(float x, float y, const char *name, int r, int g, int b)
{
    if (!name || !*name) return;
    int w = text_width(name, 0), X = (int)x, Y = (int)y - font13_h / 2;
    if (X + w > canvas->w - 2) X = canvas->w - 2 - w;
    if (X < 2) X = 2;
    if (Y < 1) Y = 1;
    if (Y + font13_h > canvas->h - 1) Y = canvas->h - 1 - font13_h;
    for (int oy = -1; oy <= 1; oy++)
        for (int ox = -1; ox <= 1; ox++)
            if (ox || oy) draw_text(canvas, X + ox, Y + oy + 1, name, 0, 10, 20, 10);
    draw_text(canvas, X, Y, name, 0, r, g, b);
}

/* The commentary line, shown in the grey bar while the view shows: the match screen's own commentary box is
 * under the view. Real mode: commentary.c gives each line that the game shows (show_event_text 0x6d7b00).
 * Commentary mode: the line read from the host's screen (pitch2d_ghost.c). */
static int line_side = -1;         /* 0 home, 1 away, -1 unknown: a small kit marker before the text */

void pitch2d_set_line(const char *text, int side)
{
    snprintf(line_now, sizeof line_now, "%s", text);
    line_side = side;
}

static SDL_Surface *bar;
static SDL_Texture *bar_tex;
static SDL_Renderer *bar_owner;

static uint32_t sample(int x, int y);

static void paint_bar(void)
{
    int x, y, w, h;
    bar_box(&x, &y, &w, &h);
    if (!bar || bar->w != w || bar->h != h) {
        if (bar) SDL_FreeSurface(bar);
        if (bar_tex) SDL_DestroyTexture(bar_tex);
        bar_tex = NULL;
        bar = SDL_CreateRGBSurfaceWithFormat(0, w, h, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!bar) return;
    }
    uint16_t c = (uint16_t)sample(x + 2, y + 2);             /* the bar's own grey */
    SDL_FillRect(bar, NULL, argb(255, (c >> 11) * 255 / 31, ((c >> 5) & 63) * 255 / 63, (c & 31) * 255 / 31));
    int big = rt_screen_h >= 800, tw = text_width(line_now, big), th = big ? font17_h : font13_h;
    if (tw > w - 20) big = 0, tw = text_width(line_now, 0), th = font13_h;
    int tx = (w - tw) / 2, ty = (h - th) / 2;
    draw_text(bar, tx + 1, ty + 1, line_now, big, 40, 40, 40);
    draw_text(bar, tx, ty, line_now, big, 245, 245, 245);
}

/* Pixel centre of a cell. Rows run along the length of the pitch (left to right), columns across it. */
static void cell_xy(float col, float row, int px, int py, int pw, int ph, float *ox, float *oy)
{
    *ox = px + (row + 0.5f) * pw / ROWS;
    *oy = py + (col + 0.5f) * ph / COLS;
}

static uint32_t sample(int x, int y)
{
    uint32_t px = win_primary_pixels();
    if (!px || x < 0 || y < 0 || x >= (int)rt_screen_w || y >= (int)rt_screen_h) return 0;
    return rd16(g_mem, px + ((uint32_t)y * rt_screen_w + (uint32_t)x) * 2);
}

/* ---- the frames and their play ----
 *
 * Frames come in bursts: the engine runs a few ticks, then a commentary line holds the match for its delay.
 * The view plays the frames in order, each over a short time, faster when many wait, so the dots always move
 * and the picture of the line plays while the line shows. */
#define QN 256
static P2Frame queue[QN];
static int q_head, q_count;
static P2Frame from, to;
static float prog = 1.0f;          /* 0..1 from `from` to `to` */
static int have_frame;
static uint64_t flash_until;       /* a goal: "GOL" over the pitch until then */
static int flash_side;

static int same_frame(const P2Frame *a, const P2Frame *b)
{
    return !memcmp(a->col, b->col, sizeof a->col) && !memcmp(a->row, b->row, sizeof a->row) && a->hs == b->hs
           && a->hi == b->hi && a->bcol == b->bcol && a->brow == b->brow && a->bh == b->bh && a->ev == b->ev;
}

static unsigned release_tick;      /* frames up to this tick may play: their commentary line has shown */
static unsigned now_tick;          /* the ticks of frames made from lines (the commentary mode) */
static float line_ms = 1400.0f;    /* the time between two lines, on average */
static uint64_t last_line;

/* The ring places of the players who share a cell: the grid is coarse, so a cell often holds three or four. */
static void spread(P2Frame *f)
{
    for (int s = 0; s < 2; s++)
        for (int i = 0; i < 11; i++) {
            if (!f->on[s][i]) continue;
            int n = 0, k = 0;
            for (int s2 = 0; s2 < 2; s2++)
                for (int j = 0; j < 11; j++) {
                    if (!f->on[s2][j] || (int)f->col[s2][j] != (int)f->col[s][i] || (int)f->row[s2][j] != (int)f->row[s][i])
                        continue;
                    if (s2 * 11 + j < s * 11 + i) k++;
                    n++;
                }
            if (n < 2) continue;
            float a = 6.2832f * (float)k / (float)n + 0.6f, rad = n == 2 ? 0.26f : 0.34f;
            f->col[s][i] += sinf(a) * rad;
            f->row[s][i] += cosf(a) * rad;
        }
}

static void push_frame(const P2Frame *in, unsigned tick)
{
    P2Frame fr = *in;
    fr.tick = tick;
    spread(&fr);
    const P2Frame *last = q_count ? &queue[(q_head + q_count - 1) % QN] : have_frame ? &to : NULL;
    if (last && same_frame(last, &fr)) return;
    if (!have_frame) { from = to = fr; prog = 1.0f; have_frame = 1; return; }
    if (q_count == QN) { q_head = (q_head + 1) % QN; q_count--; }
    queue[(q_head + q_count) % QN] = fr;
    q_count++;
}

/* Frames of the engine (here or on a Bosman host): they wait for their commentary line. */
void pitch2d_push(const P2Frame *f, unsigned tick) { push_frame(f, tick); }

/* Frames made from a line (the commentary mode): they play at once. */
void pitch2d_push_now(const P2Frame *f)
{
    now_tick++;
    release_tick = now_tick + 0x40000000u;
    push_frame(f, now_tick);
}

/* A line shows: the frames up to the tick that made its event may play, over most of the time to the next line. */
void pitch2d_release(unsigned tick)
{
    uint64_t now = SDL_GetTicks64();
    if (last_line) {
        float d = (float)(now - last_line);
        if (d > 150 && d < 5000) line_ms = line_ms * 0.75f + d * 0.25f;
    }
    last_line = now;
    if ((int)(tick - release_tick) > 0 || release_tick > 0x40000000u) release_tick = tick;
}

void pitch2d_line_shown(void) { }

void pitch2d_event(int ev, int side)
{
    if (ev == P2_EV_GOAL) { flash_until = SDL_GetTicks64() + 2600; flash_side = side; }
}

static void play_reset(void)
{
    q_head = q_count = 0;
    release_tick = 0;
    last_line = 0;
    have_frame = 0;
    prog = 1.0f;
    flash_until = 0;
}

/* Advance the play by dt milliseconds. A frame starts when a line allows it (or after a quiet while, or
 * when many wait), and runs over most of the time between two lines. */
static int released(const P2Frame *f, uint64_t now)
{
    if ((int)(f->tick - release_tick) <= 0) return 1;
    return last_line && now - last_line > 3000;       /* no line for a while: the play goes on */
}

static void play_advance(float ms)
{
    uint64_t now = SDL_GetTicks64();
    while (ms > 0) {
        if (prog >= 1.0f) {
            if (!q_count || !released(&queue[q_head], now)) return;
            from = to;
            to = queue[q_head];
            q_head = (q_head + 1) % QN;
            q_count--;
            prog = 0;
        }
        int ready = 1;
        for (int k = 0; k < q_count && ready < 12; k++)
            if (released(&queue[(q_head + k) % QN], now)) ready++;
        float step = line_ms * 0.85f / (float)ready;
        if (step > 900) step = 900;
        if (step < 110) step = 110;
        if (to.ev == P2_EV_SHOT || to.ev == P2_EV_GOAL) step *= 1.3f;
        float need = (1.0f - prog) * step;
        if (ms >= need) { ms -= need; prog = 1.0f; }
        else { prog += ms / step; ms = 0; }
    }
}

static float smooth(float f) { return f * f * (3 - 2 * f); }

/* A player's place: the frame's cell, spread by slot inside the cell, with a small sway so no one stands
 * frozen. */
static void player_at(const P2Frame *f, int s, int i, float t, float *col, float *row)
{
    float sway = (f->hs == s && f->hi == i) ? 0.03f : 0.10f;
    *col = f->col[s][i] + sinf(t * 0.0013f + i * 1.7f + s * 2.3f) * sway;
    *row = f->row[s][i] + sinf(t * 0.0011f + i * 2.9f + s * 0.7f) * sway;
}

static void kit_colour(int side, int keeper, int *cr, int *cg, int *cb, uint32_t *text)
{
    *text = argb(255, 255, 255, 255);
    if (keeper) { *cr = side ? 40 : 250; *cg = 200; *cb = side ? 90 : 20; *text = argb(255, 0, 0, 0); return; }
    if (kit_ok) {
        uint16_t c = kit_shirt[side], t = kit_text[side];
        *cr = (c >> 11) * 255 / 31; *cg = ((c >> 5) & 63) * 255 / 63; *cb = (c & 31) * 255 / 31;
        *text = argb(255, (t >> 11) * 255 / 31, ((t >> 5) & 63) * 255 / 63, (t & 31) * 255 / 31);
        return;
    }
    /* The commentary mode and a joiner: the colours of the two heading bars of the match screen. */
    uint16_t c = (uint16_t)sample((int)rt_screen_w * (side ? 85 : 47) / 100, (int)rt_screen_h * 10 / 100);
    if (c) {
        *cr = (c >> 11) * 255 / 31; *cg = ((c >> 5) & 63) * 255 / 63; *cb = (c & 31) * 255 / 31;
        if (abs(*cr - *cg) < 30 && abs(*cg - *cb) < 30 && *cr > 60 && *cr < 200 && side) { *cr = 30; *cg = 90; *cb = 220; }
    } else if (side == 0) { *cr = 220; *cg = 40; *cb = 40; }
    else { *cr = 30; *cg = 90; *cb = 220; }
    *text = (*cr * 3 + *cg * 6 + *cb) / 10 > 140 ? argb(255, 0, 0, 0) : argb(255, 255, 255, 255);
}

static void paint_play(int px, int py, int pw, int ph, float r)
{
    if (!have_frame) return;
    float t = (float)(SDL_GetTicks64() % 10000000u);
    float f = smooth(prog);
    float pos_x[2][11], pos_y[2][11], fx[2][11], fy[2][11], tx[2][11], ty[2][11];
    for (int s = 0; s < 2; s++)
        for (int i = 0; i < 11; i++) {
            float c0, r0, c1, r1;
            player_at(&from, s, i, t, &c0, &r0);
            player_at(&to, s, i, t, &c1, &r1);
            if (!from.on[s][i]) { c0 = c1; r0 = r1; }
            cell_xy(c0, r0, px, py, pw, ph, &fx[s][i], &fy[s][i]);
            cell_xy(c1, r1, px, py, pw, ph, &tx[s][i], &ty[s][i]);
            pos_x[s][i] = fx[s][i] + (tx[s][i] - fx[s][i]) * f;
            pos_y[s][i] = fy[s][i] + (ty[s][i] - fy[s][i]) * f;
        }
    /* The ball: from where it was to where it goes. A holder keeps it at his feet; a new holder gets it as a
     * pass (the ball runs ahead of the players and arcs when it goes far); no holder: a shot, a clearance or a
     * loose ball to its cell. */
    float b0x, b0y, b1x, b1y;
    int fh = from.hs >= 0 && from.hi >= 0 && from.on[from.hs][from.hi];
    int th = to.hs >= 0 && to.hi >= 0 && to.on[to.hs][to.hi];
    float foot = r * 0.95f;
    if (fh) { b0x = fx[from.hs][from.hi] + foot; b0y = fy[from.hs][from.hi] + foot * 0.6f; }
    else cell_xy(from.bcol, from.brow, px, py, pw, ph, &b0x, &b0y);
    if (th) { b1x = tx[to.hs][to.hi] + foot; b1y = ty[to.hs][to.hi] + foot * 0.6f; }
    else cell_xy(to.bcol, to.brow, px, py, pw, ph, &b1x, &b1y);
    if (to.ev == P2_EV_GOAL || (!th && (to.ev == P2_EV_SHOT || to.ev == P2_EV_MISS))) {
        /* Into the goal: past the line between the posts. */
        int right = to.brow > 5.5f;
        float gx = right ? px + pw + 2.0f : px - 2.0f, gy = py + ph * (0.5f + (to.bcol - 4.0f) * 0.035f);
        if (to.ev == P2_EV_MISS) gy = py + ph * (to.bcol < 4 ? 0.38f : 0.62f);
        b1x = gx; b1y = gy;
    }
    int passing = (fh || th) && !(fh && th && from.hs == to.hs && from.hi == to.hi);
    float bf = passing ? smooth(prog < 0.85f ? prog / 0.85f : 1.0f) : f;
    float bx = b0x + (b1x - b0x) * bf, by = b0y + (b1y - b0y) * bf;
    float dist = sqrtf((b1x - b0x) * (b1x - b0x) + (b1y - b0y) * (b1y - b0y));
    float lift = to.bh > 0 ? to.bh * 1.5f : 0;
    if (passing && dist > pw / 6.0f) lift += 4.0f * bf * (1 - bf) * dist * 0.18f;
    /* The holder runs onto the ball when he is the new holder. */
    if (th && passing) {
        float k = bf;
        pos_x[to.hs][to.hi] = tx[to.hs][to.hi] - (1 - k) * (tx[to.hs][to.hi] - fx[to.hs][to.hi]);
        pos_y[to.hs][to.hi] = ty[to.hs][to.hi] - (1 - k) * (ty[to.hs][to.hi] - fy[to.hs][to.hi]);
    }
    int hold_s = bf > 0.6f ? to.hs : from.hs, hold_i = bf > 0.6f ? to.hi : from.hi;
    for (int s = 0; s < 2; s++)
        for (int i = 0; i < 11; i++) {
            if (!to.on[s][i]) continue;
            int cr, cg, cb;
            uint32_t text;
            kit_colour(s, i == 0, &cr, &cg, &cb, &text);
            shaded_disc(pos_x[s][i], pos_y[s][i], r, cr, cg, cb, 1);
            number((int)lroundf(pos_x[s][i]), (int)lroundf(pos_y[s][i]), to.num[s][i] ? to.num[s][i] : i + 1, text);
        }
    /* The names of the players in the move: the one on the ball, and in a pass the one it goes to. */
    if (hold_s >= 0 && hold_i >= 0 && to.on[hold_s][hold_i])
        label(pos_x[hold_s][hold_i] + r + 3, pos_y[hold_s][hold_i] - r, to.name[hold_s][hold_i], 255, 236, 60);
    if (passing && fh && th && bf < 0.6f)
        label(pos_x[to.hs][to.hi] + r + 3, pos_y[to.hs][to.hi] - r, to.name[to.hs][to.hi], 230, 230, 230);
    float br = r * 0.5f + lift * 0.10f;
    disc(bx + 1.8f, by + 2.0f, r * 0.45f, 30, 70, 30);               /* shadow on the grass */
    shaded_disc(bx, by - lift, br, 250, 250, 250, 1);
    if (SDL_GetTicks64() < flash_until) {
        const char *gol = "GOL!";
        int big = 1, w = text_width(gol, big);
        int cx = px + pw / 2 - w / 2, cy = py + ph / 2 - font17_h;
        int cr, cg, cb;
        uint32_t tc;
        kit_colour(flash_side, 0, &cr, &cg, &cb, &tc);
        fill(cx - 12, cy - 6, w + 24, font17_h + 12, argb(255, 20, 20, 20));
        draw_text(canvas, cx, cy, gol, big, 255, 230, 60);
    }
}

/* ---- the real mode: a frame from the engine after each tick ---- */
static void engine_frame(P2Frame *fr)
{
    memset(fr, 0, sizeof *fr);
    fr->hs = fr->hi = -1;
    uint32_t holder = rd32(g_mem, engine + E_HOLDER);
    for (int side = 0; side < 2; side++)
        for (int i = 0; i < PER_SIDE; i++) {
            uint32_t p = engine + E_PLAYERS + side * E_SIDE_SIZE + i * P_SIZE;
            int slot = (int8_t)g_mem[p + P_SLOT];
            if (slot < 0 || slot > 10) continue;
            int col = (int8_t)g_mem[p + P_COL], row = (int8_t)g_mem[p + P_ROW];
            if (col < 0 || col >= COLS || row < 0 || row >= ROWS) continue;
            fr->on[side][slot] = 1;
            fr->col[side][slot] = (float)col;
            fr->row[side][slot] = (float)row;
            fr->num[side][slot] = (unsigned char)(shirt[side][i] > 0 && shirt[side][i] < 100 ? shirt[side][i] : 0);
            memcpy(fr->name[side][slot], shirt_name[side][i], 16);
            if (p == holder) { fr->hs = (signed char)side; fr->hi = (signed char)slot; }
        }
    int bc = (int8_t)g_mem[engine + E_BALL_COL], br = (int8_t)g_mem[engine + E_BALL_ROW];
    int bh = (int8_t)g_mem[engine + E_BALL_HEIGHT];
    fr->bcol = (float)(bc < 0 ? 0 : bc >= COLS ? COLS - 1 : bc);
    fr->brow = (float)(br < 0 ? 0 : br >= ROWS ? ROWS - 1 : br);
    fr->bh = (float)(bh > 0 ? bh : 0);
}

void pitch2d_net_host_frame(const P2Frame *f, unsigned tick);   /* pitch2d_net.c: to Bosman joiners */

/* The engine's ticks of the watched match, and the tick of each event in the commentary queue: Match_Events
 * keeps twelve events of 14 bytes at +0x30 (get_next_event 0x6d78b0 reads +0xc as the index, 0x6d78ce..0x6d78fa).
 * add_event 0x6d6f70 (thiscall (event, engine, ...), ret 0x1c) puts an event in during a tick; the commentary
 * step later takes it with get_next_event and shows it. Frames up to the event's tick play when it shows. */
static unsigned engine_ticks;
static uint32_t events_obj;
static uint8_t events_shadow[12 * 14];
static unsigned events_tick[12];
unsigned pitch2d_released_engine_tick;

void o_006d6f70(void);
void o_006d78b0(void);
RT_WRAP(006d6f70, match_add_event)
{
    uint32_t self = cpu.ecx, eng = rt_arg(1);
    o_006d6f70();
    if (rt_unwinding || !self || eng != engine || !engine) return;
    if (self != events_obj) { events_obj = self; memset(events_shadow, 0, sizeof events_shadow); }
    for (int i = 0; i < 12; i++) {
        uint8_t *slot = g_mem + self + 0x30u + (uint32_t)i * 14u;
        if (memcmp(slot, events_shadow + i * 14, 14)) {
            memcpy(events_shadow + i * 14, slot, 14);
            events_tick[i] = engine_ticks + 1;           /* the frame of this tick is pushed after it */
        }
    }
}

RT_WRAP(006d78b0, match_next_event)
{
    uint32_t self = cpu.ecx;
    o_006d78b0();
    if (rt_unwinding || !cpu.eax || self != events_obj) return;
    uint32_t off = cpu.eax - self - 0x30u;
    if (off >= 12 * 14 || off % 14) return;
    unsigned tick = events_tick[off / 14];
    pitch2d_released_engine_tick = tick;
    int pitch2d_nettest(void);
    if (!pitch2d_nettest()) pitch2d_release(tick);
}

void o_006b98c0(void);
/* run_match_steps, thiscall (engine, step count): the watched match runs one tick per call from the commentary
 * step (0x6b5731). The frame after it is what the view plays. */
RT_WRAP(006b98c0, run_match_steps)
{
    uint32_t self = cpu.ecx;
    o_006b98c0();
    if (rt_unwinding || !self || self != engine || !engine_ok()) return;
    P2Frame fr;
    engine_frame(&fr);
    if (getenv("RECOMP_PITCH2D_TRACE"))
        fprintf(stderr, "recomp: pitch2d tick %llu ball %.0f %.0f h %.0f holder %d %d\n",
                (unsigned long long)SDL_GetTicks64(), fr.bcol, fr.brow, fr.bh, fr.hs, fr.hi);
    int pitch2d_nettest(void);
    engine_ticks++;
    if (!pitch2d_nettest()) pitch2d_push(&fr, engine_ticks);
    pitch2d_net_host_frame(&fr, engine_ticks);
}

static void paint(void)
{
    int bx, by, bw, bh;
    view_box(&bx, &by, &bw, &bh);
    if (!canvas || canvas->w != bw || canvas->h != bh) {
        if (canvas) SDL_FreeSurface(canvas);
        if (canvas_tex) SDL_DestroyTexture(canvas_tex);
        canvas_tex = NULL;
        canvas = SDL_CreateRGBSurfaceWithFormat(0, bw, bh, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!canvas) return;
    }
    /* The pitch, 105 x 68: mown grass in stripes with a fine texture, drawn once per size. */
    int px = 6, py = 6, pw = bw - 12, ph = bh - 12;
    static SDL_Surface *grass;
    if (!grass || grass->w != bw || grass->h != bh) {
        if (grass) SDL_FreeSurface(grass);
        grass = SDL_CreateRGBSurfaceWithFormat(0, bw, bh, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!grass) return;
        SDL_Surface *keep = canvas;
        canvas = grass;
        unsigned seed = 2166136261u;
        for (int y = 0; y < bh; y++)
            for (int x = 0; x < bw; x++) {
                seed = seed * 1103515245u + 12345u;
                float n = (float)((seed >> 16) & 255) / 255.0f - 0.5f;
                int stripe = x >= px ? ((x - px) * 14 / (pw > 0 ? pw : 1)) & 1 : 0;
                float vign = 1.0f - 0.10f * (((float)y / bh - 0.5f) * ((float)y / bh - 0.5f) * 4);
                float base_r = stripe ? 58 : 66, base_g = stripe ? 128 : 142, base_b = stripe ? 44 : 50;
                put(x, y, argb(255, clamp255((base_r + n * 14) * vign), clamp255((base_g + n * 18) * vign),
                               clamp255((base_b + n * 10) * vign)));
            }
        uint32_t line = argb(255, 238, 242, 236);
        rect_outline(px, py, px + pw - 1, py + ph - 1, line);
        rect_outline(px + 1, py + 1, px + pw - 2, py + ph - 2, argb(255, 200, 215, 200));
        vline(px + pw / 2, py, py + ph - 1, line);
        circle(px + pw / 2.0f, py + ph / 2.0f, ph * 0.135f, line);
        disc(px + pw / 2.0f, py + ph / 2.0f, 1.2f, 238, 242, 236);
        int boxd = pw * 16 / 105, boxh = ph * 40 / 68, gd = pw * 55 / 1050, gh = ph * 18 / 68, goal = ph * 7 / 68;
        rect_outline(px, py + (ph - boxh) / 2, px + boxd, py + (ph + boxh) / 2, line);
        rect_outline(px + pw - 1 - boxd, py + (ph - boxh) / 2, px + pw - 1, py + (ph + boxh) / 2, line);
        rect_outline(px, py + (ph - gh) / 2, px + gd, py + (ph + gh) / 2, line);
        rect_outline(px + pw - 1 - gd, py + (ph - gh) / 2, px + pw - 1, py + (ph + gh) / 2, line);
        disc(px + pw * 11 / 105.0f, py + ph / 2.0f, 1.2f, 238, 242, 236);
        disc(px + pw - pw * 11 / 105.0f, py + ph / 2.0f, 1.2f, 238, 242, 236);
        fill(px - 5, py + (ph - goal) / 2, 5, goal, argb(255, 225, 225, 225));
        fill(px + pw, py + (ph - goal) / 2, 5, goal, argb(255, 225, 225, 225));
        rect_outline(0, 0, bw - 1, bh - 1, argb(255, 20, 40, 22));
        canvas = keep;
    }
    SDL_BlitSurface(grass, NULL, canvas, NULL);

    uint64_t now = SDL_GetTicks64();
    float ms = last_tick ? (float)(now - last_tick) : 16.0f;
    last_tick = now;
    if (ms > 250) ms = 250;
    play_advance(ms);
    paint_play(px, py, pw, ph, ph / 50.0f + 2.5f);
}

void pitch2d_draw(SDL_Renderer *renderer)
{
    if (!pitch2d_active()) { last_tick = 0; return; }
    paint();
    if (!canvas) return;
    if (canvas_owner != renderer || !canvas_tex) {
        if (canvas_tex) SDL_DestroyTexture(canvas_tex);
        canvas_tex = SDL_CreateTexture(renderer, SDL_PIXELFORMAT_ARGB8888, SDL_TEXTUREACCESS_STREAMING, canvas->w, canvas->h);
        canvas_owner = renderer;
        if (!canvas_tex) return;
        SDL_SetTextureBlendMode(canvas_tex, SDL_BLENDMODE_BLEND);
    }
    SDL_UpdateTexture(canvas_tex, NULL, canvas->pixels, canvas->pitch);
    int x, y, w, h;
    view_box(&x, &y, &w, &h);
    SDL_Rect dst = {x, y, w, h};
    SDL_RenderCopy(renderer, canvas_tex, NULL, &dst);
    if (!line_now[0] || mode != 2 || ghost_native) return;
    paint_bar();
    if (!bar) return;
    if (bar_owner != renderer || !bar_tex) {
        if (bar_tex) SDL_DestroyTexture(bar_tex);
        bar_tex = SDL_CreateTexture(renderer, SDL_PIXELFORMAT_ARGB8888, SDL_TEXTUREACCESS_STREAMING, bar->w, bar->h);
        bar_owner = renderer;
        if (!bar_tex) return;
    }
    SDL_UpdateTexture(bar_tex, NULL, bar->pixels, bar->pitch);
    bar_box(&x, &y, &w, &h);
    SDL_Rect bdst = {x, y, w, h};
    SDL_RenderCopy(renderer, bar_tex, NULL, &bdst);
}

void pitch2d_draw_surface(SDL_Surface *s)
{
    if (!s || !pitch2d_active()) return;
    paint();
    if (!canvas) return;
    int x, y, w, h;
    view_box(&x, &y, &w, &h);
    SDL_Rect dst = {x, y, w, h};
    SDL_BlitSurface(canvas, NULL, s, &dst);
    if (line_now[0] && mode == 2 && !ghost_native) {
        paint_bar();
        bar_box(&x, &y, &w, &h);
        SDL_Rect bdst = {x, y, w, h};
        if (bar) SDL_BlitSurface(bar, NULL, s, &bdst);
    }
    if (mode == 1 && getenv("RECOMP_PITCH2D_LOG")) {
        fprintf(stderr, "recomp: pitch2d ball %d %d h %d holder %08x\n", (int8_t)g_mem[engine + E_BALL_COL],
                (int8_t)g_mem[engine + E_BALL_ROW], (int8_t)g_mem[engine + E_BALL_HEIGHT], rd32(g_mem, engine + E_HOLDER));
        for (int side = 0; side < 2; side++)
            for (int i = 0; i < PER_SIDE; i++) {
                uint32_t p = engine + E_PLAYERS + side * E_SIDE_SIZE + i * P_SIZE;
                int slot = (int8_t)g_mem[p + P_SLOT];
                if (slot < 0) continue;
                fprintf(stderr, "recomp: pitch2d side %d #%d slot %d cell %d %d\n", side, g_mem[p + P_NUMBER], slot,
                        (int8_t)g_mem[p + P_COL], (int8_t)g_mem[p + P_ROW]);
            }
    }
}

/* Test helpers, only with the environment: RECOMP_DUMP_ON_SCREEN=<build address>:<file> saves the screen
 * once when that screen is first on top; RECOMP_PITCH2D_DUMPS=<folder> saves the screen every 2 s while the
 * 2D view shows (at most 60 files). */
void pitch2d_test_tick(void)
{
    static int init, shots, once_done;
    static const char *once, *folder;
    static uint64_t last;
    if (!init) { init = 1; once = getenv("RECOMP_DUMP_ON_SCREEN"); folder = getenv("RECOMP_PITCH2D_DUMPS"); }
    static uint64_t last_ghost;
    if (ghost_allowed() && SDL_GetTicks64() - last_ghost >= 40) {
        last_ghost = SDL_GetTicks64();
        if (in_client) pitch2d_net_join_tick();
        pitch2d_ghost_tick();
    }
    {
        int pitch2d_nettest(void);
        static uint64_t last_net;
        if (pitch2d_nettest() && SDL_GetTicks64() - last_net >= 40) { last_net = SDL_GetTicks64(); pitch2d_net_join_tick(); }
    }
    if (once && !once_done) {
        uint32_t want = (uint32_t)strtoul(once, NULL, 16);
        const char *path = strchr(once, ':');
        uint32_t n = rd32(g_mem, TOP_NODE);
        if (path && n && rd32(g_mem, n) == want) { once_done = 1; win_dump_screen(path + 1); }
    }
    if (folder && shots < 60 && pitch2d_active()) {
        uint64_t now = SDL_GetTicks64();
        if (now - last >= 2000) {
            last = now;
            char p[1024];
            snprintf(p, sizeof p, "%s/pitch%02d.bmp", folder, shots++);
            win_dump_screen(p);
        }
    }
}

/* The view's text for other overlays (tactic_assistant.c). */
void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b) { draw_text(s, x, y, t, big, r, g, b); }
int p2_text_width(const char *t, int big) { return text_width(t, big); }
int p2_text_height(int big) { return big ? font17_h : font13_h; }
