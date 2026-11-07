/* 2D match view: one moment of the match, as the view plays it (pitch2d.c).
 *
 * The real mode takes a frame from the engine after each tick (run_match_steps 0x6b98c0), a joiner of a
 * Bosman Edition host takes the host's frames from its match screen (pitch2d_net.c), and the commentary mode
 * makes frames from the lines (pitch2d_ghost.c). The view plays the frames one after the other: the dots run
 * from one frame's places to the next, a pass carries the ball from the old holder to the new one, a shot
 * carries it to the goal. */
#ifndef PITCH2D_FRAME_H
#define PITCH2D_FRAME_H

enum { P2_EV_NONE, P2_EV_SHOT, P2_EV_GOAL, P2_EV_SAVE, P2_EV_MISS, P2_EV_RESTART };

typedef struct {
    float col[2][11], row[2][11];    /* cell units: column 0..8 across, row 0..11 along (home attacks to row 11) */
    unsigned char on[2][11];         /* the slot has a player on the pitch */
    unsigned char num[2][11];        /* shirt numbers, 0: the slot number */
    char name[2][11][16];            /* the short names, "": not known */
    signed char hs, hi;              /* the holder: side and slot, -1 none */
    float bcol, brow, bh;            /* the ball when no one holds it, and its height */
    unsigned char ev;                /* P2_EV_* */
    unsigned char ev_side;           /* the side of the event (the shooting side) */
    unsigned tick;                   /* the engine tick of the frame (set by pitch2d_push*) */
} P2Frame;

void pitch2d_push(const P2Frame *f, unsigned tick);   /* an engine frame: waits until its line shows */
void pitch2d_release(unsigned tick);       /* the line of that tick shows: frames up to it may play */
void pitch2d_push_now(const P2Frame *f);   /* a frame made from a line: plays at once */
void pitch2d_line_shown(void);             /* a commentary line starts to show */
void pitch2d_event(int ev, int side);   /* a goal flash and the like, from the commentary */

#endif
