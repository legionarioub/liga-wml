/* The tools build (RECOMP_TOOLS): the player profile's engine focus on any screen this program draws, also as a
 * joiner of a network game whose host is another program (the original GS Mod). In a network game the host builds
 * every screen and the joiner only replays it (docs/research/2026-10-19-easy-network-play-plan.md: the client loop
 * 0x7fdc00 applies the host's packets with 0x564080), so the joiner has no player data in memory. The data comes
 * from a saved game on this computer instead: the newest .sav of the game folder and of the save folder that holds
 * the player of the shown profile (the host loaded the same save). Position ratings and Versatility, the only data
 * the focus needs, change little in a session.
 *
 * At each screen draw (Display::draw_screen 0x55f300, thiscall Display) the runtime reads the screen's widgets
 * (Display + 0xba95e, 0x18c bytes each, count at Display + 0x12e9a0; text +0x80, text colour +0x78, rect
 * +0x10..+0x1c, column +0x20, row +0x24, area +0x7a; display.cpp inventory, 0x55f990). A profile is a screen with
 * the attribute names of the game's language (0x5428a0) and a line with the date of birth "d.m.yy". The player is
 * the person of the save with that date of birth whose name is on the screen. Then:
 * The staff row's player data id is at +0x61 (table 10, rows of 70 bytes, the layout of the player data in memory).
 * - the value of each attribute that the match engine uses for the player's best position (engine_fit.c) gets the
 *   green text colour, as attr_focus.c does in Bosman Edition (the value is the widget in the next column of the
 *   same area and row);
 * - the positions line gets, at its right, the positions with no engine penalty ("100%: ..."), or the best
 *   position and its penalty.
 * Nothing goes to the host: the colours change only in this program's copy of the screen. */
#include "win.h"
#include "options.h"
#include "engine_fit.h"

#include <SDL.h>
#include <ctype.h>
#include <dirent.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/stat.h>

void p2_text(SDL_Surface *s, int x, int y, const char *t, int big, int r, int g, int b);
int p2_text_width(const char *t, int big);
int p2_text_height(int big);
const char *win_save_folder(void);

#define ATTRIBUTE_NAME 0x5428a0u
#define SCRATCH (0xde1f64u + 1200u)
#define W_BASE 0xba95eu
#define W_SIZE 0x18cu
#define W_COUNT 0x12e9a0u
#define GREEN_565 0x2fe5u        /* (40, 255, 40), as attr_focus.c */

static int logging(void)
{
    static int on = -1;
    if (on < 0) { const char *v = getenv("RECOMP_FOCUS_LOG"); on = v ? atoi(v) : 0; }
    return on;
}

/* ---------- a saved game's people: staff (table 6), players (table 10), names (13, 14, 15) ---------- */

typedef struct {
    char path[1100];
    time_t mtime;
    int loaded, ok;
    uint8_t *staff, *players, *names[3];     /* the members, decoded */
    long staff_off, staff_n, pl_off, pl_n, nm_off[3], nm_n[3];
} Save;

static Save saves[16];
static int nsaves, scanned;

static uint32_t u32(const uint8_t *p) { return (uint32_t)p[0] | (uint32_t)p[1] << 8 | (uint32_t)p[2] << 16 | (uint32_t)p[3] << 24; }

/* A member of the .sav (tools/save/savfile.py): header 0x416ec bytes (version, ?, count, then 1000 entries of 0x10c:
 * offset, size, name[260]); version 2 and 4 are byte-run coded (a byte below 0x81 is itself, b >= 0x81 repeats the
 * next byte b - 0x80 times). */
static uint8_t *member(FILE *f, const uint8_t *hdr, const char *name, long *size)
{
    uint32_t version = u32(hdr), count = u32(hdr + 8);
    for (uint32_t i = 0; i < count && i < 1000; i++) {
        const uint8_t *e = hdr + 12 + i * 0x10c;
        if (strncasecmp((const char *)e + 8, name, 260)) continue;
        uint32_t off = u32(e), n = u32(e + 4);
        uint8_t *out = malloc(n ? n : 1);
        if (!out || fseek(f, (long)off, SEEK_SET)) { free(out); return NULL; }
        if (version == 2 || version == 4) {
            uint32_t got = 0;
            int c;
            while (got < n && (c = getc(f)) != EOF) {
                if (c < 0x81) out[got++] = (uint8_t)c;
                else {
                    int v = getc(f);
                    if (v == EOF) break;
                    for (int k = 0; k < c - 0x80 && got < n; k++) out[got++] = (uint8_t)v;
                }
            }
            if (got < n) { free(out); return NULL; }
        } else if (fread(out, 1, n, f) != n) { free(out); return NULL; }
        *size = (long)n;
        return out;
    }
    return NULL;
}

static void load(Save *s)
{
    s->loaded = 1;
    FILE *f = fopen(s->path, "rb");
    if (!f) return;
    uint8_t *hdr = malloc(0x416ec);
    long isz = 0;
    uint8_t *idx = NULL;
    if (hdr && fread(hdr, 1, 0x416ec, f) == 0x416ec) idx = member(f, hdr, "index.dat", &isz);
    if (!idx) { fclose(f); free(hdr); return; }
    /* index.dat: 8 bytes, then rows of 67: file name[51], table id, count, offset, version */
    static const int tids[5] = {6, 10, 13, 14, 15};
    static const int sizes[5] = {110, 70, 60, 60, 60};
    char files[5][52] = {{0}};
    long cnt[5] = {0}, off[5] = {0};
    for (long i = 8; i + 67 <= isz; i += 67) {
        int tid = (int)u32(idx + i + 51);
        for (int k = 0; k < 5; k++)
            if (tid == tids[k]) {
                memcpy(files[k], idx + i, 51);
                cnt[k] = (long)(int32_t)u32(idx + i + 55);
                off[k] = (long)(int32_t)u32(idx + i + 59);
            }
    }
    free(idx);
    uint8_t *data[5] = {0};
    long dsz[5] = {0};
    for (int k = 0; k < 5; k++) {
        if (!files[k][0]) goto done;
        for (int j = 0; j < k; j++)
            if (!strcasecmp(files[j], files[k])) data[k] = data[j], dsz[k] = dsz[j];
        if (!data[k]) data[k] = member(f, hdr, files[k], &dsz[k]);
        if (!data[k] || cnt[k] < 0 || off[k] < 0 || off[k] + cnt[k] * sizes[k] > dsz[k]) goto done;
    }
    s->staff = data[0], s->staff_off = off[0], s->staff_n = cnt[0];
    s->players = data[1], s->pl_off = off[1], s->pl_n = cnt[1];
    for (int k = 0; k < 3; k++) s->names[k] = data[2 + k], s->nm_off[k] = off[2 + k], s->nm_n[k] = cnt[2 + k];
    s->ok = 1;
done:
    if (!s->ok)
        for (int k = 0; k < 5; k++) {
            int dup = 0;
            for (int j = 0; j < k; j++) dup |= data[j] == data[k];
            if (!dup) free(data[k]);
        }
    fclose(f);
    free(hdr);
    fprintf(stderr, "recomp: focus: %s %s (%ld staff)\n", s->ok ? "read" : "could not read", s->path, s->staff_n);
}

static void scan_dir(const char *dir)
{
    DIR *d = dir && *dir ? opendir(dir) : NULL;
    if (!d) return;
    struct dirent *e;
    while ((e = readdir(d)) && nsaves < 16) {
        size_t n = strlen(e->d_name);
        if (n < 5 || strcasecmp(e->d_name + n - 4, ".sav") || !strncasecmp(e->d_name, "temp", 4)) continue;
        Save *s = &saves[nsaves];
        snprintf(s->path, sizeof s->path, "%s/%s", dir, e->d_name);
        struct stat st;
        if (stat(s->path, &st) || st.st_size < 0x416ec) continue;
        int dup = 0;
        for (int i = 0; i < nsaves; i++) dup |= !strcmp(saves[i].path, s->path);
        if (dup) continue;
        s->mtime = st.st_mtime;
        nsaves++;
    }
    closedir(d);
}

static int by_newest(const void *a, const void *b)
{
    time_t x = ((const Save *)a)->mtime, y = ((const Save *)b)->mtime;
    return x < y ? 1 : x > y ? -1 : 0;
}

static void scan(void)
{
    if (scanned) return;
    scanned = 1;
    scan_dir(win_game_dir);
    scan_dir(win_save_folder());
    qsort(saves, (size_t)nsaves, sizeof *saves, by_newest);
}

static const char *name_of(Save *s, int k, int32_t id)
{
    if (id < 0) return "";
    const uint8_t *t = s->names[k] + s->nm_off[k];
    if (id < s->nm_n[k] && (int32_t)u32(t + id * 60 + 0x33) == id) return (const char *)t + id * 60;
    for (long i = 0; i < s->nm_n[k]; i++)
        if ((int32_t)u32(t + i * 60 + 0x33) == id) return (const char *)t + i * 60;
    return "";
}

static const uint8_t *player_row(Save *s, int32_t id)
{
    const uint8_t *t = s->players + s->pl_off;
    if (id < 0) return NULL;
    if (id < s->pl_n && (int32_t)u32(t + id * 70) == id) return t + id * 70;
    for (long i = 0; i < s->pl_n; i++)
        if ((int32_t)u32(t + i * 70) == id) return t + i * 70;
    return NULL;
}

/* The players of a list of shown names (the tactics screen: "Schumacher", "Carlos Alberto"): their player rows go
 * to engine_fit_local[base + k], found[k] = 1. A name is the person's common name, second name, first and second
 * name, or first name; when a name fits several people, the club that most of the names share decides (staff
 * +0x39). The saves are tried newest first; the one that finds the most names wins. Returns the count found. */
static int name_is(Save *s, const uint8_t *r, const char *t)
{
    const char *first = name_of(s, 0, (int32_t)u32(r + 4)), *second = name_of(s, 1, (int32_t)u32(r + 8));
    const char *common = name_of(s, 2, (int32_t)u32(r + 0xc));
    if (*common) return !strcmp(common, t);
    if (!strcmp(second, t)) return 1;
    size_t f = strlen(first);
    return (!strncmp(t, first, f) && t[f] == ' ' && !strcmp(t + f + 1, second)) || (f && !strcmp(first, t));
}

uint8_t netsave_staff[16][110];      /* the staff rows of the players found (age, birth date: instr_advice.c) */

int netsave_players(const char *const *names, int n, int base, int *found)
{
    scan();
    int best_count = -1;
    for (int si = 0; si < nsaves; si++) {
        Save *s = &saves[si];
        if (!s->loaded) load(s);
        if (!s->ok) continue;
        enum { MAXC = 64 };
        const uint8_t *cand[16][MAXC];
        int nc[16] = {0};
        for (long i = 0; i < s->staff_n; i++) {
            const uint8_t *r = s->staff + s->staff_off + i * 110;
            if ((int32_t)u32(r + 0x61) < 0) continue;
            for (int k = 0; k < n && k < 16; k++)
                if (names[k] && names[k][0] && nc[k] < MAXC && name_is(s, r, names[k])) cand[k][nc[k]++] = r;
        }
        /* the club of most names */
        int32_t club = -1;
        int club_votes = 0;
        for (int k = 0; k < n && k < 16; k++)
            for (int a = 0; a < nc[k]; a++) {
                int32_t c = (int32_t)u32(cand[k][a] + 0x39), votes = 0;
                if (c < 0) continue;
                for (int j = 0; j < n && j < 16; j++)
                    for (int b = 0; b < nc[j]; b++)
                        if ((int32_t)u32(cand[j][b] + 0x39) == c) { votes++; break; }
                if (votes > club_votes) club_votes = votes, club = c;
            }
        int count = 0;
        const uint8_t *pick[16] = {0};
        for (int k = 0; k < n && k < 16; k++) {
            for (int a = 0; a < nc[k] && !pick[k]; a++)
                if ((int32_t)u32(cand[k][a] + 0x39) == club) pick[k] = cand[k][a];
            if (!pick[k] && nc[k] == 1) pick[k] = cand[k][0];
            if (pick[k]) count++;
        }
        if (count <= best_count) continue;
        best_count = count;
        for (int k = 0; k < n && k < 16; k++) {
            found[k] = 0;
            const uint8_t *pr = pick[k] ? player_row(s, (int32_t)u32(pick[k] + 0x61)) : NULL;
            if (pr && base + k < ENGINE_FIT_LOCAL_ROWS) {
                memcpy(engine_fit_local[base + k], pr, 70);
                memcpy(netsave_staff[base + k], pick[k], 110);
                found[k] = 1;
            }
        }
        if (count == n) break;
    }
    return best_count < 0 ? 0 : best_count;
}

/* ---------- the shown screen ---------- */

static const char *wtext(uint32_t w) { return (const char *)g_mem + w + 0x80; }

/* A word of the screen text equal to name (bytes, case kept): no letter or digit right before or after it (cp1252
 * letters 0xc0..0xff count as letters). */
static int letter(unsigned char c) { return isalnum(c) || c >= 0xc0; }
static int has_word(const char *text, const char *name)
{
    size_t n = strlen(name);
    if (n < 2) return 0;
    for (const char *p = text; (p = strstr(p, name)); p++)
        if ((p == text || !letter((unsigned char)p[-1])) && !letter((unsigned char)p[n])) return 1;
    return 0;
}

static int day_of_year(int d, int m, int y)
{
    static const int start[12] = {0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334};
    int leap = (y % 4 == 0 && y % 100) || y % 400 == 0;
    return start[m - 1] + d - 1 + (leap && m > 2);
}

static char attr_names[32][100];
static int attr_names_ok;

static void load_attr_names(void)
{
    char keep[100];
    memcpy(keep, g_mem + SCRATCH, sizeof keep);
    for (int k = 1; k <= 31; k++) {
        Cpu saved = cpu;
        uint32_t a[4] = {(uint32_t)k, SCRATCH, 100, 0};
        rt_callback(ATTRIBUTE_NAME, 4, a);
        cpu = saved;
        snprintf(attr_names[k], sizeof attr_names[k], "%s", win_str(SCRATCH));
    }
    memcpy(g_mem + SCRATCH, keep, sizeof keep);
    attr_names_ok = 1;
    if (logging() > 1)
        for (int k = 1; k <= 31; k++) fprintf(stderr, "recomp: focus: attribute %d [%s]\n", k, attr_names[k]);
}

static int attr_of(const char *t)
{
    while (*t == ' ') t++;                       /* the profile's name cells start with two spaces */
    for (int k = 1; k <= 31; k++)
        if (attr_names[k][0] && !strcmp(attr_names[k], t)) return k;
    return 0;
}

/* The profile now shown: the line for the overlay and where it goes. */
static struct { int on, x2, ymid; char text[200]; uint32_t display; } shown;

static void positions_text(char *text, size_t size)
{
    static const uint16_t lines[] = {0x1, 0x2, 0x4, 0x8, 0x10, 0x20, 0x40};
    static const uint16_t sides[] = {0x80, 0x200, 0x800};
    text[0] = 0;
    int count = 0;
    for (int l = 0; l < 7; l++)
        for (int s = 0; s < 3; s++) {
            uint16_t c = (uint16_t)(l == 0 ? 1 : lines[l] | sides[s]);
            if ((l == 0 || l == 1) && s != 1) continue;
            if (engine_fit(ENGINE_FIT_LOCAL, c, c, 0, NULL, 0) != 0) continue;
            size_t m = strlen(text);
            if (count < 4) snprintf(text + m, size - m, "%s%s", count ? ", " : "100%: ", engine_position_name(c));
            count++;
        }
    if (!count) {
        int f;
        uint16_t c = engine_best_position(ENGINE_FIT_LOCAL, &f);
        snprintf(text, size, "Melhor: %s (%d)", engine_position_name(c), f);
    }
}

static void analyse(uint32_t d)
{
    shown.on = 0;
    int n = (int16_t)rd16(g_mem, d + W_COUNT);
    if (n <= 0 || n > 1200) return;
    if (!attr_names_ok) load_attr_names();
    if (getenv("RECOMP_WIDGET_DUMP")) {          /* research: every widget of each drawn screen */
        static unsigned dumps;
        fprintf(stderr, "recomp: widgets: screen %u display %#x count %d\n", dumps++, d, n);
        for (int i = 0; i < n; i++) {
            uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
            fprintf(stderr, "recomp: widgets: w%d id %d data %#x flags %#x style %#x area %d col %d row %d colour %04x/%04x/%04x rect %d %d %d %d x48 %#x x40 %#x [%.60s]\n",
                    i, (int16_t)rd16(g_mem, w + 8), rd32(g_mem, w + 0x48), rd32(g_mem, w + 0xc), rd32(g_mem, w + 0x38),
                    (int16_t)rd16(g_mem, w + 0x7a), (int)rd32(g_mem, w + 0x20), (int)rd32(g_mem, w + 0x24), rd16(g_mem, w + 0x72),
                    rd16(g_mem, w + 0x74), rd16(g_mem, w + 0x78), (int)rd32(g_mem, w + 0x10), (int)rd32(g_mem, w + 0x14),
                    (int)rd32(g_mem, w + 0x18), (int)rd32(g_mem, w + 0x1c), rd32(g_mem, w + 0x48), rd32(g_mem, w + 0x40), wtext(w));
        }
    }
    /* the attribute name cells, and the date of birth */
    int attrs = 0, dd = 0, mm = 0, yy = -1;
    for (int i = 0; i < n; i++) {
        uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
        const char *t = wtext(w);
        if (!memchr(t, 0, 256)) continue;
        if (attr_of(t)) attrs++;
        if (yy < 0) {
            for (const char *p = t; *p; p++) {
                int a, b, c, used = 0;
                if (isdigit((unsigned char)*p) && (p == t || !isdigit((unsigned char)p[-1])) &&
                    sscanf(p, "%d.%d.%d%n", &a, &b, &c, &used) == 3 && used >= 5 && a >= 1 && a <= 31 && b >= 1 &&
                    b <= 12 && c >= 0 && c <= 99 && !isdigit((unsigned char)p[used]) && strchr(t, '(')) {
                    dd = a, mm = b, yy = c;
                    break;
                }
            }
        }
    }
    if (logging() > 2 && yy >= 0)
        for (int i = 0; i < n; i++) {
            uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
            fprintf(stderr, "recomp: focus: w%d area %d col %d row %d colour %04x rect %d %d %d %d [%.60s]\n", i, (int16_t)rd16(g_mem, w + 0x7a),
                    (int)rd32(g_mem, w + 0x20), (int)rd32(g_mem, w + 0x24), rd16(g_mem, w + 0x78), (int)rd32(g_mem, w + 0x10),
                    (int)rd32(g_mem, w + 0x14), (int)rd32(g_mem, w + 0x18), (int)rd32(g_mem, w + 0x1c), wtext(w));
        }
    if (logging() > 1) fprintf(stderr, "recomp: focus: display %#x widgets %d attributes %d date %d.%d.%d\n", d, n, attrs, dd, mm, yy);
    if (attrs < 20 || yy < 0) return;
    scan();
    for (int si = 0; si < nsaves; si++) {
        Save *s = &saves[si];
        if (!s->loaded) load(s);
        if (!s->ok) continue;
        const uint8_t *best = NULL;
        int best_score = 0, ties = 0;
        for (long i = 0; i < s->staff_n; i++) {
            const uint8_t *r = s->staff + s->staff_off + i * 110;
            int year = (int)(uint16_t)(r[0x12] | r[0x13] << 8), day = (int16_t)(r[0x10] | r[0x11] << 8);
            if (year % 100 != yy || (int32_t)u32(r + 0x61) < 0) continue;     /* players only */
            int want = day_of_year(dd, mm, year);
            if (day < want - 1 || day > want + 1) continue;
            const char *first = name_of(s, 0, (int32_t)u32(r + 4)), *second = name_of(s, 1, (int32_t)u32(r + 8));
            const char *common = name_of(s, 2, (int32_t)u32(r + 0xc));
            int score = 0;
            for (int j = 0; j < n && score < 3; j++) {
                const char *t = wtext(d + W_BASE + (uint32_t)j * W_SIZE);
                if (!memchr(t, 0, 256) || !*t) continue;
                int sc = 0;
                if (*common && has_word(t, common)) sc = 3;
                else if (*second && has_word(t, second)) sc = *first && has_word(t, first) ? 3 : 2;
                if (sc > score) score = sc;
            }
            if (score > best_score) best_score = score, best = r, ties = 0;
            else if (score && score == best_score) ties++;
        }
        if (!best || ties) {
            if (logging()) fprintf(stderr, "recomp: focus: %s: %s (date %d.%d.%d)\n", s->path, best ? "two players" : "no player", dd, mm, yy);
            continue;
        }
        const uint8_t *pr = player_row(s, (int32_t)u32(best + 0x61));   /* player data id, as staff +0x61 in memory */
        if (!pr) return;
        memcpy(engine_fit_local[0], pr, sizeof engine_fit_local[0]);
        uint16_t pos = engine_best_position(ENGINE_FIT_LOCAL, NULL);
        uint32_t mask = 0;
        for (const uint8_t *k = engine_role_attributes(engine_role(pos, pos)); *k; k++) mask |= 1u << *k;
        int greened = 0;
        for (int i = 0; i < n; i++) {
            uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
            int k = attr_of(wtext(w));
            if (!k || !((mask >> k) & 1)) continue;
            int16_t area = (int16_t)rd16(g_mem, w + 0x7a);
            int32_t col = (int32_t)rd32(g_mem, w + 0x20), row = (int32_t)rd32(g_mem, w + 0x24);
            for (int j = 0; j < n; j++) {
                uint32_t v = d + W_BASE + (uint32_t)j * W_SIZE;
                if ((int16_t)rd16(g_mem, v + 0x7a) != area || (int32_t)rd32(g_mem, v + 0x24) != row ||
                    (int32_t)rd32(g_mem, v + 0x20) != col + 1)
                    continue;
                wr16(g_mem, v + 0x78, GREEN_565);
                greened++;
            }
        }
        /* the positions line: the wide text of its own (no area) in the lower part of the screen ("Guarda-Redes",
         * "Meia-atacante/Atacante (Direita/Centro)"; 110..780 x 515..545 in 800x600) */
        int sh = (int)rt_screen_h, sw = (int)rt_screen_w;
        for (int i = 0; i < n; i++) {
            uint32_t w = d + W_BASE + (uint32_t)i * W_SIZE;
            const char *t = wtext(w);
            if (!memchr(t, 0, 256) || !*t || (int16_t)rd16(g_mem, w + 0x7a) != -1) continue;
            int x1 = (int)rd32(g_mem, w + 0x10), y1 = (int)rd32(g_mem, w + 0x14), y2 = (int)rd32(g_mem, w + 0x1c);
            if (y1 < sh * 80 / 100 || y2 > sh * 96 / 100 || (int)rd32(g_mem, w + 0x18) - x1 < sw / 2) continue;
            shown.x2 = (int)rd32(g_mem, w + 0x18);
            shown.ymid = (y1 + y2) / 2;
            positions_text(shown.text, sizeof shown.text);
            shown.on = 1;
            shown.display = d;
            break;
        }
        if (logging())
            fprintf(stderr, "recomp: focus: %s %s, best %s, %d values green, line [%s]\n", name_of(s, 0, (int32_t)u32(best + 4)),
                    name_of(s, 1, (int32_t)u32(best + 8)), engine_position_name(pos), greened, shown.on ? shown.text : "");
        return;
    }
}

void o_0055f300(void);

void net_tactics_analyse(uint32_t d);
void net_tactics_paint(SDL_Surface *layer);

RT_WRAP(0055f300, draw_screen)
{
    uint32_t d = cpu.ecx;
    if (d) analyse(d);
    if (d) net_tactics_analyse(d);
    o_0055f300();
}

/* ---------- the overlay: the positions with no engine penalty, at the right of the positions line ---------- */

static SDL_Surface *pl;
static SDL_Texture *pl_tex;

static int paint(int *x, int *y)
{
    if (!shown.on) return 0;
    int w = p2_text_width(shown.text, 0) + 8, h = p2_text_height(0) + 4;
    if (!pl || pl->w != w || pl->h != h) {
        if (pl) SDL_FreeSurface(pl);
        if (pl_tex) SDL_DestroyTexture(pl_tex);
        pl_tex = NULL;
        pl = SDL_CreateRGBSurfaceWithFormat(0, w, h, 32, SDL_PIXELFORMAT_ARGB8888);
        if (!pl) return 0;
    }
    SDL_FillRect(pl, NULL, 0xc0101810u);
    p2_text(pl, 4, 2, shown.text, 0, 90, 255, 90);
    *x = shown.x2 - w - 6;
    *y = shown.ymid - h / 2;
    return 1;
}

void attr_focus_draw(SDL_Renderer *r)
{
    int x, y;
    if (!paint(&x, &y)) return;
    if (pl_tex) SDL_DestroyTexture(pl_tex);
    pl_tex = SDL_CreateTextureFromSurface(r, pl);
    if (!pl_tex) return;
    SDL_Rect dst = {x, y, pl->w, pl->h};
    SDL_RenderCopy(r, pl_tex, NULL, &dst);
}

void attr_focus_draw_surface(SDL_Surface *s)
{
    int x, y;
    if (!s || !paint(&x, &y)) return;
    SDL_Rect dst = {x, y, pl->w, pl->h};
    SDL_BlitSurface(pl, NULL, s, &dst);
}
