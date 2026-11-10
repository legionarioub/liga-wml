/* The engine's fit of a player in a position and the attributes of each role (engine_fit.h).
 *
 * Fit, MATCH_PLAYER::calc_ratings 0x6eecb0 (docs/research/2026-11-07-tactic-engine-rules.md, 2.2): with
 * L1(r) = trunc(-1.5 (20 - r)) and L2(r) = trunc(-0.75 (20 - r)),
 *   line of pos: GK 2g - 40 with g = 20 above 15 else trunc(0.75 GK + 5) (0x6eecbe); SW, D, F their rating
 *     (0x6eed29, 0x6eed5c, 0x6ef070); DM centre DM; DM wide WB when sec is wide DM..F, D when sec is wide
 *     D or SW, else DM (0x6eede8); M max(M, AM - 5) (0x6eef53); AM wide AM (0x6ef04a); AM centre
 *     trunc(-1.5 (20.5 - 0.05 AM X)), X = F or the free role rating with free role Yes (0x6eefd5);
 *   side of pos: L Left - 20, CL max(Centre, Left / 2) - 20, C Centre - 20, CR max(Centre, Right / 2) - 20,
 *     R Right - 20 (0x6ef099..0x6ef184);
 *   sec, when sec != pos: L2 of its line rating (no wide DM or AM centre rule) (0x6ef1df..0x6ef437);
 *   sec side, always: trunc(v / 2) - 10 (0x6ef4d6..0x6ef5ab);
 *   then fit = trunc(fit (1.079 - 0.0395 Versatility)) (0x6ef5af).
 * Player data: ratings +0x0f GK, +0x10 SW, +0x11 D, +0x12 DM, +0x13 M, +0x14 AM, +0x15 F, +0x16 WB,
 * +0x17 Right, +0x18 Left, +0x19 Centre, +0x1a free role; +0x42 Versatility. */
#include "win.h"
#include "engine_fit.h"

#include <math.h>
#include <stdio.h>
#include <string.h>

enum { R_GK = 0x0f, R_SW, R_D, R_DM, R_M, R_AM, R_F, R_WB, R_RIGHT, R_LEFT, R_CENTRE, R_FREE };
#define VERSATILITY 0x42u

/* pd = ENGINE_FIT_LOCAL + k reads row k of engine_fit_local (a player row from a save file, net_focus.c), not the game's memory. */
uint8_t engine_fit_local[ENGINE_FIT_LOCAL_ROWS][70];
static int rating(uint32_t pd, int at)
{
    if (pd >= ENGINE_FIT_LOCAL && pd < ENGINE_FIT_LOCAL + ENGINE_FIT_LOCAL_ROWS)
        return at >= 0 && at < 70 ? engine_fit_local[pd - ENGINE_FIT_LOCAL][at] : 0;
    return (int)rd8(g_mem, pd + (uint32_t)at);
}
static int tr(double v) { return (int)v; }                 /* toward zero, as the game's 0x945640 */
static int l1(int r) { return tr(-1.5 * (20 - r)); }
static int l2(int r) { return tr(-0.75 * (20 - r)); }
static int wide(uint16_t c) { return (c & 0x880) != 0; }

static int side_rating(uint32_t pd, uint16_t c)
{
    if (c & 0x80) return rating(pd, R_LEFT);
    if (c & 0x800) return rating(pd, R_RIGHT);
    int centre = rating(pd, R_CENTRE);
    if (c & 0x100) { int h = rating(pd, R_LEFT) / 2; return centre > h ? centre : h; }
    if (c & 0x400) { int h = rating(pd, R_RIGHT) / 2; return centre > h ? centre : h; }
    if (c & 0x200) return centre;
    return 20;
}

static const char *side_name(uint16_t c)
{
    return (c & 0x80) ? "esquerdo" : (c & 0x800) ? "direito" : (c & 0x100) ? "centro-esquerda"
         : (c & 0x400) ? "centro-direita" : "centro";
}

const char *engine_position_name(uint16_t c)
{
    static char out[48];
    const char *s = (c & 0x80) ? " Esq." : (c & 0x800) ? " Dir." : (c & 0x100) ? " (C-E)" : (c & 0x400) ? " (C-D)" : "";
    if (c & 1) return "Goleiro";
    const char *line = (c & 2) ? "L\xed""bero" : (c & 4) ? (wide(c) ? "Lateral" : "Zagueiro")
                     : (c & 8) ? (wide(c) ? "Ala" : "Volante") : (c & 0x10) ? "Meia"
                     : (c & 0x20) ? (wide(c) ? "Ponta" : "Meia-atacante") : (c & 0x40) ? "Atacante" : "?";
    snprintf(out, sizeof out, "%s%s", line, s);
    return out;
}

__attribute__((unused)) static void add(char *why, size_t size, const char *fmt, int a, int b, int c)
{
    if (!why) return;
    size_t n = strlen(why);
    if (n + 2 >= size) return;
    snprintf(why + n, size - n, fmt, a, b, c);
}

/* The rating that the line of a code uses in the secondary part (and the primary for SW, D, M, F). */
static int line_rating(uint32_t pd, uint16_t c, const char **what)
{
    if (c & 2) { *what = "L\xed""bero"; return rating(pd, R_SW); }
    if (c & 4) { *what = "Defesa"; return rating(pd, R_D); }
    if (c & 8) { *what = "Volante"; return rating(pd, R_DM); }
    if (c & 0x10) {
        int m = rating(pd, R_M), am = rating(pd, R_AM) - 5;
        *what = "Meio-campo";
        return m > am ? m : am;
    }
    if (c & 0x20) { *what = "Meia-atacante"; return rating(pd, R_AM); }
    if (c & 0x40) { *what = "Atacante"; return rating(pd, R_F); }
    *what = "?";
    return 20;
}

int engine_fit(uint32_t pd, uint16_t pos, uint16_t sec, int free_role, char *why, size_t size)
{
    if (why && size) why[0] = 0;
    if (!pd || !pos) return 0;
    int fit = 0, t;
    const char *what;
    if (pos & 1) {
        int gk = rating(pd, R_GK), g = gk > 15 ? 20 : tr(0.75 * gk + 5);
        t = 2 * g - 40;
        if (t) add(why, size, "Goleiro %d/20 (%d)\n", gk, t, 0);
        fit += t;
    } else {
        if ((pos & 8) && wide(pos)) {
            int r;
            if (sec && wide(sec) && (sec & 0x78)) r = rating(pd, R_WB), what = "Ala";
            else if (sec && wide(sec) && (sec & 6)) r = rating(pd, R_D), what = "Defesa";
            else r = rating(pd, R_DM), what = "Volante";
            t = l1(r);
            if (t && why) { size_t n = strlen(why); snprintf(why + n, size - n, "%s %d/20 (%d)\n", what, r, t); }
        } else if ((pos & 0x20) && !wide(pos)) {
            int am = rating(pd, R_AM), x = free_role ? rating(pd, R_FREE) : rating(pd, R_F);
            t = tr(-1.5 * (20.5 - 0.05 * am * x));
            if (t && why) {
                size_t n = strlen(why);
                snprintf(why + n, size - n, "Meia-atacante central: o motor usa MA x %s (%d x %d) (%d)\n",
                         free_role ? "Livre" : "Atacante", am, x, t);
            }
        } else {
            int r = (pos & 0x20) ? rating(pd, R_AM) : line_rating(pd, pos, &what);
            if (pos & 0x20) what = "Meia-atacante";
            t = l1(r);
            if (t && why) { size_t n = strlen(why); snprintf(why + n, size - n, "%s %d/20 (%d)\n", what, r, t); }
        }
        fit += t;
        int s = side_rating(pd, pos);
        t = s - 20;
        if (t && why) { size_t n = strlen(why); snprintf(why + n, size - n, "Lado %s %d/20 (%d)\n", side_name(pos), s, t); }
        fit += t;
    }
    if (sec && !(sec & 1)) {
        if (sec != pos) {
            int r = line_rating(pd, sec, &what);
            t = l2(r);
            if (t && why) {
                size_t n = strlen(why);
                snprintf(why + n, size - n, "Na outra fase vira %s: %s %d/20 (%d)\n", engine_position_name(sec), what, r, t);
            }
            fit += t;
        }
        int s = side_rating(pd, sec);
        t = s / 2 - 10;
        if (t && why) {
            size_t n = strlen(why);
            snprintf(why + n, size - n, "Lado %s na outra fase %d/20 (%d)\n", side_name(sec), s, t);
        }
        fit += t;
    }
    int v = rating(pd, (int)VERSATILITY);
    int scaled = tr(fit * (1.079 - 0.0395 * v));
    if (scaled < 0 && why) {
        size_t n = strlen(why);
        snprintf(why + n, size - n, "Penalidade total %d (versatilidade %d)\n", scaled, v);
    }
    return scaled;
}

int engine_role(uint16_t pos, uint16_t sec)
{
    (void)sec;
    if (pos & 1) return EF_ROLE_GK;
    if (pos & 2) return EF_ROLE_DC;
    if (pos & 4) return wide(pos) ? EF_ROLE_DLR : EF_ROLE_DC;
    if (pos & 8) return wide(pos) ? EF_ROLE_WB : EF_ROLE_DMC;
    if (pos & 0x10) return wide(pos) ? EF_ROLE_MLR : EF_ROLE_MC;
    if (pos & 0x20) return wide(pos) ? EF_ROLE_AMLR : EF_ROLE_AMC;
    return EF_ROLE_FC;
}

/* The game's attribute numbers (picker.c). */
enum { ACCELERATION = 1, AGGRESSION, AGILITY, ANTICIPATION, BALANCE, BRAVERY, CREATIVITY, CROSSING,
       DECISIONS, DETERMINATION, DRIBBLING, FINISHING, FLAIR, HANDLING, HEADING, INFLUENCE, JUMPING,
       LONG_SHOTS, MARKING, OFF_THE_BALL, PACE, PASSING, POSITIONING, REFLEXES, SET_PIECES, STAMINA,
       STRENGTH, TACKLING, TEAMWORK, TECHNIQUE, WORK_RATE };

/* The attributes the engine's ratings use for each role, most weight first
 * (docs/research/2026-11-07-attributes-per-position.md). Creativity is the engine's Vision. */
static const uint8_t role_attributes[EF_ROLES][10] = {
    [EF_ROLE_GK] = {JUMPING, AGILITY, BRAVERY, HANDLING, REFLEXES, DECISIONS, POSITIONING, ANTICIPATION},
    [EF_ROLE_DC] = {JUMPING, TACKLING, POSITIONING, MARKING, STRENGTH, HEADING, DECISIONS, WORK_RATE, ANTICIPATION},
    [EF_ROLE_DLR] = {TACKLING, JUMPING, POSITIONING, MARKING, PACE, ACCELERATION, CROSSING, STRENGTH, WORK_RATE},
    [EF_ROLE_WB] = {PACE, ACCELERATION, TECHNIQUE, CROSSING, TACKLING, WORK_RATE, STAMINA, POSITIONING, DRIBBLING},
    [EF_ROLE_DMC] = {TACKLING, POSITIONING, DECISIONS, WORK_RATE, PASSING, TECHNIQUE, ANTICIPATION, JUMPING, STRENGTH},
    [EF_ROLE_MC] = {TECHNIQUE, PASSING, CREATIVITY, DECISIONS, WORK_RATE, TEAMWORK, OFF_THE_BALL, STAMINA, TACKLING},
    [EF_ROLE_MLR] = {TECHNIQUE, PACE, ACCELERATION, CROSSING, DRIBBLING, PASSING, AGILITY, OFF_THE_BALL, STAMINA},
    [EF_ROLE_AMC] = {TECHNIQUE, FLAIR, CREATIVITY, PASSING, DECISIONS, OFF_THE_BALL, FINISHING, LONG_SHOTS, AGILITY},
    [EF_ROLE_AMLR] = {TECHNIQUE, PACE, ACCELERATION, CROSSING, DRIBBLING, OFF_THE_BALL, FLAIR, AGILITY, FINISHING},
    [EF_ROLE_FC] = {TECHNIQUE, JUMPING, OFF_THE_BALL, STRENGTH, FINISHING, HEADING, FLAIR, ANTICIPATION, PACE},
};

const uint8_t *engine_role_attributes(int role)
{
    return role >= 0 && role < EF_ROLES ? role_attributes[role] : role_attributes[EF_ROLE_MC];
}

uint16_t engine_best_position(uint32_t pd, int *fit)
{
    static const uint16_t lines[] = {0x2, 0x4, 0x8, 0x10, 0x20, 0x40};
    static const uint16_t sides[] = {0x200, 0x80, 0x800, 0x100, 0x400};
    uint16_t best = 1;
    int bf = engine_fit(pd, 1, 0, 0, NULL, 0), bscore = bf * 100 + rating(pd, R_GK);
    for (int s = 0; s < 5; s++)
        for (unsigned l = 0; l < sizeof lines / sizeof *lines; l++) {
            uint16_t c = (uint16_t)(lines[l] | sides[s]);
            if ((c & 2) && s) continue;                  /* the sweeper plays in the centre */
            const char *what;
            int f = engine_fit(pd, c, c, 0, NULL, 0);
            int score = f * 100 + line_rating(pd, c, &what) * 2 + side_rating(pd, c);
            if (score > bscore) { bscore = score; bf = f; best = c; }
        }
    if (fit) *fit = bf;
    return best;
}
