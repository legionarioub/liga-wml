/* 2D match view, approximate mode: for a human manager who joins a network game.
 *
 * In a network game only the host runs the match engine. A joiner's game only shows the screens that the
 * host sends (ScreenManager::run_network_client 0x7fdc00; docs/research/2026-10-27-network-code-reading.md,
 * section 8). So the joiner has no player cells to read. This mode reads the commentary line on the shown
 * screen instead, finds which match event it is from the game's own event texts (Data/events_*.cfg, every
 * language, because the host's language decides the text), and moves 22 dots and a ball in a simple model
 * of the play. The dots are an illustration of the commentary, not the engine's positions.
 *
 * Screen: the widgets of the shown Display (keys_display, the Display of the last input poll; widgets at
 * D + 0xba95e + i * 0x18c, the s16 count at D + 0x12e9a0, text inline at widget + 0x80, rect at +0x10..+0x1c;
 * docs/research/2026-10-13-input-inventory.md). The match screen is recognised by its commentary line (a
 * widget whose text is an event text) and the Match Overview tab by the two possession figures "NN%" low
 * on the panel. The team names are the two heading texts at the top.
 *
 * The mode only reads widgets. It never writes game memory and never sends anything to the host. */
#include "win.h"
#include "host.h"

#include <ctype.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <SDL.h>

extern uint32_t keys_display;

#define W_FIRST 0xba95eu
#define W_SIZE 0x18cu
#define W_COUNT 0x12e9a0u
#define W_RECT 0x10u
#define W_TEXT 0x80u

/* ---- event texts ---- */

enum {
    K_NONE, K_PLAY, K_RUN, K_ADVANCE, K_WIDE, K_BACK, K_CROSS, K_LONG, K_THROUGH, K_WIN_BALL, K_LOOSE,
    K_CLEAR, K_SHOT, K_SHOT_FAR, K_MISS, K_POST, K_SAVE, K_KEEPER_BALL, K_BLOCK, K_GOAL, K_PENALTY,
    K_CORNER, K_THROW, K_GOAL_KICK, K_FREE_KICK, K_FOUL, K_OFFSIDE, K_KICK_OFF, K_WHISTLE, K_CARD
};

typedef struct { char *text; unsigned char kind; } Template;
static Template *templates;
static int template_count, template_cap;

static int kind_of(const char *e)
{
    static const struct { const char *part; int kind; } map[] = {
        {"KICK_OFF", K_KICK_OFF}, {"FINAL_WHISTLE", K_WHISTLE}, {"HALF_TIME", K_WHISTLE}, {"FULL_TIME", K_WHISTLE},
        {"RESTART_CORNER", K_CORNER}, {"TAKE_CORNER", K_CORNER}, {"THROW_IN", K_THROW}, {"GOAL_KICK", K_GOAL_KICK},
        {"OFFSIDE", K_OFFSIDE}, {"PENALTY", K_PENALTY}, {"FREEKICK", K_FREE_KICK}, {"FREE_KICK", K_FREE_KICK},
        {"YELLOW", K_CARD}, {"SENT_OFF", K_CARD}, {"FOUL", K_FOUL}, {"HAND_BALL", K_FOUL},
        {"GOAL_SCORED", K_GOAL}, {"GOAL_ONE", K_GOAL}, {"GOAL_TWO", K_GOAL}, {"EQUALISER", K_GOAL},
        {"WINNING_GOAL", K_GOAL}, {"CLINCHING_GOAL", K_GOAL}, {"GOLDEN_GOAL", K_GOAL}, {"PULLED_ONE_BACK", K_GOAL},
        {"SHOT_GOAL", K_GOAL}, {"_GOAL_", K_GOAL}, {"HAT_TRICK", K_GOAL},
        {"HITS_POST", K_POST}, {"HITS_BAR", K_POST}, {"CLIPS_POST", K_POST}, {"CLIPS_BAR", K_POST},
        {"WIDE", K_MISS}, {"OVER", K_MISS}, {"MISSED", K_MISS},
        {"GOALIE_CATCH", K_SAVE}, {"GOALKEEPER", K_SAVE}, {"SAVE", K_SAVE}, {"SMOTHER", K_KEEPER_BALL},
        {"BLOCK_SHOT", K_BLOCK}, {"CLEARED_OFF_LINE", K_BLOCK}, {"BLOCKED_ON_LINE", K_BLOCK},
        {"SHOT_FROM_DISTANCE", K_SHOT_FAR}, {"SHOT_DISTANCE", K_SHOT_FAR}, {"SHOT", K_SHOT},
        {"INTERCEPT", K_WIN_BALL}, {"TACKLE", K_WIN_BALL}, {"OBSTRUCT", K_WIN_BALL}, {"WINS_JUMP", K_WIN_BALL},
        {"PICK_UP_FREE", K_WIN_BALL}, {"CLEAR", K_CLEAR}, {"LOOSE", K_LOOSE}, {"LOSE_CONTROL", K_LOOSE},
        {"CROSS", K_CROSS}, {"BYLINE", K_WIDE}, {"TAKES_BALL_TO", K_WIDE}, {"CUTS_INSIDE", K_ADVANCE},
        {"BRINGS_BALL_INTO_AREA", K_ADVANCE}, {"CLEAN_THROUGH", K_THROUGH}, {"RUN_ONTO", K_THROUGH},
        {"THROUGH", K_THROUGH}, {"LONG", K_LONG}, {"CHIP", K_LONG}, {"FORCED_BACK", K_BACK},
        {"CROSSES_HALFWAY", K_ADVANCE}, {"RUN", K_RUN}, {"TAKE_ON", K_RUN}, {"TURN", K_RUN}, {"FINDS_A_GAP", K_RUN},
        {"PASS", K_PLAY}, {"HEAD", K_PLAY}, {"WAIT", K_PLAY}, {"TOUCH", K_PLAY},
    };
    for (size_t i = 0; i < sizeof map / sizeof *map; i++)
        if (strstr(e, map[i].part)) return map[i].kind;
    return K_NONE;
}

static void add_template(const char *text, int kind)
{
    if (kind == K_NONE || !*text) return;
    int literal = 0, depth = 0;            /* a text that is mostly names would match any line */
    for (const char *p = text; *p; p++) {
        if (*p == '<') depth = 1; else if (*p == '>') depth = 0; else if (!depth && *p != ' ') literal++;
    }
    if (literal < 6) return;
    if (template_count == template_cap) {
        template_cap = template_cap ? template_cap * 2 : 4096;
        templates = realloc(templates, sizeof *templates * (size_t)template_cap);
        if (!templates) { template_count = template_cap = 0; return; }
    }
    templates[template_count].text = strdup(text);
    templates[template_count++].kind = (unsigned char)kind;
}

static void load_file(const char *path)
{
    FILE *f = host_fopen(path, "rb");
    if (!f) return;
    char line[1024];
    int kind = K_NONE;
    while (fgets(line, sizeof line, f)) {
        size_t n = strlen(line);
        while (n && (line[n - 1] == '\n' || line[n - 1] == '\r')) line[--n] = 0;
        if (!strncmp(line, "# EVENT_", 8)) kind = kind_of(line + 8);
        else if (line[0] == 'G' && line[1] == ' ') {
            /* "first line|second line": the screen shows them one after the other */
            char *bar = strchr(line + 2, '|');
            if (bar) { *bar = 0; add_template(bar + 1, kind); }
            add_template(line + 2, kind);
        }
    }
    fclose(f);
}

static void load_templates(void)
{
    static const char *langs[] = {"eng", "por", "spa", "ita", "fra", "ger", "ned", "dan", "nor", "swe"};
    for (size_t i = 0; i < sizeof langs / sizeof *langs; i++) {
        char path[1200];
        snprintf(path, sizeof path, "%s/Data/events_%s.cfg", win_game_dir, langs[i]);
        load_file(path);
    }
    fprintf(stderr, "recomp: pitch2d ghost: %d event texts\n", template_count);
}

/* Matches text against a template with placeholders <..>, each one or more characters. The first two
 * person placeholders (<p1>, <p2>) and the team (<t>) are copied out. */
typedef struct { char p1[64], p2[64], team[64]; } Caps;

static int match_at(const char *t, const char *s, Caps *c)
{
    while (*t) {
        if (*t == '<') {
            const char *end = strchr(t, '>');
            if (!end) return 0;
            char name[8] = {0};
            size_t len = (size_t)(end - t - 1);
            if (len < sizeof name) memcpy(name, t + 1, len);
            const char *rest = end + 1;
            /* the shortest capture that lets the rest match */
            for (const char *e = s + 1; *(e - 1); e++) {
                if (match_at(rest, e, c)) {
                    char *dst = !strcmp(name, "p1") ? c->p1 : !strcmp(name, "p2") ? c->p2
                              : (!strcmp(name, "t") || !strcmp(name, "t1")) ? c->team : NULL;
                    if (dst) {
                        size_t m = (size_t)(e - s);
                        if (m > 63) m = 63;
                        memcpy(dst, s, m);
                        dst[m] = 0;
                    }
                    return 1;
                }
                if (!*e) break;
            }
            return 0;
        }
        if (tolower((unsigned char)*t) != tolower((unsigned char)*s)) return 0;
        t++, s++;
    }
    /* the screen may add punctuation at the end */
    while (*s == ' ' || *s == '.' || *s == '!') s++;
    return *s == 0;
}

static int classify(const char *text, Caps *c)
{
    if (!templates) load_templates();
    size_t n = strlen(text);
    if (n < 4 || n > 250) return K_NONE;
    for (int i = 0; i < template_count; i++) {
        const char *t = templates[i].text;
        /* quick test: the first literal characters */
        if (t[0] != '<' && tolower((unsigned char)t[0]) != tolower((unsigned char)text[0])) continue;
        memset(c, 0, sizeof *c);
        if (match_at(t, text, c)) return templates[i].kind;
    }
    return K_NONE;
}

/* ---- the model ---- */

/* Coordinates: x along the pitch 0 (home goal) .. 1 (away goal), y across 0..1. Home attacks to x = 1. */
static const float shape[11][2] = {
    {0.04f, 0.50f}, {0.20f, 0.15f}, {0.18f, 0.38f}, {0.18f, 0.62f}, {0.20f, 0.85f},
    {0.40f, 0.15f}, {0.38f, 0.40f}, {0.38f, 0.60f}, {0.40f, 0.85f}, {0.58f, 0.40f}, {0.58f, 0.62f},
};

static struct {
    int on;                       /* a match screen with commentary is shown */
    int overview;                 /* and its Match Overview panel */
    char line[256];               /* the last commentary line */
    char team[2][64];
    int side;                     /* the side on the ball */
    float bx, by;                 /* the ball's target */
    int holder;                   /* the player on the ball, -1 none */
    int restart;                  /* 1: a set piece, players hold their places */
    uint64_t last_line;
    struct { char name[48]; int side; } known[64];
    int known_count;
    unsigned rnd;
} g = {.side = 0, .bx = 0.5f, .by = 0.5f, .holder = -1, .rnd = 12345};

static float frand(void)
{
    g.rnd = g.rnd * 1103515245u + 12345u;
    return (float)((g.rnd >> 8) & 0xffff) / 65535.0f;
}

static int name_side(const char *name)
{
    for (int i = 0; i < g.known_count; i++)
        if (!strcmp(g.known[i].name, name)) return g.known[i].side;
    return -1;
}

static void learn(const char *name, int side)
{
    if (!*name || side < 0) return;
    for (int i = 0; i < g.known_count; i++)
        if (!strcmp(g.known[i].name, name)) { g.known[i].side = side; return; }
    int i = g.known_count < 64 ? g.known_count++ : (int)(g.rnd % 64);
    snprintf(g.known[i].name, sizeof g.known[i].name, "%s", name);
    g.known[i].side = side;
}

static int team_side(const char *team)
{
    if (!*team) return -1;
    for (int s = 0; s < 2; s++)
        if (g.team[s][0] && (strstr(g.team[s], team) || strstr(team, g.team[s]))) return s;
    return -1;
}

/* Forward for the side on the ball: +1 for home, -1 for away. */
static float fwd(int side) { return side == 0 ? 1.0f : -1.0f; }
static float clampf(float v, float a, float b) { return v < a ? a : v > b ? b : v; }

static void place_ball(float x, float y) { g.bx = clampf(x, 0.0f, 1.0f); g.by = clampf(y, 0.0f, 1.0f); }

/* The player of side s nearest to the ball in the model's shape. */
static int nearest(int s);

static void event(int kind, Caps *c)
{
    int s = g.side;
    int ts = team_side(c->team), ps = name_side(c->p1);
    float f;
    g.restart = 0;
    switch (kind) {
    case K_KICK_OFF:
        if (ts >= 0) s = ts;
        place_ball(0.5f, 0.5f); g.restart = 1; break;
    case K_WHISTLE:
        place_ball(0.5f, 0.5f); g.holder = -1; g.restart = 1; return;
    case K_PLAY: case K_RUN:
        if (ps >= 0) s = ps;
        f = kind == K_RUN ? 0.06f + 0.08f * frand() : -0.02f + 0.10f * frand();
        place_ball(g.bx + fwd(s) * f, g.by + (frand() - 0.5f) * 0.35f); break;
    case K_ADVANCE: case K_THROUGH:
        if (ps >= 0) s = ps;
        place_ball(g.bx + fwd(s) * (0.12f + 0.12f * frand()), 0.3f + 0.4f * frand()); break;
    case K_LONG:
        if (ps >= 0) s = ps;
        place_ball(g.bx + fwd(s) * (0.2f + 0.15f * frand()), frand()); break;
    case K_WIDE:
        if (ps >= 0) s = ps;
        place_ball(g.bx + fwd(s) * 0.1f, g.by < 0.5f ? 0.06f : 0.94f); break;
    case K_BACK:
        if (ps >= 0) s = ps;
        place_ball(g.bx - fwd(s) * 0.1f, g.by); break;
    case K_CROSS:
        if (ps >= 0) s = ps;
        place_ball(s == 0 ? 0.9f : 0.1f, 0.4f + 0.2f * frand()); break;
    case K_WIN_BALL: case K_CLEAR:
        if (ps >= 0) s = ps; else s = !g.side;
        if (kind == K_CLEAR) place_ball(g.bx + fwd(s) * (0.2f + 0.2f * frand()), frand());
        break;
    case K_LOOSE: g.holder = -1; return;
    case K_SHOT: case K_SHOT_FAR:
        if (ps >= 0) s = ps;
        if (kind == K_SHOT && fabsf(g.bx - (s == 0 ? 1.0f : 0.0f)) > 0.2f)
            place_ball(s == 0 ? 0.85f : 0.15f, 0.35f + 0.3f * frand());
        else if (kind == K_SHOT_FAR) place_ball(s == 0 ? 0.72f : 0.28f, 0.3f + 0.4f * frand());
        learn(c->p1, s);
        g.side = s;
        g.holder = -1;
        place_ball(s == 0 ? 0.99f : 0.01f, 0.45f + 0.1f * frand());       /* the ball flies at goal */
        return;
    case K_MISS: case K_GOAL_KICK:
        s = (ts >= 0 && kind == K_GOAL_KICK) ? ts : !g.side;
        place_ball(s == 0 ? 0.05f : 0.95f, 0.5f); g.restart = 1; break;
    case K_POST: place_ball(g.side == 0 ? 0.97f : 0.03f, frand() < 0.5f ? 0.44f : 0.56f); g.holder = -1; return;
    case K_SAVE: case K_KEEPER_BALL:
        s = !g.side; place_ball(s == 0 ? 0.04f : 0.96f, 0.5f); break;
    case K_BLOCK: s = !g.side; place_ball(g.bx - fwd(g.side) * 0.05f, g.by); break;
    case K_GOAL:
        if (ts >= 0) s = ts; else if (ps >= 0) s = ps;
        learn(c->p1, s);
        g.side = !s; g.holder = -1; g.restart = 1;
        place_ball(s == 0 ? 1.0f : 0.0f, 0.5f);
        return;
    case K_PENALTY:
        if (ts >= 0) s = ts;
        place_ball(s == 0 ? 0.89f : 0.11f, 0.5f); g.restart = 1; break;
    case K_CORNER:
        if (ts >= 0) s = ts; else if (ps >= 0) s = ps;
        place_ball(s == 0 ? 1.0f : 0.0f, g.by < 0.5f ? 0.0f : 1.0f); g.restart = 1; break;
    case K_THROW:
        if (ts >= 0) s = ts; else if (ps >= 0) s = ps;
        place_ball(g.bx, g.by < 0.5f ? 0.0f : 1.0f); g.restart = 1; break;
    case K_FREE_KICK: case K_OFFSIDE:
        if (ts >= 0) s = ts; else if (kind == K_OFFSIDE) s = !g.side;
        g.restart = 1; break;
    case K_FOUL:
        if (ps >= 0) s = !ps; else s = !g.side;     /* the fouled side gets the ball */
        g.restart = 1; break;
    case K_CARD: return;
    default: return;
    }
    g.side = s;
    learn(c->p1, s);
    if (*c->p2 && (kind == K_PLAY || kind == K_LONG || kind == K_THROUGH || kind == K_CROSS)) learn(c->p2, s);
    g.holder = nearest(s);
}

/* ---- positions ---- */

static float ux[2][11], uy[2][11];      /* the model's places, 0..1 */

static void layout(void)
{
    /* Each side shifts with the ball: up the pitch when it has the ball, back and narrow when not. */
    for (int s = 0; s < 2; s++) {
        int attack = s == g.side;
        for (int i = 0; i < 11; i++) {
            float x = shape[i][0], y = shape[i][1];
            float bx = s == 0 ? g.bx : 1.0f - g.bx, by = s == 0 ? g.by : 1.0f - g.by;  /* in the side's own view */
            if (i > 0) {
                x += (bx - 0.45f) * (attack ? 0.55f : 0.45f) + (attack ? 0.06f : -0.04f);
                y += (by - 0.5f) * 0.35f;
                y = 0.5f + (y - 0.5f) * (attack ? 1.05f : 0.85f);
            } else {
                x += (bx - 0.5f) * 0.08f;
                y += (by - 0.5f) * 0.25f;
            }
            x = clampf(x, 0.02f, 0.98f); y = clampf(y, 0.04f, 0.96f);
            ux[s][i] = s == 0 ? x : 1.0f - x;
            uy[s][i] = s == 0 ? y : 1.0f - y;
        }
    }
    if (g.holder >= 0) { ux[g.side][g.holder] = g.bx; uy[g.side][g.holder] = g.by; }
}

static int nearest(int s)
{
    int best = -1;
    float bd = 9;
    layout();
    for (int i = 1; i < 11; i++) {
        float d = (ux[s][i] - g.bx) * (ux[s][i] - g.bx) + (uy[s][i] - g.by) * (uy[s][i] - g.by);
        if (d < bd) { bd = d; best = i; }
    }
    if (g.bx < 0.08f || g.bx > 0.92f) {
        float gx = ux[s][0];
        if ((gx < 0.5f) == (g.bx < 0.5f) && fabsf(g.by - 0.5f) < 0.2f) best = 0;
    }
    return best;
}

/* ---- the screen ---- */

static uint32_t widget(uint32_t d, int i) { return d + W_FIRST + (uint32_t)i * W_SIZE; }

static int is_percent(const char *t)
{
    int n = 0;
    while (isdigit((unsigned char)t[n])) n++;
    return n >= 1 && n <= 3 && t[n] == '%' && t[n + 1] == 0;
}

/* Reads the shown screen. Returns 1 while it is a match screen with commentary.
 * The commentary widget is found by its text: a widget whose text changes to an event text. Its place on
 * the screen does not matter, so a host in classic or widescreen mode, or with a mod's layout, works. */
void pitch2d_set_line(const char *text, int side);
static int ghost_line_widget = -1;

int pitch2d_ghost_tick(void)
{
    static uint32_t hashes[3000];
    static uint32_t last_display;
    static int line_widget = -1;
    static uint64_t last_event;
    uint32_t d = keys_display;
    if (!d) { g.on = 0; return 0; }
    int n = (int16_t)rd16(g_mem, d + W_COUNT);
    if (n <= 0 || n > 3000) { g.on = 0; return 0; }
    if (d != last_display) { memset(hashes, 0, sizeof hashes); last_display = d; line_widget = -1; }
    int sh = (int)rt_screen_h;
    int percents = 0, hx[2] = {100000, -1};
    char heads[2][64] = {{0}, {0}};
    for (int i = 0; i < n; i++) {
        uint32_t w = widget(d, i);
        const char *t = (const char *)g_mem + w + W_TEXT;
        if (memchr(t, 0, 256) == NULL) continue;
        uint32_t hsh = 2166136261u;
        for (const char *p = t; *p; p++) hsh = (hsh ^ (uint8_t)*p) * 16777619u;
        int changed = hashes[i] != hsh;
        hashes[i] = hsh;
        if (!t[0]) { if (i == line_widget && changed) line_widget = -1; continue; }
        int x1 = (int)rd32(g_mem, w + W_RECT), y1 = (int)rd32(g_mem, w + W_RECT + 4);
        int y2 = (int)rd32(g_mem, w + W_RECT + 12);
        if (is_percent(t) && y1 > sh / 2) percents++;
        if (y2 < sh * 13 / 100 && x1 > (int)rt_screen_w / 9 && strlen(t) > 2 && !isdigit((unsigned char)t[0])) {
            if (x1 < hx[0]) { hx[0] = x1; snprintf(heads[0], 64, "%s", t); }
            if (x1 > hx[1]) { hx[1] = x1; snprintf(heads[1], 64, "%s", t); }
        }
        if (!changed || strlen(t) < 4) continue;
        Caps c;
        int kind = (i == line_widget || line_widget < 0) ? classify(t, &c) : K_NONE;
        if (getenv("RECOMP_PITCH2D_LOG") && (kind != K_NONE || i == line_widget))
            fprintf(stderr, "recomp: pitch2d ghost widget %d [%s] kind %d p1 [%s] team [%s]\n", i, t, kind, c.p1, c.team);
        if (kind == K_NONE && i != line_widget) continue;
        line_widget = i;
        ghost_line_widget = i;
        last_event = SDL_GetTicks64();
        if (!g.on) { memset(g.known, 0, sizeof g.known); g.known_count = 0; }
        g.on = 1;
        snprintf(g.team[0], 64, "%s", heads[0]);
        snprintf(g.team[1], 64, "%s", heads[1]);
        if (kind != K_NONE) event(kind, &c);
        pitch2d_set_line(t, g.side);
    }
    /* The match screen is gone when the commentary widget is gone and no line came for a while. */
    if (g.on && line_widget < 0 && SDL_GetTicks64() - last_event > 20000) g.on = 0;
    g.overview = percents >= 2;
    return g.on;
}

int pitch2d_ghost_line_widget(void) { return g.on ? ghost_line_widget : -1; }

int pitch2d_ghost_visible(void) { return g.on && g.overview; }

/* The model's places in cell units of the real view: column 0..8 across, row 0..11 along. */
void pitch2d_ghost_places(float col[2][11], float row[2][11], int *holder_side, int *holder, float *ball_col,
                          float *ball_row)
{
    layout();
    for (int s = 0; s < 2; s++)
        for (int i = 0; i < 11; i++) {
            row[s][i] = ux[s][i] * 12.0f - 0.5f;
            col[s][i] = uy[s][i] * 9.0f - 0.5f;
        }
    *holder_side = g.side;
    *holder = g.holder;
    *ball_row = g.bx * 12.0f - 0.5f;
    *ball_col = g.by * 9.0f - 0.5f;
}
