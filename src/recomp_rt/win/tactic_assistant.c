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
                for (int keep_run = 0; keep_run < 2; keep_run++) {
                    uint16_t q = keep_run ? make_code(line_of(c) + run, k) : c;
                    if (!q || (keep_run && !run)) continue;
                    for (int f = 0; f < 2; f++) {
                        if (f && !((c & 0x20) && !(c & 0x880))) continue;     /* free role: central AM only */
                        int fit = engine_fit(pd, c, q, f, NULL, 0);
                        int score = fit * 100 - (dl < 0 ? -dl : dl) * 30 - (k > k0 ? k - k0 : k0 - k) * 10
                                  + (keep_run ? 6 : 0) + (c == pos[s] && q == sec[s] ? 3 : 0);
                        if (mask & shape_bit(c)) score -= 100000;
                        if (((c | q) & 4) && q != c) score -= 40;               /* a defender changing line */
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
    /* apply */
    int changed = 0;
    for (int s = 0; s < 11; s++) changed += npos[s] != pos[s] || nsec[s] != sec[s] || nfr[s] != fr[s];
    if (!changed) { snprintf(report, size, "nada a mudar"); return 0; }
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
        if (nfr[s] != fr[s]) {
            uint32_t c[3] = {(uint32_t)s, nfr[s] ? 0x200000u : 0x100000u, 0};
            call_this_n(0x5b5290u, block, 3, c);
        }
    }
    wr32(g_mem, obj + 0x4a5fu, 1);
    snprintf(report, size, "%d posi\xe7\xf5""es ajustadas", changed);
    return 1;
}

/* After the build (columns.c): the button, in a one-column area left of Last Match (800 x 600 units; the
 * create wraps scale them). Same style as Last Match (0x89bf81, 0x89bfc2). */
void tactic_optimiser_build(void)
{
    uint32_t obj;
    if (!active(&obj) || rd32(g_mem, obj + 8)) return;     /* the first team only */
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
        char report[64];
        int done = optimise(obj, report, sizeof report);
        fprintf(stderr, "recomp: tactic optimiser: %s\n", report);
        rt_ret_cdecl(done ? 0xfffffff5u : 0);
        return;
    }
    o_0089f710();
}
