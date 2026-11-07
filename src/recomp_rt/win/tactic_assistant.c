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
    char text[700];            /* the box: the player and what is missing */
} Slot;

static Slot slots[11];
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
    /* the players of the slots: the stored first team */
    uint32_t teams = rd32(g_mem, TEAMS);
    uint32_t base = teams && rd32(g_mem, obj + 8) == 0 ? rd32(g_mem, teams + 0x601) : 0;
    uint32_t team = base ? base + rd32(g_mem, club) * 0x91u : 0;
    uint32_t d = keys_display;     /* the Display of the last input poll: the shown screen */
    int n = d ? (int16_t)rd16(g_mem, d + W_COUNT) : 0;
    /* The list: number boxes (id 0x19, data = row = slot outside a match) and name widgets (id 0x7d7, data =
     * the staff record) on the same line. */
    uint32_t slot_staff[11] = {0};
    for (int i = 0; i < n && i < 1200; i++) {
        uint32_t w = d + W_FIRST + (uint32_t)i * W_SIZE;
        if ((rd32(g_mem, w + 0x08) & 0xffff) != 0x19) continue;
        int row = (int)rd32(g_mem, w + 0x48), y = (int)rd32(g_mem, w + 0x14);
        if (row < 0 || row > 10) continue;
        for (int j = i + 1; j < n && j < i + 8; j++) {
            uint32_t v = d + W_FIRST + (uint32_t)j * W_SIZE;
            if ((rd32(g_mem, v + 0x08) & 0xffff) == 0x7d7 && abs((int)rd32(g_mem, v + 0x14) - y) <= 3) {
                slot_staff[row] = rd32(g_mem, v + 0x48);
                break;
            }
        }
    }
    (void)team;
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
        snprintf(line, sizeof line, "Posi\xe7\xe3o: %s", engine_position_name(pos[s]));
        append(t, sizeof sl->text, line);
        if (sec[s] && sec[s] != pos[s]) {
            snprintf(line, sizeof line, " / outra fase: %s", engine_position_name(sec[s]));
            append(t, sizeof sl->text, line);
        }
        append(t, sizeof sl->text, "\n");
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
        if (!problems) append(t, sizeof sl->text, "Perfeito: nenhuma penalidade do motor\n");
        sl->perfect = !problems;
    }
}

static int active(uint32_t *obj)
{
    return options_bool(OPT_TACTIC_ASSISTANT) && on_tactics(obj);
}

int tactic_assistant_active(void)
{
    uint32_t obj;
    return active(&obj);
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

static int paint(void)
{
    uint32_t obj;
    if (!active(&obj)) return 0;
    compute(obj);
    if (!shown) return 0;
    int sw = (int)rt_screen_w, sh = (int)rt_screen_h;
    if (!layer || layer->w != sw || layer->h != sh) {
        if (layer) SDL_FreeSurface(layer);
        if (layer_tex) SDL_DestroyTexture(layer_tex);
        layer_tex = NULL;
        layer = SDL_CreateRGBSurfaceWithFormat(0, sw, sh, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!layer) return 0;
    }
    SDL_FillRect(layer, NULL, 0);
    for (int s = 0; s < 11; s++)
        if (slots[s].on && slots[s].perfect) {
            ring(slots[s].x, slots[s].y, (float)slots[s].r + 3.0f, 0xffffc832u);
            ring(slots[s].x, slots[s].y, (float)slots[s].r + 4.5f, 0xffb08010u);
        }
    int mx = (int)rd32(g_mem, MOUSE_X), my = (int)rd32(g_mem, MOUSE_Y);
    for (int s = 0; s < 11; s++) {
        Slot *sl = &slots[s];
        if (!sl->on) continue;
        int dx = mx - sl->x, dy = my - sl->y;
        if (dx * dx + dy * dy > (sl->r + 4) * (sl->r + 4)) continue;
        /* the box: lines of the text */
        char lines[12][160];
        int n = 0, w = 0;
        const char *p = sl->text;
        while (*p && n < 12) {
            const char *e = strchr(p, '\n');
            size_t len = e ? (size_t)(e - p) : strlen(p);
            if (len > 159) len = 159;
            memcpy(lines[n], p, len);
            lines[n][len] = 0;
            int lw = p2_text_width(lines[n], 0);
            if (lw > w) w = lw;
            n++;
            p += len + (e ? 1 : 0);
        }
        int lh = p2_text_height(0) + 2, bw = w + 16, bh = n * lh + 10;
        int bx = sl->x + sl->r + 8, by = sl->y - bh / 2;
        if (bx + bw > sw - 4) bx = sl->x - sl->r - 8 - bw;
        if (by < 4) by = 4;
        if (by + bh > sh - 4) by = sh - 4 - bh;
        box(bx, by, bw, bh, 0xf0181c24u, sl->perfect ? 0xffffc832u : 0xffd05050u);
        for (int k = 0; k < n; k++) {
            int r = 230, g = 230, b = 230;
            if (k == 0) r = 255, g = 220, b = 80;
            else if (strstr(lines[k], "Perfeito")) r = 120, g = 230, b = 120;
            else if (strstr(lines[k], "(-") || strstr(lines[k], "Mesma") || strstr(lines[k], "sem jogador") || strstr(lines[k], "Defensor")) r = 255, g = 150, b = 140;
            p2_text(layer, bx + 8, by + 5 + k * lh, lines[k], 0, r, g, b);
        }
        break;
    }
    return 1;
}

void tactic_assistant_draw(SDL_Renderer *renderer)
{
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
    if (!s || !paint()) return;
    SDL_SetSurfaceBlendMode(layer, SDL_BLENDMODE_BLEND);
    SDL_BlitSurface(layer, NULL, s, NULL);
    if (getenv("RECOMP_TACTIC_LOG"))
        for (int k = 0; k < 11; k++)
            if (slots[k].on) fprintf(stderr, "recomp: tactic slot %d at %d %d r %d perfect %d: %s\n", k, slots[k].x,
                                     slots[k].y, slots[k].r, slots[k].perfect, slots[k].text);
}
