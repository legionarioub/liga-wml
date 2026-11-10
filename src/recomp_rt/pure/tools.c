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

/* The text of the 2D view (pitch2d.c), used only by the assistant's overlay, which is off here. */
void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b)
{
    (void)s, (void)x, (void)y, (void)t, (void)big, (void)r, (void)g, (void)b;
}
int p2_text_width(const char *t, int big) { (void)t, (void)big; return 0; }
int p2_text_height(int big) { (void)big; return 0; }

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
