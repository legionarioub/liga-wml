/* The settings of the pure build (RECOMP_PURE, docs/research/2026-11-08-pure-build-plan.md section 3), in place
 * of win_read_settings of display.c: the screen is the exe's own 800x600 and network games are those of the
 * original (no Bosman join check). settings.txt in the user folder holds the host options only (sound,
 * sharp_picture, remember_window, save_folder; options.c with RECOMP_PURE). */
#include "win.h"
#include "options.h"

#include <stdio.h>

extern int nc_classic;

void win_read_settings(void)
{
    char path[1100];
    snprintf(path, sizeof path, "%s/settings.txt", win_user_dir);
    options_load(path);
    nc_classic = 1;
    rt_screen_w = 800;
    rt_screen_h = 600;
}
