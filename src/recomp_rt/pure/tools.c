/* The tools build (RECOMP_TOOLS, a pure build): the pure game plus two buttons and nothing else.
 * - Otimizar Tática on the tactics screen (tactic_assistant.c: tactic_optimiser_build, the input wrap 0x89f710).
 * - The Assistant drop-down of the squad screen in place of Clear Squad (assistant.c): Pick best team, Pick most
 *   match-fit team, Pick under-21 team and Clear squad (picker.c, engine_fit.c).
 * The gold ring and tooltips of the tactic assistant stay off (option tactic_assistant has the pure value off), as
 * do the Team views (squad_views off). The other Bosman Edition files are left out, so this file gives the hooks
 * that the kept ones call. */
#include "win.h"

#include <SDL.h>
#include <stdio.h>
#include <string.h>

void o_00899ea0(void);
void tactic_optimiser_build(void);

/* The tactics screen build (a screen node function): after the original build, the Otimizar Tática button.
 * columns.c does the same in the full build. */
RT_WRAP(00899ea0, tactics_build)
{
    o_00899ea0();
    if (!rt_unwinding) tactic_optimiser_build();
}

/* The squad list's clickable names (foreign.c) and the Team views screen (views.c): not in this build. */
void foreign_cell_button(void) {}
void views_open(uint32_t club, uint32_t team) { (void)club, (void)team; }

/* Text in DejaVu Sans Bold (pitch2d_font.h, as pitch2d.c draws it): the overlays of net_focus.c. */
#include "pitch2d_font.h"

int p2_text_width(const char *t, int big)
{
    const uint32_t (*meta)[3] = big ? font17_meta : font13_meta;
    int w = 0;
    for (const unsigned char *p = (const unsigned char *)t; *p; p++)
        if (*p >= 0x20) w += (int)meta[*p - 0x20][2];
    return w;
}

int p2_text_height(int big) { return big ? font17_h : font13_h; }

void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int cr, int cg, int cb)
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

/* The full player search (playersearch.c) is not in this build: the daily update of a player runs as in the
 * original outside a pick (picker.c's wrap of 0x62c680). */
int playersearch_holds_update(uint32_t staff) { (void)staff; return 0; }

/* The tactics folder of Load/Save Formation. Each human manager's record keeps it in its slots (slot + 0x18f1,
 * 0x104 bytes; docs/research/2026-10-16-tactics-inventory.md): the new game sets it with 0x90bea0("tactics"),
 * which is _makepath(out, 0, getcwd(), "tactics", 0) (0x90beb2, 0x90bed0), and a save carries it. A save made on
 * another PC therefore opens the dialog on that PC's folder, or on none. Here the slot that 0x5fbd00 gives (the
 * active slot of a manager, ret 4) always gets the folder of this game: <game folder>\tactics. */
void o_005fbd00(void);

RT_WRAP(005fbd00, manager_slot)
{
    o_005fbd00();
    uint32_t slot = cpu.eax;
    if (!slot) return;
    char dir[1100], want[0x104];
    win_windows_path(win_game_dir, dir, sizeof dir);     /* the folder that WinMain makes current (Location) */
    size_t n = strlen(dir);
    snprintf(want, sizeof want, "%s%stactics", dir, n && dir[n - 1] == '\\' ? "" : "\\");
    uint32_t at = slot + 0x18f1u;
    if (strncmp((const char *)(g_mem + at), want, sizeof want)) win_put_str(at, want, sizeof want);
}
