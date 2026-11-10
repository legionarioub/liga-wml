/* Tactics screen assistant (setting tactic_assistant, on by default): a gold ring round each position dot
 * whose player has no penalty in the match engine, and, with the mouse over a dot, a box that says what the
 * engine takes off and why. It only reads game memory and draws over the window.
 *
 * The screen (docs/research/2026-11-07-tactic-assistant-hooks.md, A): the top node [0xb74450 + 0x7e2] has the
 * build 0x899ea0 as its first field; the screen object is node + 0x14: +0 club, +8 team index, +0xe44 the
 * tactic block the screen shows and edits (inline). The dots are widgets of the shown Display (keys_display). Each dot is a widget with id 0x1d at +0x08, the formation slot
 * at +0x48 and its rect at +0x10..+0x1c in screen pixels. The players: the stored team
 * [[0xde1d08] + 0x601] + club id * 0x91, a staff id at +2 + 4 * slot (-1 none); staff [0xae23bc] + id * 0x6e.
 *
 * What the engine counts (docs/research/2026-11-07-tactic-engine-rules.md):
 * - the fit of calc_ratings 0x6eecb0 for the slot's codes +0x12d and +0x14e (engine_fit.c);
 * - a clash in recalc_side_score 0x6bbb60: a slot whose shape bit (0x5b5a60) is already in the side's mask
 *   takes 500 off the side modifier, and the mask grows by an add (two DC carry into DCR);
 * - Positioning x0.875 (x0.95) for a D whose other code is more than one line (one line) away (0x6ed6b3);
 * - no wide DM, M, AM or F in either code of any slot: every DM..F loses 7.5 % Off The Ball and Vision
 *   (0x5b8960, 0x6ed296, 0x6eda66). */
#include "win.h"
#include "options.h"
#include "engine_fit.h"

#include <SDL.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b);
int p2_text_width(const char *t, int big);
int p2_text_height(int big);

#define TOP_NODE (0xb74450u + 0x7e2u)
#define TACTICS_BUILD 0x899ea0u
#define DISPLAYS 0xb74c4cu
#define PLAYER_SLOT 0xb77c7au
#define W_FIRST 0xba95eu
#define W_SIZE 0x18cu
#define W_COUNT 0x12e9a0u
#define MOUSE_X 0xb67a20u
#define MOUSE_Y 0xb67a14u
#define TEAMS 0xde1d08u
#define STAFF 0xae23bcu

typedef struct {
    int on;                    /* a dot of this slot is shown */
    int x, y, r;               /* its centre and radius in screen pixels */
    int perfect;
    char text[2000];            /* the box: the player and what is missing */
} Slot;

static Slot slots[11];
static uint32_t cached_staff[11];      /* the players of the slots, for the instructions dialog */
int instr_advice(uint32_t staff, uint16_t pos, int hi, uint32_t v, char *out, size_t size);
void instr_warnings(uint32_t staff, uint16_t pos, uint32_t lo, uint32_t hi, char *out, size_t size);
static char opt_report[300];         /* the last optimiser result, shown for a while */
static uint64_t opt_report_until;
static int shown;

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

static int line_index(uint16_t c)
{
    return (c & 1) ? 0 : (c & 4) ? 1 : (c & 8) ? 2 : (c & 0x12) ? 3 : (c & 0x20) ? 4 : (c & 0x40) ? 5 : 3;
}

static void append(char *out, size_t size, const char *s)
{
    size_t n = strlen(out);
    if (n + 1 < size) snprintf(out + n, size - n, "%s", s);
}

/* The top node of the current player (ScreenManager 0x7ff010: [S + [S + 0x382a] * 0x300 + 0x7e2]); its first
 * field is the build, node slot k is [node + 0x14 + 8k]: slot 0 is the Tactics_Screen (0x89a03b). */
static int on_tactics(uint32_t *obj)
{
    uint32_t node = rd32(g_mem, TOP_NODE);       /* the shown screen's node (player 0, as pitch2d.c) */
    if (!node || rd32(g_mem, node) != TACTICS_BUILD) return 0;
    *obj = rd32(g_mem, node + 0x14u);
    return *obj != 0;
}

/* The players of the slots on the shown tactics screen: the list's number boxes (id 0x19, data = row = slot
 * outside a match) and name widgets (id 0x7d7, data = the staff record) on the same line. */
static void read_slot_staff(uint32_t out[11])
{
    memset(out, 0, 11 * sizeof *out);
    uint32_t d = keys_display;
    int n = d ? (int16_t)rd16(g_mem, d + W_COUNT) : 0;
    for (int i = 0; i < n && i < 1200; i++) {
        uint32_t w = d + W_FIRST + (uint32_t)i * W_SIZE;
        if ((rd32(g_mem, w + 0x08) & 0xffff) != 0x19) continue;
        int row = (int)rd32(g_mem, w + 0x48), y = (int)rd32(g_mem, w + 0x14);
        if (row < 0 || row > 10) continue;
        for (int j = i + 1; j < n && j < i + 8; j++) {
            uint32_t v = d + W_FIRST + (uint32_t)j * W_SIZE;
            if ((rd32(g_mem, v + 0x08) & 0xffff) == 0x7d7 && abs((int)rd32(g_mem, v + 0x14) - y) <= 3) {
                out[row] = rd32(g_mem, v + 0x48);
                break;
            }
        }
    }
}

static void compute(uint32_t obj)
{
    memset(slots, 0, sizeof slots);
    shown = 0;
    uint32_t block = obj + 0xe44u, club = rd32(g_mem, obj);     /* the working copy, inline */
    if (!block || !club) return;
    uint16_t pos[11], sec[11];
    for (int s = 0; s < 11; s++) {
        pos[s] = rd16(g_mem, block + 0x12du + 2u * (uint32_t)s);
        sec[s] = rd16(g_mem, block + 0x14eu + 2u * (uint32_t)s);
    }
    /* the clashes, as recalc_side_score adds the shape bits in slot order */
    int clash[11] = {0};
    uint32_t mask = 0;
    for (int s = 0; s < 11; s++) {
        uint32_t bit = shape_bit(pos[s]);
        if (mask & bit) clash[s] = 1;
        mask += bit;
    }
    int wide_any = 0;
    for (int s = 0; s < 11; s++)
        for (int k = 0; k < 2; k++) {
            uint16_t c = k ? sec[s] : pos[s];
            if ((c & 0x78) && (c & 0x880)) wide_any = 1;
        }
    uint32_t d = keys_display;     /* the Display of the last input poll: the shown screen */
    int n = d ? (int16_t)rd16(g_mem, d + W_COUNT) : 0;
    uint32_t slot_staff[11];
    read_slot_staff(slot_staff);
    memcpy(cached_staff, slot_staff, sizeof cached_staff);
    {
        static int logged16;
        for (int i = 0; getenv("RECOMP_TACTIC_LOG") && !logged16 && i < n && i < 1200; i++) {
            uint32_t w = d + W_FIRST + (uint32_t)i * W_SIZE;
            if ((rd32(g_mem, w + 0x08) & 0xffff) == 0x16)
                fprintf(stderr, "recomp: tactic id16 data %x rect %d %d %d %d [%.20s]\n", rd32(g_mem, w + 0x48),
                        (int)rd32(g_mem, w + 0x10), (int)rd32(g_mem, w + 0x14), (int)rd32(g_mem, w + 0x18),
                        (int)rd32(g_mem, w + 0x1c), (const char *)g_mem + w + 0x80);
        }
        logged16 = 1;
    }
    for (int i = 0; i < n && i < 1200; i++) {
        uint32_t w = d + W_FIRST + (uint32_t)i * W_SIZE;
        if ((rd32(g_mem, w + 0x08) & 0xffff) != 0x1d) continue;
        int s = (int)rd32(g_mem, w + 0x48);
        if (s < 0 || s > 10) continue;
        int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), x2 = (int)rd32(g_mem, w + 0x18);
        int y2 = (int)rd32(g_mem, w + 0x1c);
        Slot *sl = &slots[s];
        sl->on = 1;
        sl->x = (x1 + x2) / 2;
        sl->y = (y1 + y2) / 2;
        sl->r = ((x2 - x1) < (y2 - y1) ? (x2 - x1) : (y2 - y1)) / 2 - 1;
        shown = 1;
        uint32_t staff = slot_staff[s];
        uint32_t pd = staff ? rd32(g_mem, staff + 0x61) : 0;
        char name[64] = "";
        if (staff) {
            uint32_t common = rd32(g_mem, staff + 0xc), second = rd32(g_mem, staff + 0x8);
            uint32_t at = common && g_mem[common] ? common : second;
            if (at) snprintf(name, sizeof name, "%s", win_str(at));
        }
        char *t = sl->text;
        t[0] = 0;
        char line[200];
        snprintf(line, sizeof line, "%s\n", name[0] ? name : "Sem jogador");
        append(t, sizeof sl->text, line);
        {   /* the two phases: the game gives the less advanced code to Without Ball (0x5b2ba0) */
            uint16_t a = pos[s], b = sec[s] ? sec[s] : pos[s];
            uint16_t without = line_index(a) <= line_index(b) ? a : b, with = without == a ? b : a;
            snprintf(line, sizeof line, "Sem bola: %s\n", engine_position_name(without));
            append(t, sizeof sl->text, line);
            snprintf(line, sizeof line, "Com bola: %s\n", engine_position_name(with));
            append(t, sizeof sl->text, line);
        }
        int problems = 0;
        if (pd) {
            int free_role = (rd32(g_mem, block + 0x188bu + 8u * (uint32_t)s) & 0x200000u) != 0;
            char why[600];
            int f = engine_fit(pd, pos[s], sec[s], free_role, why, sizeof why);
            if (f < 0) { append(t, sizeof sl->text, why); problems++; }
            if (((pos[s] | sec[s]) & 4) && sec[s] && sec[s] != pos[s]) {
                int gap = line_index(pos[s]) - line_index(sec[s]);
                if (gap < 0) gap = -gap;
                append(t, sizeof sl->text, gap > 1 ? "Defensor que sobe 2+ linhas: Posicionamento x0,875\n"
                                                   : "Defensor que muda de linha: Posicionamento x0,95\n");
                problems++;
            }
        } else {
            problems++;
        }
        if (clash[s]) {
            append(t, sizeof sl->text, "Mesma posi\xe7\xe3o de outra bolinha: o time perde b\xf4nus (-500)\n");
            problems++;
        }
        if (!wide_any && (pos[s] & 0x78)) {
            append(t, sizeof sl->text, "Time sem jogador aberto: -7,5% Sem Bola e Vis\xe3o\n");
            problems++;
        }
        if (pd) {
            char warn[1200] = "";
            instr_warnings(staff, pos[s], rd32(g_mem, block + 0x188bu + 8u * (uint32_t)s),
                           rd32(g_mem, block + 0x188fu + 8u * (uint32_t)s), warn, sizeof warn);
            if (warn[0]) { append(t, sizeof sl->text, warn); problems++; }
        }
        if (!problems) append(t, sizeof sl->text, "Perfeito: nenhuma penalidade do motor\n");
        sl->perfect = !problems;
    }
}

static int active(uint32_t *obj)
{
    return options_bool(OPT_TACTIC_ASSISTANT) && on_tactics(obj);
}

#define DIALOG_BUILD 0x8a5330u
/* The player instructions dialog (build 0x8a5330; node slot 0 = the Tactics_Screen, slot 1 = the row, which is
 * the formation slot outside a match; options are cell buttons id 4, data = the low-word option, and id 7, data
 * = the high-word option, 0x8a68c0). */
static int on_dialog(uint32_t *obj, int *slot)
{
    uint32_t node = rd32(g_mem, TOP_NODE);
    if (!options_bool(OPT_TACTIC_ASSISTANT) || !node || rd32(g_mem, node) != DIALOG_BUILD) return 0;
    *obj = rd32(g_mem, node + 0x14u);
    *slot = (int)rd32(g_mem, node + 0x1cu);
    return *obj && *slot >= 0 && *slot <= 10;
}

#ifdef RECOMP_TOOLS   /* the tools build draws its own marks from the shown screen (net_tactics.c) */
int net_tactics_active(void);
void net_tactics_draw(SDL_Renderer *renderer);
void net_tactics_draw_surface(SDL_Surface *s);
#endif
int tactic_assistant_active(void)
{
#ifdef RECOMP_TOOLS
    return net_tactics_active();
#endif
    uint32_t obj;
    int slot;
    return active(&obj) || on_dialog(&obj, &slot);
}

/* ---- drawing: one ARGB surface the size of the screen ---- */
static SDL_Surface *layer;
static SDL_Texture *layer_tex;
static SDL_Renderer *layer_owner;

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
        for (int i = 0; i < w; i++)
            put(x + i, y + j, (i == 0 || j == 0 || i == w - 1 || j == h - 1) ? edge : fill);
}

/* A box of text lines next to a point (ax, ay) with a radius ar to keep clear. */
static void tip(int ax, int ay, int ar, const char *text, int good)
{
    int sw = layer->w, sh = layer->h;
    char lines[16][200];
    int n = 0, w = 0;
    const char *p = text;
    while (*p && n < 16) {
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
    box(bx, by, bw, bh, 0xf0181c24u, good == 0 ? 0xffffc832u : good == 2 ? 0xffd05050u : 0xff8090a0u);
    for (int k = 0; k < n; k++) {
        int r = 230, g = 230, b = 230;
        if (k == 0) r = 255, g = 220, b = 80;
        else if (strstr(lines[k], "Perfeito") || strstr(lines[k], "Bom para")) r = 120, g = 230, b = 120;
        else if (strstr(lines[k], "(-") || strstr(lines[k], "Mesma") || strstr(lines[k], "sem jogador") ||
                 strstr(lines[k], "Defensor") || strstr(lines[k], "Instru") || strstr(lines[k], "ADIANTA") ||
                 strstr(lines[k], "BUG") || strstr(lines[k], "baixo") || strstr(lines[k], "perde"))
            r = 255, g = 150, b = 140;
        p2_text(layer, bx + 8, by + 5 + k * lh, lines[k], 0, r, g, b);
    }
}

static int make_layer(void)
{
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h;
    if (!layer || layer->w != sw || layer->h != sh) {
        if (layer) SDL_FreeSurface(layer);
        if (layer_tex) SDL_DestroyTexture(layer_tex);
        layer_tex = NULL;
        layer = SDL_CreateRGBSurfaceWithFormat(0, sw, sh, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!layer) return 0;
    }
    SDL_FillRect(layer, NULL, 0);
    return 1;
}

/* The instructions dialog: the advice of the option under the mouse, for this player. */
static int paint_dialog(void)
{
    uint32_t obj;
    int slot;
    if (!on_dialog(&obj, &slot)) return 0;
    uint32_t staff = cached_staff[slot];
    uint16_t pos = rd16(g_mem, obj + 0xe44u + 0x12du + 2u * (uint32_t)slot);
    int mx = (int)rd32(g_mem, MOUSE_X), my = (int)rd32(g_mem, MOUSE_Y);
    uint32_t d = keys_display;
    int n = d ? (int16_t)rd16(g_mem, d + W_COUNT) : 0;
    static int logged;
    for (int i = 0; i < n && i < 1200; i++) {
        uint32_t w = d + W_FIRST + (uint32_t)i * W_SIZE;
        int id = (int)(rd32(g_mem, w + 0x08) & 0xffff);
        if (id != 4 && id != 7) continue;
        if (getenv("RECOMP_TACTIC_LOG") && logged < 60) {
            logged++;
            fprintf(stderr, "recomp: dialog option id %d data %x rect %d %d %d %d [%.30s]\n", id, rd32(g_mem, w + 0x48),
                    (int)rd32(g_mem, w + 0x10), (int)rd32(g_mem, w + 0x14), (int)rd32(g_mem, w + 0x18),
                    (int)rd32(g_mem, w + 0x1c), (const char *)g_mem + w + 0x80);
        }
        int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), x2 = (int)rd32(g_mem, w + 0x18);
        int y2 = (int)rd32(g_mem, w + 0x1c);
        if (mx < x1 || mx > x2 || my < y1 || my > y2) continue;
        char text[1500], body[1300];
        int good = instr_advice(staff, pos, id == 7, rd32(g_mem, w + 0x48), body, sizeof body);
        char name[64] = "";
        if (staff) {
            uint32_t common = rd32(g_mem, staff + 0xc), second = rd32(g_mem, staff + 0x8);
            uint32_t at = common && g_mem[common] ? common : second;
            if (at) snprintf(name, sizeof name, "%s", win_str(at));
        }
        snprintf(text, sizeof text, "%s (%s)\n%s%s", name[0] ? name : "?", engine_position_name(pos), body,
                 good == 0 ? "Bom para ele.\n" : good == 2 ? "N\xe3o recomendado para ele.\n" : "");
        if (!make_layer()) return 0;
        tip((x1 + x2) / 2, (y1 + y2) / 2, (x2 - x1) / 2, text, good);
        return 1;
    }
    return 0;
}

static int paint(void)
{
    uint32_t obj;
    if (paint_dialog()) return 1;
    if (!active(&obj)) return 0;
    compute(obj);
    if (!shown || !make_layer()) return 0;
    int sw = layer->w, sh = layer->h;
    for (int s = 0; s < 11; s++)
        if (slots[s].on && slots[s].perfect) {
            ring(slots[s].x, slots[s].y, (float)slots[s].r + 3.0f, 0xffffc832u);
            ring(slots[s].x, slots[s].y, (float)slots[s].r + 4.5f, 0xffb08010u);
        }
    if (SDL_GetTicks64() < opt_report_until && opt_report[0]) {
        int w = p2_text_width(opt_report, 0) + 20, h = p2_text_height(0) + 10;
        int bx = sw * 58 / 100 - w / 2, by = sh * 19 / 100;
        box(bx, by, w, h, 0xf0181c24u, 0xffffc832u);
        p2_text(layer, bx + 10, by + 5, opt_report, 0, 255, 220, 80);
    }
    int mx = (int)rd32(g_mem, MOUSE_X), my = (int)rd32(g_mem, MOUSE_Y);
    for (int s = 0; s < 11; s++) {
        Slot *sl = &slots[s];
        if (!sl->on) continue;
        int dx = mx - sl->x, dy = my - sl->y;
        if (dx * dx + dy * dy > (sl->r + 4) * (sl->r + 4)) continue;
        tip(sl->x, sl->y, sl->r, sl->text, sl->perfect ? 0 : 2);
        break;
    }
    return 1;
}

void tactic_assistant_draw(SDL_Renderer *renderer)
{
#ifdef RECOMP_TOOLS
    net_tactics_draw(renderer);
    return;
#endif
    if (!paint()) return;
    if (layer_owner != renderer || !layer_tex) {
        if (layer_tex) SDL_DestroyTexture(layer_tex);
        layer_tex = SDL_CreateTexture(renderer, SDL_PIXELFORMAT_ARGB8888, SDL_TEXTUREACCESS_STREAMING, layer->w, layer->h);
        layer_owner = renderer;
        if (!layer_tex) return;
        SDL_SetTextureBlendMode(layer_tex, SDL_BLENDMODE_BLEND);
    }
    SDL_UpdateTexture(layer_tex, NULL, layer->pixels, layer->pitch);
    SDL_RenderCopy(renderer, layer_tex, NULL, NULL);
}

void tactic_assistant_draw_surface(SDL_Surface *s)
{
#ifdef RECOMP_TOOLS
    net_tactics_draw_surface(s);
    return;
#endif
    if (!s || !paint()) return;
    SDL_SetSurfaceBlendMode(layer, SDL_BLENDMODE_BLEND);
    SDL_BlitSurface(layer, NULL, s, NULL);
    if (getenv("RECOMP_TACTIC_LOG"))
        for (int k = 0; k < 11; k++)
            if (slots[k].on) fprintf(stderr, "recomp: tactic slot %d at %d %d r %d perfect %d: %s\n", k, slots[k].x,
                                     slots[k].y, slots[k].r, slots[k].perfect, slots[k].text);
}

/* ---- "Otimizar Tática": the working block rewritten for the engine (docs/research/2026-11-07-tactic-optimiser-hooks.md)
 *
 * For each slot, in slot order (the order of the clash check), the code pair (without ball, with ball) near
 * the slot's own that gives its player the best engine fit, with no clash; then at least one wide DM..F when
 * none is wide and a player can take a wide place without a big penalty; then free role Yes for a central
 * AM whose free role rating beats his F rating (the engine then uses it in place of F, 0x6ef000).
 * Writes go through the game's own setters on the working block B = T + 0xe44: 0x5b2ba0 (slot, code,
 * secondary only), thiscall, ret 0xc, which also places the slot's 24 coordinates at the code's standard
 * spots; 0x5b5290 (slot, lo, hi) for an instruction. Before them the undo copy (T + 0x4a63, 0x3c1f bytes,
 * T + 0xc4de = 1), after them the "changed" flag T + 0x4a5f = 1, as a drag does. The screen then rebuilds. */
#define OPT_BUTTON_ID 0x61

static const uint16_t line_bits[6] = {0x2, 0x4, 0x8, 0x10, 0x20, 0x40};
static const uint16_t side_bits[5] = {0x80, 0x100, 0x200, 0x400, 0x800};

static int line_of(uint16_t c) { for (int i = 0; i < 6; i++) if (c & line_bits[i]) return i; return -1; }
static int side_of(uint16_t c) { for (int i = 0; i < 5; i++) if (c & side_bits[i]) return i; return 2; }
static uint16_t make_code(int line, int side)
{
    if (line < 0 || line > 5 || side < 0 || side > 4) return 0;
    if (line == 0 && side != 2) return 0;                /* the sweeper plays in the centre */
    return (uint16_t)(line_bits[line] | side_bits[side]);
}

static uint32_t call_this_n(uint32_t fn, uint32_t self, int n, const uint32_t *args)
{
    Cpu saved = cpu;
    cpu.ecx = self;
    uint32_t r = rt_callback(fn, n, args);
    cpu = saved;
    return r;
}

/* The next match of the club: whether it plays away, and whether the opponent's tactic has no wide defender
 * in either code of any slot (has_no_wide_defenders 0x5b8dc0): then wide AM/F with both codes wide get
 * Crossing, Pace and Off The Ball bonuses (0x6ecc16, 0x6ed469, 0x6ed213). The opponent's tactic: a human
 * manager's active block (0x5fbd00 on [0xb63c98]), else the club's stored one (0x896660 on [0xde1d08],
 * (club, 0), as the tactics screen reads it at 0x8a7a0f). */
uint32_t picker_next_fixture(uint32_t club);
static void next_match(uint32_t club, int *away, int *opp_no_wide_def, int *known)
{
    *away = 0, *opp_no_wide_def = 0, *known = 0;
    uint32_t fx = picker_next_fixture(club);
    if (!fx) return;
    uint32_t home = rd32(g_mem, fx + 0x1c), guest = rd32(g_mem, fx + 0x20);
    if (home != club && guest != club) return;
    *away = guest == club;
    uint32_t opp = *away ? home : guest;
    if (!opp) return;
    uint32_t block = 0, manager = rd32(g_mem, opp + 0xcfu);
    Cpu saved = cpu;
    if (manager) {
        uint32_t h[5] = {opp, 0, 1, 0, 0};
        if (rt_callback(0x600a50u, 5, h) & 0xff) {
            uint32_t m[1] = {manager};
            cpu.ecx = rd32(g_mem, 0xb63c98u);
            block = rt_callback(0x5fbd00u, 1, m);
        }
    }
    if (!block) {
        uint32_t a[2] = {opp, 0};
        cpu.ecx = rd32(g_mem, 0xde1d08u);
        block = rt_callback(0x896660u, 2, a);
    }
    cpu = saved;
    if (!block) return;
    *known = 1;
    int wide_def = 0;
    for (int s = 0; s < 11; s++)
        for (int k = 0; k < 2; k++) {
            uint16_t c = rd16(g_mem, block + (k ? 0x14eu : 0x12du) + 2u * (uint32_t)s);
            if ((c & 6) && (c & 0x880)) wide_def = 1;
        }
    *opp_no_wide_def = !wide_def;
}

enum { ACCELERATION = 1, AGGRESSION, AGILITY, ANTICIPATION, BALANCE, BRAVERY, CREATIVITY, CROSSING,
       DECISIONS, DETERMINATION, DRIBBLING, FINISHING, FLAIR, HANDLING, HEADING, INFLUENCE, JUMPING,
       LONG_SHOTS, MARKING, OFF_THE_BALL, PACE, PASSING, POSITIONING, REFLEXES, SET_PIECES, STAMINA,
       STRENGTH, TACKLING, TEAMWORK, TECHNIQUE, WORK_RATE };

/* A shown attribute 1..20 of the club's own player (the profile's getter 0x5431e0, cdecl (staff, k)). */
static int attr(uint32_t staff, int k)
{
    Cpu saved = cpu;
    uint32_t a[2] = {staff, (uint32_t)k};
    int v = (int)(rt_callback(0x5431e0u, 2, a) & 0xff);
    cpu = saved;
    return v > 20 ? 20 : v;
}

/* The code pairs of the 11 slots for these players: see optimise. npos/nsec/nfr start as the given ones. */
static void fit_positions(const uint32_t *staff, const uint16_t *pos, const uint16_t *sec, uint16_t *npos,
                          uint16_t *nsec, int *nfr, int no_wide_def)
{
    uint32_t mask = 0;
    for (int s = 0; s < 11; s++) {
        uint32_t pd = staff[s] ? rd32(g_mem, staff[s] + 0x61) : 0;
        if (!pd || (pos[s] & 1)) { mask += shape_bit(npos[s]); continue; }
        int l0 = line_of(pos[s]), k0 = side_of(pos[s]), run = line_of(sec[s]) - l0;
        int best = -1000000;
        for (int dl = -1; dl <= 1; dl++)
            for (int k = 0; k < 5; k++) {
                uint16_t c = make_code(l0 + dl, k);
                if (!c || (line_of(c) == 0 && l0 != 0)) continue;
                for (int keep_run = 0; keep_run < 3; keep_run++) {
                    /* 0: no run; 1: the slot's own run; 2: a run one line up (a wide M to the wing, an AM
                     * to the front), tried only when it costs the player nothing */
                    uint16_t q = keep_run == 1 ? make_code(line_of(c) + run, k)
                               : keep_run == 2 ? make_code(line_of(c) + 1, k) : c;
                    if (!q || (keep_run == 1 && !run) || (keep_run == 2 && (line_of(c) < 3 || line_of(c) > 4)))
                        continue;
                    if (keep_run == 2 && engine_fit(pd, c, q, 0, NULL, 0) < engine_fit(pd, c, c, 0, NULL, 0)) continue;
                    for (int f = 0; f < 2; f++) {
                        if (f && !((c & 0x20) && !(c & 0x880))) continue;     /* free role: central AM only */
                        int fit = engine_fit(pd, c, q, f, NULL, 0);
                        int score = fit * 100 - (dl < 0 ? -dl : dl) * 30 - (k > k0 ? k - k0 : k0 - k) * 10
                                  + (keep_run ? 6 : 0) + (c == pos[s] && q == sec[s] ? 3 : 0);
                        if (mask & shape_bit(c)) score -= 100000;
                        if (((c | q) & 6) && q != c) score -= 60;               /* a defender changing line */
                        /* wide attackers against a side with no wide defenders: both codes wide AM/F */
                        if (no_wide_def && (c & 0x880) && (q & 0x880) && (q & 0x60) && ((c & 0x70)))
                            score += 8;
                        if (score > best) { best = score; npos[s] = c; nsec[s] = q; nfr[s] = f; }
                    }
                }
            }
        mask += shape_bit(npos[s]);
    }
    /* a wide DM..F when there is none */
    int wide_any = 0;
    for (int s = 0; s < 11; s++)
        if (((npos[s] | nsec[s]) & 0x78) && ((npos[s] & 0x880) || (nsec[s] & 0x880))) wide_any = 1;
    if (!wide_any) {
        int bs = -1, bf = -1000;
        uint16_t bc = 0;
        for (int s = 0; s < 11; s++) {
            uint32_t pd = staff[s] ? rd32(g_mem, staff[s] + 0x61) : 0;
            if (!pd || !(npos[s] & 0x78)) continue;
            for (int k = 0; k < 5; k += 4) {
                uint16_t c = make_code(line_of(npos[s]), k);
                uint32_t m = 0;
                for (int t2 = 0; t2 < 11; t2++) if (t2 != s) m += shape_bit(npos[t2]);
                if (!c || (m & shape_bit(c))) continue;
                int f = engine_fit(pd, c, c, 0, NULL, 0);
                if (f > bf) { bf = f; bs = s; bc = c; }
            }
        }
        if (bs >= 0 && bf >= -4) { npos[bs] = nsec[bs] = bc; nfr[bs] = 0; }
    }
    /* at least one player with the ball in the forward line: the engine gives the run on goal to a player with
     * no opponent in his cell or nearer the goal (check_clear_run_on_goal 0x6cb780) */
    int forward = 0;
    for (int s = 0; s < 11; s++) if ((npos[s] | nsec[s]) & 0x40) forward = 1;
    if (!forward) {
        int bs = -1, bf = -1000;
        for (int s = 0; s < 11; s++) {
            uint32_t pd = staff[s] ? rd32(g_mem, staff[s] + 0x61) : 0;
            if (!pd || !(npos[s] & 0x20)) continue;
            uint16_t q = make_code(5, side_of(npos[s]));
            int f = engine_fit(pd, npos[s], q, nfr[s], NULL, 0);
            if (q && f > bf && f >= engine_fit(pd, npos[s], nsec[s], nfr[s], NULL, 0)) { bf = f; bs = s; }
        }
        if (bs >= 0) nsec[bs] = make_code(5, side_of(npos[bs]));
    }
}

int picker_pick_formation(uint32_t club, uint32_t team_index, const uint16_t *pos, const uint16_t *sec,
                          uint32_t staff_out[11]);

static int optimise(uint32_t obj, char *report, size_t size)
{
    report[0] = 0;
    if (rd32(g_mem, obj + 0xe40u)) { snprintf(report, size, "t\xe1tica bloqueada"); return 0; }
    uint32_t block = obj + 0xe44u;
    uint32_t staff[11];
    read_slot_staff(staff);
    uint16_t pos[11], sec[11], npos[11], nsec[11];
    int fr[11], nfr[11];
    for (int s = 0; s < 11; s++) {
        pos[s] = npos[s] = rd16(g_mem, block + 0x12du + 2u * (uint32_t)s);
        sec[s] = rd16(g_mem, block + 0x14eu + 2u * (uint32_t)s);
        if (!sec[s]) sec[s] = pos[s];
        nsec[s] = sec[s];
        fr[s] = nfr[s] = (rd32(g_mem, block + 0x188bu + 8u * (uint32_t)s) & 0x200000u) != 0;
    }
    int away, no_wide_def, known;
    next_match(rd32(g_mem, obj), &away, &no_wide_def, &known);
    uint32_t club = rd32(g_mem, obj);
    uint32_t before[11];
    memcpy(before, staff, sizeof before);
    /* First the best players of the squad for the tactic as it is (the engine's fit for both codes), then the
     * places for them; when places change, the best players for the new places, and their places again. */
    uint32_t picked[11];
    if (picker_pick_formation(club, 0, pos, sec, picked)) memcpy(staff, picked, sizeof picked);
    fit_positions(staff, pos, sec, npos, nsec, nfr, no_wide_def);
    for (int pass = 0; pass < 2; pass++) {
        int moved = 0;
        for (int s = 0; s < 11; s++) moved += npos[s] != pos[s] || nsec[s] != sec[s];
        if (!moved) break;
        uint16_t p2[11], s2[11];
        memcpy(p2, npos, sizeof p2);
        memcpy(s2, nsec, sizeof s2);
        if (!picker_pick_formation(club, 0, p2, s2, picked)) break;
        int same = !memcmp(picked, staff, sizeof picked);
        memcpy(staff, picked, sizeof picked);
        if (same) break;
        fit_positions(staff, p2, s2, npos, nsec, nfr, no_wide_def);
    }
    int new_players = 0;
    for (int s = 0; s < 11; s++) new_players += staff[s] != before[s];
    /* away: Normal tackling in place of Hard (the referee judges the away side's challenges harsher, 0x6e9a3b,
     * and Hard doubles the challenge weight, 0x6c8979) */
    uint32_t team_instr = rd32(g_mem, block + 0x584u), new_instr = team_instr;
    if (known && away && (team_instr & 0x40)) new_instr = (team_instr & ~0x70u) | 0x10u;

    /* player instructions (docs/research/2026-11-07-player-instructions.md); each is one option of its
     * group, set with 0x5b5290 */
    typedef struct { int slot; uint32_t lo, hi; } Want;
    Want want[11 * 12];
    int nw = 0, instr_changes = 0;
    int air[11], air_n = 0;
    for (int s = 0; s < 11; s++) {
        uint32_t pd = staff[s] ? rd32(g_mem, staff[s] + 0x61) : 0;
        if (!pd) continue;
        uint32_t lo = rd32(g_mem, block + 0x188bu + 8u * (uint32_t)s), hi = rd32(g_mem, block + 0x188fu + 8u * (uint32_t)s);
        uint16_t c = npos[s], q = nsec[s];
        int keeper = (c & 1) != 0, central = !(c & 0x880), wide = !central;
        int age = (int16_t)rd16(g_mem, staff[s] + 0x18u);
        int sta = attr(staff[s], STAMINA), tec = attr(staff[s], TECHNIQUE), pace = attr(staff[s], PACE);
        int acc = attr(staff[s], ACCELERATION), str = attr(staff[s], STRENGTH), bal = attr(staff[s], BALANCE);
        int ls = attr(staff[s], LONG_SHOTS), fl = attr(staff[s], FLAIR), vis = attr(staff[s], CREATIVITY);
        int cro = attr(staff[s], CROSSING), tw = attr(staff[s], TEAMWORK), tac = attr(staff[s], TACKLING);
        int wr = attr(staff[s], WORK_RATE);
        uint32_t w[12][3];       /* group mask lo, group mask hi, value lo | hi << 32 (hi in [2]) */
        int k = 0;
#define WANT(gl, gh, vl, vh) do { w[k][0] = (gl); w[k][1] = (gh); w[k][2] = 0; want[nw].slot = s; want[nw].lo = (vl); \
        want[nw].hi = (vh); if (((lo & (gl)) != (vl)) || ((hi & (gh)) != (vh))) { nw++; instr_changes++; } k++; } while (0)
        if (keeper) {
            WANT(0x30000u | 0x40000000u, 0, 0x10000u, 0);           /* never forward at a set piece (0x71629e) */
            continue;
        }
        /* free role: only a central AM whose free role rating beats his F rating (0x6eeffb) */
        WANT(0x300000u, 0, nfr[s] ? 0x200000u : 0x100000u, 0);
        /* pressing: the extra stamina drain is 55 - 2.5 Stamina % (0x6f3f55) */
        int press_ok = sta >= (age >= 34 ? 19 : age < 20 ? 18 : 17) && age < 36;
        WANT(0xe000u, 0, press_ok ? 0x8000u : (sta < 12 || wr < 8 ? 0x4000u : 0x2000u), 0);
        /* forward runs: AM and F run on nearly every decision; a central D or DM half the time (0x71464f) */
        if ((c & 0x60) || (q & 0x40)) WANT(0xc00000u, 0, 0x800000u, 0);
        else if ((c & 0xe) && central) WANT(0xc00000u, 0, 0x400000u, 0);
        /* run with ball: resolved by Technique, then Pace and Acceleration (0x71297f) */
        WANT(0x3000000u, 0, (tec >= 15 && (pace + acc) >= 28 && (c & 0x70)) ? 0x2000000u : 0x1000000u, 0);
        /* hold up ball: forwards with Technique + (Strength + Balance) / 2 (0x712b83, i16) */
        WANT(0xc000000u, 0, (c & 0x40) && tec + (str + bal) / 2 >= 30 ? 0x8000000u : 0x4000000u, 0);
        /* long shots: only real shooters (0x712c33, 0x701b44) */
        WANT(0x30000000u, 0, (ls >= 15 && tec >= 14 && ls + fl >= 30) ? 0x20000000u : 0x10000000u, 0);
        /* through balls: high-Vision passers in midfield and attack (0x6c7247) */
        WANT(0, 0x3u, 0, ((c & 0x78) && vis >= 15) ? 0x1u : 0x2u);
        /* cross ball: wide DM/M/AM with good Crossing and Teamwork (0x713154, 0x6fafed) */
        if (wide) WANT(0, 0xcu, 0, (cro >= 14 && tw >= 11) ? 0x4u : 0x8u);
        else if ((hi & 0xcu) == 0x4u && central) WANT(0, 0xcu, 0, 0x8u);
        /* tackling: Easy for weak tacklers (challenge weight 0.5, 0x6c8979); Hard (4) gains little over the
         * normal weight and costs fouls, so it goes back to the team's */
        if (tac <= 7) WANT(0x1e00u, 0, 0x800u, 0);
        else if (lo & 0x1000u) WANT(0x1e00u, 0, 0x200u, 0);
        /* passing: Long never makes a long pass (0x6c85c4), Direct only cuts short passes: back to the team's */
        if ((lo & 0x10u) || ((lo & 0x8u) && tec < 18)) WANT(0x1fu, 0, 0x1u, 0);
        (void)w;
        air[air_n++] = s;
    }
    /* set pieces: the three best in the air go forward when attacking, back when defending (receiver score
     * +100 Jumping in the goal mouth, 0x6c7739); the others Normal */
    for (int i = 0; i < air_n; i++)
        for (int j = i + 1; j < air_n; j++) {
            int a = attr(staff[air[i]], JUMPING) * 2 + attr(staff[air[i]], HEADING);
            int b = attr(staff[air[j]], JUMPING) * 2 + attr(staff[air[j]], HEADING);
            if (b > a) { int tmp = air[i]; air[i] = air[j]; air[j] = tmp; }
        }
    for (int i = 0; i < air_n; i++) {
        int s = air[i];
        uint32_t lo = rd32(g_mem, block + 0x188bu + 8u * (uint32_t)s);
        uint32_t att = i < 3 ? 0x20000u : 0x10000u, def = i < 3 ? 0x80000u : 0x40000u;
        want[nw].slot = s; want[nw].lo = att; want[nw].hi = 0;
        if ((lo & (0x30000u | 0x40000000u)) != att) { nw++; instr_changes++; }
        want[nw].slot = s; want[nw].lo = def; want[nw].hi = 0;
        if ((lo & (0xc0000u | 0x80000000u)) != def) { nw++; instr_changes++; }
    }

    /* apply */
    int changed = new_instr != team_instr;
    for (int s = 0; s < 11; s++) changed += npos[s] != pos[s] || nsec[s] != sec[s];
    changed += instr_changes;
    if (!changed && new_players) {
        snprintf(report, size, "Otimizado: %d jogador(es) trocado(s) na escala\xe7\xe3o", new_players);
        return 1;
    }
    if (!changed) { snprintf(report, size, "J\xe1 est\xe1 otimizada: nada a mudar"); return 0; }
    memmove(g_mem + obj + 0x4a63u, g_mem + obj + 0xe44u, 0x3c1fu);
    wr32(g_mem, obj + 0xc4deu, 1);
    for (int s = 0; s < 11; s++) {
        if (npos[s] != pos[s] || nsec[s] != sec[s]) {
            uint32_t a[3] = {(uint32_t)s, npos[s], 0};
            call_this_n(0x5b2ba0u, block, 3, a);
            if (nsec[s] != npos[s]) {
                uint32_t b[3] = {(uint32_t)s, nsec[s], 1};
                call_this_n(0x5b2ba0u, block, 3, b);
            }
        }
    }
    for (int i = 0; i < nw; i++) {
        uint32_t c[3] = {(uint32_t)want[i].slot, want[i].lo, want[i].hi};
        call_this_n(0x5b5290u, block, 3, c);
    }
    if (new_instr != team_instr) wr32(g_mem, block + 0x584u, new_instr);
    wr32(g_mem, obj + 0x4a5fu, 1);
    snprintf(report, size, "Otimizado: %d jogador(es) trocado(s), %d posi\xe7\xe3o(\xf5""es), %d instru\xe7\xe3o(\xf5""es)%s%s%s",
             new_players, changed - instr_changes - (new_instr != team_instr), instr_changes,
             known ? (away ? " - jogo fora" : " - jogo em casa") : "",
             known && no_wide_def ? ", advers\xe1rio sem laterais: pontas abertos" : "",
             new_instr != team_instr ? ", desarme Normal" : "");
    return 1;
}

/* After the build (columns.c): the button, in a one-column area left of Last Match (800 x 600 units; the
 * create wraps scale them). Same style as Last Match (0x89bf81, 0x89bfc2). */
void tactic_optimiser_build(void)
{
    uint32_t obj;
#ifdef RECOMP_TOOLS
    if (!on_tactics(&obj) || rd32(g_mem, obj + 8)) return; /* the tools build: the button without the ring */
#else
    if (!active(&obj) || rd32(g_mem, obj + 8)) return;     /* the first team only */
#endif
    uint32_t d = rd32(g_mem, DISPLAYS + (uint32_t)(int32_t)(int16_t)rd16(g_mem, PLAYER_SLOT) * 0x300u);
    if (!d) return;
    uint32_t a[11] = {365, 80, 525, 100, 1, 0, 1, 0, 1, 0, 0xffffffffu};
    int area = (int16_t)call_this_n(0x55fba0u, d, 11, a);
    if (area < 0) return;
    static uint32_t text;
    if (!text) text = rt_alloc_str("Otimizar T\xe1tica");
    uint32_t b[11] = {(uint32_t)area, 0, 0, 0x30, rd16(g_mem, 0xae317eu), 0xc, 1, rd16(g_mem, 0xae3184u), text,
                      OPT_BUTTON_ID, 0};
    call_this_n(0x8040a0u, 0xb74450u, 11, b);
}

void o_0089f710(void);

/* The tactics input, cdecl (s16 widget): the button's click optimises and rebuilds the screen (-0xb). */
RT_WRAP(0089f710, tactics_input)
{
    int w = (int16_t)rt_arg(0);
    uint32_t obj, d = keys_display;
    if (w >= 0 && d && (rd16(g_mem, d + 0xba966u + (uint32_t)w * W_SIZE) == OPT_BUTTON_ID) && on_tactics(&obj)) {
        char report[300];
        int done = optimise(obj, report, sizeof report);
        fprintf(stderr, "recomp: tactic optimiser: %s\n", report);
        snprintf(opt_report, sizeof opt_report, "%s", report);
        opt_report_until = SDL_GetTicks64() + 6000;
        rt_ret_cdecl(done ? 0xfffffff5u : 0);
        return;
    }
    o_0089f710();
}
