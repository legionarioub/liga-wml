/* Profile: the attributes that the engine uses for the player's best position in green (setting
 * attribute_focus, on by default). The value labels of the profile come from the build's attribute table
 * (groups.c: cells of 0x65 bytes, the name then the value byte at +0x64). At the label create 0x804100
 * from the profile value site, the cell's value byte is [esp+0x3c] and the staff record [esp+0x48]
 * (docs/research/2026-11-07-tactic-assistant-hooks.md, B). The attribute of a cell is found by its name
 * (0x5428a0 gives the name of attribute k in the game's language); the best position and its role come
 * from the engine's fit (engine_fit.c). */
#include "win.h"
#include "options.h"
#include "engine_fit.h"

#include <stdio.h>
#include <string.h>

#define ATTRIBUTE_NAME 0x5428a0u
#define SCRATCH (0xde1f64u + 1200u)
#define GREEN_565 0x2fe5u        /* (40, 255, 40) */

static uint32_t profile_staff;
static void profile_staff_set(uint32_t s) { profile_staff = s; }
static char names[32][100];
static int names_ok;

static void load_names(void)
{
    char keep[100];
    memcpy(keep, g_mem + SCRATCH, sizeof keep);
    for (int k = 1; k <= 31; k++) {
        Cpu saved = cpu;
        uint32_t a[4] = {(uint32_t)k, SCRATCH, 100, 0};
        rt_callback(ATTRIBUTE_NAME, 4, a);
        cpu = saved;
        snprintf(names[k], sizeof names[k], "%s", win_str(SCRATCH));
    }
    memcpy(g_mem + SCRATCH, keep, sizeof keep);
    names_ok = 1;
}

/* The relevant attributes of a staff's best position(s): bit k set for attribute k. */
static uint32_t relevant(uint32_t staff)
{
    static uint32_t last_staff, last_mask;
    uint32_t pd = staff ? rd32(g_mem, staff + 0x61) : 0;
    if (!pd) return 0;
    if (staff == last_staff) return last_mask;
    uint16_t best = engine_best_position(pd, NULL);
    uint32_t mask = 0;
    for (const uint8_t *k = engine_role_attributes(engine_role(best, best)); *k; k++) mask |= 1u << *k;
    last_staff = staff;
    last_mask = mask;
    return mask;
}

/* At the profile value label (columns.c): the colour for the label, or 0 to keep the game's. esp is the
 * wrapper's cpu.esp. */
uint32_t attr_focus_colour(uint32_t esp)
{
    if (!options_bool(OPT_ATTRIBUTE_FOCUS)) return 0;
    uint32_t value = rd32(g_mem, esp + 0x3c), staff = rd32(g_mem, esp + 0x48);
    if (!value || value < 0x64 || !staff) return 0;
    profile_staff_set(staff);
    const char *name = win_str(value - 0x64);
    if (!names_ok) load_names();
    int k = 0;
    for (int i = 1; i <= 31 && !k; i++)
        if (names[i][0] && !strcmp(names[i], name)) k = i;
    if (!k) return 0;
    return (relevant(staff) >> k) & 1 ? GREEN_565 : 0;
}

/* ---- the profile's positions line: the positions with no engine penalty, in green, at the right of the
 * line. The staff is the one of the last profile value label (attr_focus_colour); the line is the profile's
 * widget whose text has "(...)" in the lower part of the screen (0x53ee50 style 2 at 0x87545e). */
#include <SDL.h>
void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b);
int p2_text_width(const char *t, int big);
int p2_text_height(int big);

#define PROFILE_BUILD 0x870700u
#define TOP_NODE (0xb74450u + 0x7e2u)

static int profile_line(char *text, size_t size, int *x2, int *ymid)
{
    if (!options_bool(OPT_ATTRIBUTE_FOCUS) || !profile_staff) return 0;
    uint32_t node = rd32(g_mem, TOP_NODE);
    if (!node || rd32(g_mem, node) != PROFILE_BUILD) return 0;
    uint32_t d = keys_display;
    int n = d ? (int16_t)rd16(g_mem, d + 0x12e9a0u) : 0, sh = (int)rt_screen_h;
    for (int i = 0; i < n && i < 1200; i++) {
        uint32_t w = d + 0xba95eu + (uint32_t)i * 0x18cu;
        const char *t = (const char *)g_mem + w + 0x80;
        if (!memchr(t, 0, 256) || !strchr(t, '(') || !strchr(t, ')')) continue;
        int y1 = (int)rd32(g_mem, w + 0x14), y2 = (int)rd32(g_mem, w + 0x1c);
        if (y1 < sh * 80 / 100 || y2 > sh * 96 / 100) continue;
        *x2 = (int)rd32(g_mem, w + 0x18);
        *ymid = (y1 + y2) / 2;
        uint32_t pd = rd32(g_mem, profile_staff + 0x61);
        if (!pd) return 0;
        static const uint16_t lines[] = {0x1, 0x2, 0x4, 0x8, 0x10, 0x20, 0x40};
        static const uint16_t sides[] = {0x80, 0x200, 0x800};
        text[0] = 0;
        int count = 0;
        for (int l = 0; l < 7; l++)
            for (int s = 0; s < 3; s++) {
                uint16_t c = (uint16_t)(l == 0 ? 1 : lines[l] | sides[s]);
                if ((l == 0 || l == 1) && s != 1) continue;
                if (engine_fit(pd, c, c, 0, NULL, 0) != 0) continue;
                size_t m = strlen(text);
                if (count < 4) snprintf(text + m, size - m, "%s%s", count ? ", " : "100%: ", engine_position_name(c));
                count++;
            }
        if (!count) {
            int f;
            uint16_t c = engine_best_position(pd, &f);
            snprintf(text, size, "Melhor: %s (%d)", engine_position_name(c), f);
        }
        return 1;
    }
    return 0;
}

static SDL_Surface *pl;
static SDL_Texture *pl_tex;
static SDL_Renderer *pl_owner;

static int paint_profile(int *x, int *y)
{
    char text[200];
    int x2, ym;
    if (!profile_line(text, sizeof text, &x2, &ym)) return 0;
    int w = p2_text_width(text, 0) + 8, h = p2_text_height(0) + 4;
    if (!pl || pl->w != w || pl->h != h) {
        if (pl) SDL_FreeSurface(pl);
        if (pl_tex) SDL_DestroyTexture(pl_tex);
        pl_tex = NULL;
        pl = SDL_CreateRGBSurfaceWithFormat(0, w, h, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!pl) return 0;
    }
    SDL_FillRect(pl, NULL, 0xc0101810u);
    p2_text(pl, 4, 2, text, 0, 90, 255, 90);
    *x = x2 - w - 6;
    *y = ym - h / 2;
    return 1;
}

void attr_focus_draw(SDL_Renderer *r)
{
    int x, y;
    if (!paint_profile(&x, &y)) return;
    if (pl_tex) SDL_DestroyTexture(pl_tex);
    pl_tex = SDL_CreateTextureFromSurface(r, pl);
    pl_owner = r;
    if (!pl_tex) return;
    SDL_Rect dst = {x, y, pl->w, pl->h};
    SDL_RenderCopy(r, pl_tex, NULL, &dst);
}

void attr_focus_draw_surface(SDL_Surface *s)
{
    int x, y;
    if (!s || !paint_profile(&x, &y)) return;
    SDL_Rect dst = {x, y, pl->w, pl->h};
    SDL_BlitSurface(pl, NULL, s, &dst);
}
