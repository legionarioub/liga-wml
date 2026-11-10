/* The pure build (RECOMP_PURE, docs/research/2026-11-08-pure-build-plan.md section 4.3): the hooks that the kept
 * runtime files (user32.c) call into Bosman Edition features. The pure build leaves those files out, so each
 * hook here does nothing and answers "not active". Only win_cursor_shape does real work: the system cursor for
 * each cursor of the game (a copy of names.c's, which the pure build leaves out). */
#include "win.h"
#include "host.h"
#include "invite.h"

#include <SDL.h>

/* The cursors of the original (loader 0x5e2650): resource 0x65 normal, 0x67 over a widget with an action, 0x69
 * busy. The Windows cursors IDC_ARROW (0x7f00), IDC_IBEAM (0x7f01) and IDC_WAIT (0x7f02) are the fallbacks when a
 * resource does not load. LoadCursorA in user32.c gives the handle 0x30000 + resource id. */
int win_cursor_shape(uint32_t handle)
{
    switch (handle - 0x00030000u) {
    case 0x67: return SDL_SYSTEM_CURSOR_HAND;
    case 0x69: case 0x7f02: return SDL_SYSTEM_CURSOR_WAIT;
    case 0x7f01: return SDL_SYSTEM_CURSOR_IBEAM;
    default: return SDL_SYSTEM_CURSOR_ARROW;
    }
}

/* Overlays on the shown frame (clickable names, 2D view, tactic assistant, attribute focus): none. */
void names_after_poll(void) {}
void names_draw(struct SDL_Renderer *renderer) { (void)renderer; }
void names_draw_surface(struct SDL_Surface *s) { (void)s; }
#ifndef RECOMP_TOOLS   /* the tools build has tactic_assistant.c (its ring stays off: tactic_assistant = off) */
int tactic_assistant_active(void) { return 0; }
void tactic_assistant_draw(struct SDL_Renderer *renderer) { (void)renderer; }
void tactic_assistant_draw_surface(struct SDL_Surface *s) { (void)s; }
#endif
#ifndef RECOMP_TOOLS   /* the tools build draws it (net_focus.c) */
void attr_focus_draw(struct SDL_Renderer *renderer) { (void)renderer; }
void attr_focus_draw_surface(struct SDL_Surface *s) { (void)s; }
#endif
int pitch2d_active(void) { return 0; }
int pitch2d_on_match(void) { return 0; }
void pitch2d_toggle(void) {}
void pitch2d_test_tick(void) {}
void pitch2d_draw(struct SDL_Renderer *renderer) { (void)renderer; }
void pitch2d_draw_surface(struct SDL_Surface *s) { (void)s; }

/* The Bosman Edition Options box: none. */
void options_screen_after_poll(uint32_t ret, uint32_t display, uint32_t widget) { (void)ret, (void)display, (void)widget; }

/* The display report (a support file of Bosman Edition): none. */
void display_report_event(const char *what) { (void)what; }
int display_report_write(const char *when, char *path, size_t room, char **text)
{
    (void)when, (void)path, (void)room;
    if (text) *text = NULL;
    return 0;
}
void display_report_key(void) {}

/* Online play (invite links, cm0102:// links, the host's save before a quit): none. A window close ends the
 * program at once, as before. */
int host_link_take(char *out, size_t room) { (void)out, (void)room; return 0; }
void invite_open(const char *text) { (void)text; }
void invite_poll(void) {}
int net_session_defer_quit(void) { return 0; }
int net_session_screen_idle(void) { return 0; }
int net_session_quit_overdue(void) { return 0; }
