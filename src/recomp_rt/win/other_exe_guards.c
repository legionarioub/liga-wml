/* Guards for builds from another cm0102.exe (a mod made with RECOMP_ANY_EXE, such as GS Mod).
 *
 * HallOfFame::add_calendar_year_entry 0x5ef270 (thiscall, manager, score; ret 8) shows the assert box
 * "hall_of_fame.cpp 255" for a null manager (0x5ef27a..0x5ef2cf). Staff_Records::daily_update 0x86dda0 calls it
 * on the first day of a year (0x86de47). With a mod's data that can be a manager slot with no staff, and the box
 * stops the game at its start. A null manager adds nothing, so the guard returns 0 as the function's "not added". */
#include "win.h"

void o_005ef270(void);

RT_WRAP(005ef270, hall_of_fame_add_guard)
{
    if (rt_arg(0) == 0) {
        rt_ret_stdcall(0, 2);
        return;
    }
    o_005ef270();
}
