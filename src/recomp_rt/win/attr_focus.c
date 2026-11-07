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
    const char *name = win_str(value - 0x64);
    if (!names_ok) load_names();
    int k = 0;
    for (int i = 1; i <= 31 && !k; i++)
        if (names[i][0] && !strcmp(names[i], name)) k = i;
    if (!k) return 0;
    return (relevant(staff) >> k) & 1 ? GREEN_565 : 0;
}
