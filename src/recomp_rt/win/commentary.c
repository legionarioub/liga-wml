/* Faster commentary (#31): a sixth commentary speed, "Fastest", twice as fast as Very Fast.
 *
 * The speed is a percentage of each line's delay: Very Fast 20, Fast 55, Medium 90, Slow 125,
 * Very Slow 150. The human manager record keeps it (+0x9ad2, getter 0x5fcff0, setter 0x5fd100) and the
 * match screen build copies it into the match (byte +0x2db0, 0x719c4e). The line delay is
 * line_delay * speed / 100 (0x6d8bc7 in 0x6d7b00). The match input 0x71a240 stores the data of any item
 * with action id 0xc, so an item with data 10 needs no input code.
 * See docs/research/2026-10-15-commentary-speed-inventory.md.
 *
 * The runtime adds the item "Fastest" (data 10) above Very Fast in the speed popup. The original skips
 * an extra pause after special events only at Very Fast (0x6b5686 in the commentary step 0x6b55c0), so
 * during that step the match shows 20, and during a line's delay (0x6d7b00) 10 again.
 *
 * In the original the speed already changes how often other matches of the day step while a line
 * waits, so the match result depends on the speed at every speed. Fastest does the same, no more. */
#include "win.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

extern const uint32_t rt_site_speed_very_fast;
extern const uint32_t rt_site_speed_copy;

#define WIDGET_CREATE 0x55f990u
#define SPEED_GET 0x5fcff0u          /* thiscall on [HUMANS], (manager or 0 for the current one) */
#define HUMANS 0xb63c98u
#define MATCH_SPEED 0x2db0u
#define FASTEST 10
#define VERY_FAST 20

static uint32_t match;                 /* the match of the last match screen build, 0: none */
static int in_step;                    /* 1 while the commentary step runs with Fastest shown as Very Fast */

/* The Very Fast item create: create the Fastest item first, with the same arguments except the text,
 * the data and the current-item style. */
void commentary_widget_before(void)
{
    if (rd32(g_mem, cpu.esp) != rt_site_speed_very_fast) return;
    uint32_t args[18];
    for (int i = 0; i < 18; i++) args[i] = rt_arg(i);
    static uint32_t text;
    if (!text) text = rt_alloc_str("  Fastest");
    Cpu saved = cpu;
    uint32_t zero[1] = {0};
    cpu.ecx = rd32(g_mem, HUMANS);
    int current = (int16_t)rt_callback(SPEED_GET, 1, zero) == FASTEST;
    cpu = saved;
    args[0] = current ? 0x2002 : 2;
    args[13] = text;
    args[16] = FASTEST;
    rt_callback(WIDGET_CREATE, 18, args);
    cpu = saved;
}

void o_005fcff0(void);
void pitch2d_net_send(void);              /* pitch2d_net.c: a host's frames to a Bosman joiner */
void pitch2d_native_line(const char *text);
void pitch2d_line_shown(void);
void o_006b55c0(void);
void o_006d7b00(void);

/* The speed getter. At the copy in the match screen build, esi is the match. */
RT_WRAP(005fcff0, speed_get)
{
    if (rd32(g_mem, cpu.esp) == rt_site_speed_copy) match = cpu.esi;
    o_005fcff0();
}

/* The commentary step, thiscall (human game record). */
RT_WRAP(006b55c0, commentary_step)
{
    win_game_work();                    /* a match runs: no idle sleep (user32.c, #58) */
    {   /* the 2D view (pitch2d.c): the entry's engine, [entry + 0x57] (0x6b55f5) */
        uint32_t entry = rd32(g_mem, cpu.esp + 4);
        if (entry) pitch2d_set_engine(rd32(g_mem, entry + 0x57));
    }
    if (!match || g_mem[match + MATCH_SPEED] != FASTEST) {
        o_006b55c0();
        if (!rt_unwinding) pitch2d_net_send();
        return;
    }
    g_mem[match + MATCH_SPEED] = VERY_FAST;
    in_step = 1;
    o_006b55c0();
    in_step = 0;
    if (g_mem[match + MATCH_SPEED] == VERY_FAST) g_mem[match + MATCH_SPEED] = FASTEST;
    if (!rt_unwinding) pitch2d_net_send();
}

/* Shows a commentary line and sets its delay from the speed. */
/* The 2D view (pitch2d.c) shows each line in the grey bar: the text that 0x6d7b00 put in its widget (line_slot,
 * the 4th argument; set_widget_text 0x801c70 at 0x6d8a78). */
static void pass_line(int16_t slot)
{
    extern uint32_t keys_display;
    if (!keys_display || slot < 0 || slot > 2000) return;
    uint32_t w = keys_display + 0xba95eu + (uint32_t)slot * 0x18cu;
    char text[256];
    memcpy(text, g_mem + w + 0x80, 255);
    text[255] = 0;
    if (getenv("RECOMP_PITCH2D_LOG")) fprintf(stderr, "recomp: commentary slot %d [%.200s]\n", slot, text);
    pitch2d_native_line(text);
}

RT_WRAP(006d7b00, commentary_line)
{
    int16_t slot = (int16_t)rd16(g_mem, cpu.esp + 16);
    {   /* a host: the frames of this line to a Bosman joiner before the line holds the match */
        Cpu saved = cpu;
        pitch2d_net_send();
        cpu = saved;
        pitch2d_line_shown();
    }
    if (!in_step || g_mem[match + MATCH_SPEED] != VERY_FAST) {
        o_006d7b00();
        pass_line(slot);
        return;
    }
    g_mem[match + MATCH_SPEED] = FASTEST;
    o_006d7b00();
    g_mem[match + MATCH_SPEED] = VERY_FAST;
    pass_line(slot);
}
