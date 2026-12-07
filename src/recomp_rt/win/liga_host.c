/* The league mediator (docs/research/2026-11-09-liga-*.md, tools/web/mediador): the host of a network game, at a
 * neutral club (ABC in the league save), that sets up one league match between two human clubs, reports its result
 * to the league site and takes the screenshots. Only in the mediator build (-DRECOMP_LIGA=ON, with the pure build);
 * nothing runs unless CM0102_LIGA_JOB names a job file.
 *
 * The job file (written by the sidecar tools/web/mediador/mediador.js), "key=value" lines in UTF-8:
 *   home=Ophus FC            club short or long name, as in the save (accents and case do not matter)
 *   away=Xavante Club
 *   date=28/12/2002          day of the friendly (default 28/12 of the save's year)
 *   out=C:\liga\out\73       folder for status.txt, result.txt, the PNG screenshots and the .tct files
 *   suspend=home;Ronaldinho Gaucho
 *   test=1                   single player test: both clubs count as present
 *   limite=30                the rest of an interrupted match: the friendly ends at this minute (the game's own full time)
 *   pernas=2                 a cup tie: leg 1 on the date at home's ground, leg 2 the next day at away's ground, every
 *                            player of both clubs back to full condition that morning (docs/research/2026-11-10-liga-two-legs.md)
 *   suspend=home;Name;2      out for 2 games (default 1: leg 1 only); injured= the same
 *   pendurado=home;Name      one more yellow card in leg 1 and he misses leg 2
 *
 * While the match runs the sidecar can write cmd.txt in the out folder: "interromper=1" ends the friendly at the
 * current minute (a player dropped and did not come back; the site's "Remarcar"). A human who drops pauses the match
 * with the match screen's own pause until he resumes his club; each drop goes to desconexoes.txt and result.txt
 * (docs/research/2026-11-09-liga-disconnect.md).
 *
 * Phases:
 *   WAIT_PLAYERS  the host waits on Manager Status (the sidecar's restore script stops there, the host's own ABC
 *                 taken) until a joined human manages each club of the match. Nothing is finished, so no day runs.
 *   START         the friendly is added on the date (the game's own arrange-friendly calls: 0x5c6b70, 0x5c6f00,
 *                 0x5c5f40), the bans go in (a ban in days of the global ruling body, which the game enforces also
 *                 in a friendly: 0x7e82e0, 0x556940), the host goes on holiday (0x5fd2f0) and clicks Finish.
 *   RUN           days run; the humans press Continue. MATCH_DAY's result hook 0x6b5f00 catches the friendly.
 *   REPORT        result.txt; the host comes back from holiday, so its channel stops the days (the network
 *                 countdown of channel 0 is held off) and its screens can be used: the match details screen of the
 *                 record (0x71b4a0), its tabs, and the current tactic of both clubs (0x899a50), each saved as PNG.
 *   DONE          done.txt; the sidecar uploads and ends the program.
 *
 * Screens are opened from the menu bar handler 0x7615d0 (the fallback of most inputs, and the path of a left bar
 * click), returning -4 as holiday_next.c does. The tactic blocks that the match used are saved at record_match
 * 0x7293f0 from the engine (engine + 0x91e2 + side * 0x18e3), in the .tct layout of Formation::save_to_disk
 * 0x5b6900, for the moderator's VAR check. Yellow-card minutes come from the engine log there too. */
#include "win.h"
#include "engine_fit.h"
#include "net_core.h"

#include <ctype.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <SDL.h>

#define GAME_DATE 0xae2c90u        /* s16 day of year from 0, s16 year, u32 */
#define HUMANS 0xb63c98u
#define STAFF_TABLE 0xae23bcu
#define STAFF_SIZE 0x6eu
#define STAFF_COUNT 0xae2364u
#define STAFF_CLUB 0x39u
#define STAFF_STATE 0x5fu
#define CLUBS 0xae23b4u
#define CLUB_SIZE 0x245u
#define CLUB_COUNT 0xae235cu
#define CLUB_LONG 4u
#define CLUB_SHORT 0x38u
#define CLUB_SQUAD 0xd7u
#define CHANNEL_COUNTS 0xb77c5au
#define CHANNEL_RECORDS 0xb74c24u
#define COUNTDOWN0 0xb74c50u        /* channel 0 record +0x2c: time() of the network countdown, -1 none */
#define DATA_LOADED 0xadadfcu
#define FRIENDLY 0xae2c74u
#define DISCIPLINE 0xae28f0u
#define INJURY 0xb63d28u
#define TACTICS 0xde1d08u

#define FN_STAFF_NAME 0x53dba0u     /* cdecl (staff, buf, size >= 0x69, style) */
#define FN_IS_HOLIDAY 0x5fd210u     /* thiscall HUMANS (staff) */
#define FN_SET_HOLIDAY 0x5fd2f0u    /* thiscall HUMANS (value, staff) */
#define FN_STAMP 0x5fdd30u          /* thiscall HUMANS (ms, staff) */
#define FN_MS 0x90c510u             /* cdecl () */
#define FN_CLUB_FREE 0x5c6b70u      /* stdcall (Date*, Club*, kind) */
#define FN_ADD_FRIENDLY 0x5c6f00u   /* thiscall F (host club, Date*, opponent, at home) */
#define FN_FRIENDLY_REPLY 0x5c5f40u /* thiscall F (match, 0) */
#define FN_BODY_ENTRY 0x7e82e0u     /* thiscall body (staff id, 1) */
#define FN_ADD_BAN 0x556940u        /* thiscall D (staff id, &record) */
#define FN_INJURY_OF 0x62ed70u      /* thiscall Injury (staff) */
#define FN_OPEN_DETAILS 0x71b4a0u   /* cdecl (record index) */
#define FN_OPEN_TACTICS 0x899a50u   /* cdecl (club, team, match, 0, record, penalty) */
#define FN_CLUB_TACTIC 0x896660u    /* thiscall TACTICS (club, 0) */

enum { P_OFF, P_WAIT_PLAYERS, P_START, P_RUN, P_REPORT, P_DONE };
static const char *phase_name[] = {"off", "esperando", "iniciando", "jogando", "relatorio", "fim"};

static int phase = P_OFF, test_mode, prep_mode, report_mode, report_record = -1, roster_mode;
static char roster_team[64][128];
static int roster_n;
static char job_home[128], job_away[128], out_dir[1024];
static int job_day = -1, job_year = -1;              /* day of year from 0 */
static char suspend_side[32][8], suspend_name[32][128], suspend_why[32][16];
static int suspend_n, heal_all = 1;
static char heal_side[32][8], heal_name[32][128];
static int heal_n;
static uint32_t club_home, club_away;                /* guest club records */
static int fr_day = -1, fr_year = -1, start_day = -1;
static int legs = 1, cur_leg = 1, fr2_day = -1, fr2_year = -1;   /* a cup tie: leg 2 the day after leg 1 */
static int report_record2 = -1, record_index2 = -1;
static char suspend_games[32];
static char hang_side[32][8], hang_name[32][128];
static int hang_n;
static uint32_t scratch;

/* A drop during the match, and the friendly ended early (docs/research/2026-11-09-liga-disconnect.md). */
static int limit_min;                                /* job limite=: the friendly ends at this minute */
static int held, absent_home, absent_away;          /* a human club without its manager: days and match held */
static int live_started, live_minute, interrupted_min, interrupting;
static void release_callups(void), settle_players(void);
static int end_min, end_state, end_log_before;      /* end_state 1: the clock jumped to full time, 2: fixed up */
static uint32_t end_eng;
typedef struct { char side[8], who[128]; int minute, back_s; uint64_t at; } Drop;
static Drop drops[32];
static int drop_n;

/* ---------- small helpers ---------- */

static uint32_t call_this(uint32_t fn, uint32_t self, int n, const uint32_t *args)
{
    Cpu saved = cpu;
    cpu.ecx = self;
    uint32_t r = rt_callback(fn, n, args);
    cpu = saved;
    return r;
}

static uint32_t call_c(uint32_t fn, int n, const uint32_t *args)
{
    Cpu saved = cpu;
    uint32_t r = rt_callback(fn, n, args);
    cpu = saved;
    return r;
}

static const char *gstr(uint32_t p) { return p ? (const char *)g_mem + p : ""; }

/* A name folded to lower-case ASCII letters and digits: cp1252 (the game) or UTF-8 (the site). */
static void fold(const char *s, int utf8, char *out, size_t room)
{
    static const char *lat = "AAAAAAACEEEEIIIIDNOOOOOxOUUUUYTsaaaaaaaceeeeiiiidnooooo/ouuuuyty";   /* 0xc0..0xff */
    size_t n = 0;
    for (const unsigned char *p = (const unsigned char *)s; *p && n + 1 < room; p++) {
        unsigned c = *p;
        if (utf8 && c == 0xc3 && p[1]) c = 0x40 + p[1], p++;      /* U+00C0..U+00FF */
        else if (utf8 && c >= 0x80) { while (p[1] && (p[1] & 0xc0) == 0x80) p++; continue; }
        if (c >= 0xc0) c = (unsigned char)lat[c - 0xc0];
        if (isalnum(c)) out[n++] = (char)tolower(c);
    }
    out[n] = 0;
}

static int same_name(const char *game, const char *site)
{
    char a[160], b[160];
    fold(game, 0, a, sizeof a);
    fold(site, 1, b, sizeof b);
    return a[0] && !strcmp(a, b);
}

/* cp1252 to UTF-8 for the files the site reads. */
static void to_utf8(const char *s, char *out, size_t room)
{
    static const unsigned short hi[32] = {0x20ac, 0, 0x201a, 0x192, 0x201e, 0x2026, 0x2020, 0x2021, 0x2c6, 0x2030, 0x160,
        0x2039, 0x152, 0, 0x17d, 0, 0, 0x2018, 0x2019, 0x201c, 0x201d, 0x2022, 0x2013, 0x2014, 0x2dc, 0x2122, 0x161,
        0x203a, 0x153, 0, 0x17e, 0x178};
    size_t n = 0;
    for (const unsigned char *p = (const unsigned char *)s; *p && n + 4 < room; p++) {
        unsigned c = *p;
        if (c >= 0x80 && c < 0xa0) c = hi[c - 0x80] ? hi[c - 0x80] : '?';
        if (c < 0x80) out[n++] = (char)c;
        else if (c < 0x800) { out[n++] = (char)(0xc0 | c >> 6); out[n++] = (char)(0x80 | (c & 0x3f)); }
        else { out[n++] = (char)(0xe0 | c >> 12); out[n++] = (char)(0x80 | (c >> 6 & 0x3f)); out[n++] = (char)(0x80 | (c & 0x3f)); }
        if (*p == ';' || *p == '\n') out[n - 1] = ' ';
    }
    out[n] = 0;
}

static const char *staff_name(uint32_t staff)
{
    static char out[256];
    if (!scratch) scratch = win_static_alloc(0x400);
    g_mem[scratch] = 0;
    uint32_t a[4] = {staff, scratch, 200, 1};
    call_c(FN_STAFF_NAME, 4, a);
    to_utf8((const char *)g_mem + scratch, out, sizeof out);
    return out;
}

static const char *club_name(uint32_t club)
{
    static char out[2][160];
    static int k;
    k ^= 1;
    to_utf8(gstr(club + CLUB_SHORT), out[k], sizeof out[k]);
    return out[k];
}

static int today_day(void) { return (int16_t)rd16(g_mem, GAME_DATE); }
static int today_year(void) { return (int16_t)rd16(g_mem, GAME_DATE + 2); }
static int leap(int y) { return (y % 4 == 0 && y % 100) || y % 400 == 0; }
static int serial(int day, int year) { int s = day; for (int y = 1990; y < year; y++) s += 365 + leap(y); return s; }

static void day_to_dmy(int day, int year, int *d, int *m)
{
    static const int len[12] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    int i = 0;
    while (i < 11 && day >= len[i] + (i == 1 && leap(year))) day -= len[i] + (i == 1 && leap(year)), i++;
    *d = day + 1;
    *m = i + 1;
}

static int dmy_to_day(int d, int m, int y)
{
    static const int len[12] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
    int day = d - 1;
    for (int i = 0; i < m - 1; i++) day += len[i] + (i == 1 && leap(y));
    return day;
}

static void out_path(char *buf, size_t room, const char *name)
{
    snprintf(buf, room, "%s%s%s", out_dir, out_dir[0] && out_dir[strlen(out_dir) - 1] != '/' &&
             out_dir[strlen(out_dir) - 1] != '\\' ? "/" : "", name);
}

static char status_msg[256];
static void write_status(const char *present)
{
    char p[1100];
    out_path(p, sizeof p, "status.txt.tmp");
    FILE *f = fopen(p, "w");
    if (!f) return;
    int d, m;
    day_to_dmy(today_day(), today_year(), &d, &m);
    fprintf(f, "phase=%s\ntoday=%02d/%02d/%d\npresent=%s\n", phase_name[phase], d, m, today_year(), present ? present : "");
    if (fr_day >= 0) { day_to_dmy(fr_day, fr_year, &d, &m); fprintf(f, "friendly=%02d/%02d/%d\n", d, m, fr_year); }
    if (status_msg[0]) fprintf(f, "msg=%s\n", status_msg);
    fprintf(f, "started=%d\nminute=%d\npaused=%d\nabsent=%s%s%s\n", live_started, live_minute, held,
            absent_home ? "home" : "", absent_home && absent_away ? "," : "", absent_away ? "away" : "");
    if (interrupted_min) fprintf(f, "interrupted=%d\n", interrupted_min);
    if (limit_min) fprintf(f, "limit=%d\n", limit_min);
    if (legs == 2) fprintf(f, "leg=%d\n", cur_leg);
    fprintf(f, "drops=%d\n", drop_n);
    fclose(f);
    char q[1100];
    out_path(q, sizeof q, "status.txt");
    remove(q);
    rename(p, q);
}

static void set_msg(const char *m)
{
    snprintf(status_msg, sizeof status_msg, "%s", m);
    fprintf(stderr, "recomp: liga: %s\n", m);
}

/* ---------- the job ---------- */

static void load_job(void)
{
    const char *path = getenv("CM0102_LIGA_JOB");
    if (!path || !*path) return;
    FILE *f = fopen(path, "r");
    if (!f) { fprintf(stderr, "recomp: liga: cannot read the job %s\n", path); return; }
    char line[1024];
    while (fgets(line, sizeof line, f)) {
        line[strcspn(line, "\r\n")] = 0;
        char *eq = strchr(line, '=');
        if (!eq) continue;
        *eq = 0;
        const char *k = line, *v = eq + 1;
        if (!strcmp(k, "home")) snprintf(job_home, sizeof job_home, "%s", v);
        else if (!strcmp(k, "away")) snprintf(job_away, sizeof job_away, "%s", v);
        else if (!strcmp(k, "out")) snprintf(out_dir, sizeof out_dir, "%s", v);
        else if (!strcmp(k, "test")) test_mode = atoi(v);
        else if (!strcmp(k, "prep")) prep_mode = atoi(v);
        else if (!strcmp(k, "report")) report_mode = atoi(v);
        else if (!strcmp(k, "roster")) roster_mode = atoi(v);
        else if (!strcmp(k, "team") && roster_n < 64) snprintf(roster_team[roster_n++], sizeof roster_team[0], "%s", v);
        else if (!strcmp(k, "record")) report_record = atoi(v);
        else if (!strcmp(k, "limite") || !strcmp(k, "limit")) limit_min = atoi(v);
        else if (!strcmp(k, "pernas") || !strcmp(k, "legs")) legs = atoi(v) == 2 ? 2 : 1;
        else if (!strcmp(k, "record2")) report_record2 = atoi(v);
        else if (!strcmp(k, "pendurado") && hang_n < 32) {
            const char *semi = strchr(v, ';');
            if (!semi) continue;
            snprintf(hang_side[hang_n], sizeof hang_side[0], "%.*s", (int)(semi - v), v);
            snprintf(hang_name[hang_n], sizeof hang_name[0], "%s", semi + 1);
            hang_n++;
        }
        else if (!strcmp(k, "date")) {
            int d, m, y = 0;
            if (sscanf(v, "%d/%d/%d", &d, &m, &y) >= 2) { job_day = dmy_to_day(d, m, y ? y : 2002); job_year = y; }
        } else if ((!strcmp(k, "suspend") || !strcmp(k, "injured")) && suspend_n < 32) {
            const char *semi = strchr(v, ';');
            if (!semi) continue;
            snprintf(suspend_side[suspend_n], sizeof suspend_side[0], "%.*s", (int)(semi - v), v);
            snprintf(suspend_name[suspend_n], sizeof suspend_name[0], "%s", semi + 1);
            snprintf(suspend_why[suspend_n], sizeof suspend_why[0], "%s", k);
            char *games = strchr(suspend_name[suspend_n], ';');            /* name;games */
            suspend_games[suspend_n] = 1;
            if (games) { *games = 0; suspend_games[suspend_n] = (char)(atoi(games + 1) > 1 ? 2 : 1); }
            suspend_n++;
        } else if (!strcmp(k, "heal_all")) heal_all = atoi(v);
        else if (!strcmp(k, "heal") && heal_n < 32) {
            const char *semi = strchr(v, ';');
            if (!semi) continue;
            snprintf(heal_side[heal_n], sizeof heal_side[0], "%.*s", (int)(semi - v), v);
            snprintf(heal_name[heal_n], sizeof heal_name[0], "%s", semi + 1);
            heal_n++;
        }
    }
    fclose(f);
    if (roster_mode) { phase = P_WAIT_PLAYERS; return; }
    if (!job_home[0] || !job_away[0]) { fprintf(stderr, "recomp: liga: the job has no home or away club\n"); return; }
    phase = P_WAIT_PLAYERS;
    fprintf(stderr, "recomp: liga: job %s x %s, out %s%s\n", job_home, job_away, out_dir, test_mode ? " (test)" : "");
}

/* ---------- who is here ---------- */

/* The club of a site name: the same short or long name (accents and case aside); else the one club whose name
 * contains the site's name or is contained in it ("Balburdia" for "Balburdia FC"). Several such clubs: none. */
static uint32_t club_by_name(const char *site)
{
    uint32_t base = rd32(g_mem, CLUBS), found = 0;
    int n = (int)rd32(g_mem, CLUB_COUNT), hits = 0;
    char want[160];
    fold(site, 1, want, sizeof want);
    if (!want[0]) return 0;
    for (int i = 0; base && i < n && i < 200000; i++) {
        uint32_t c = base + (uint32_t)i * CLUB_SIZE;
        if (same_name(gstr(c + CLUB_SHORT), site) || same_name(gstr(c + CLUB_LONG), site)) return c;
    }
    for (int i = 0; base && i < n && i < 200000; i++) {
        uint32_t c = base + (uint32_t)i * CLUB_SIZE;
        char a[160], b[160];
        fold(gstr(c + CLUB_SHORT), 0, a, sizeof a);
        fold(gstr(c + CLUB_LONG), 0, b, sizeof b);
        int hit = (a[0] && (strstr(a, want) || (strlen(a) >= 4 && strstr(want, a)))) ||
                  (b[0] && (strstr(b, want) || (strlen(b) >= 4 && strstr(want, b))));
        if (hit && c != found) { found = c; hits++; }
    }
    if (hits == 1) fprintf(stderr, "recomp: liga: '%s' is the club %s\n", site, gstr(found + CLUB_SHORT));
    return hits == 1 ? found : 0;
}

static uint32_t host_staff(void)
{
    if ((int16_t)rd16(g_mem, CHANNEL_COUNTS) <= 0) return 0;
    uint32_t staff = rd32(g_mem, CHANNEL_RECORDS + 2);
    return staff && g_mem[staff + STAFF_STATE] == 1 ? staff : 0;
}

/* A joined human (channel >= 1) manages this club. */
static int club_here(uint32_t club)
{
    if (test_mode) return 1;
    for (uint32_t ch = 1; ch < 16; ch++) {
        int count = (int16_t)rd16(g_mem, CHANNEL_COUNTS + ch * 2);
        for (int r = 0; r < count && r < 16; r++) {
            uint32_t rec = CHANNEL_RECORDS + ch * 0x300u + (uint32_t)r * 0x30u;
            uint32_t staff = rd32(g_mem, rec + 2);
            if (staff && g_mem[staff + STAFF_STATE] == 1 && rd32(g_mem, staff + STAFF_CLUB) == club) return 1;
        }
    }
    return 0;
}

static void holiday(uint32_t staff, int on)
{
    uint32_t a[2] = {(uint32_t)on, staff};
    call_this(FN_SET_HOLIDAY, rd32(g_mem, HUMANS), 2, a);
}

/* ---------- setting the match up ---------- */

static uint32_t date_buf(int day, int year)
{
    static uint32_t d;
    if (!d) d = win_static_alloc(16);
    wr16(g_mem, d, (uint16_t)day);
    wr16(g_mem, d + 2, (uint16_t)year);
    wr32(g_mem, d + 4, rd32(g_mem, GAME_DATE + 4));
    return d;
}

static int add_friendly(void)
{
    int year = job_year > 0 ? job_year : today_year();
    int day = job_day >= 0 ? job_day : dmy_to_day(28, 12, year);
    if (serial(day, year) <= serial(today_day(), today_year())) {
        set_msg("a data do jogo ja passou no save");
        return 0;
    }
    uint32_t date = date_buf(day, year);
    uint32_t a1[3] = {date, club_home, 0}, a2[3] = {date, club_away, 0};
    if (!call_c(FN_CLUB_FREE, 3, a1) || !call_c(FN_CLUB_FREE, 3, a2))
        fprintf(stderr, "recomp: liga: a club has another match near the day; trying anyway\n");
    uint32_t f = rd32(g_mem, FRIENDLY);
    uint32_t a3[4] = {club_home, date, club_away, 1};
    uint32_t m = call_this(FN_ADD_FRIENDLY, f, 4, a3);
    if (!m) { set_msg("o estadio do mandante ja tem jogo nesse dia"); return 0; }
    g_mem[m + 0x18] = 3;
    uint32_t a4[2] = {m, 0};
    call_this(FN_FRIENDLY_REPLY, f, 2, a4);
    fr_day = day, fr_year = year;
    if (legs == 2) {
        /* Leg 2 the next day at the away club's ground. The free check 0x5c6b70 wants a free day either side (it always
         * refuses here) and is skipped; 0x5c6f00 checks only the stadium, add_fixture 0x5aa680 only the same day for a
         * friendly (0x5adc2d). */
        int d2 = day + 1, y2 = year;
        if (d2 >= 365 + leap(year)) { d2 = 0; y2 = year + 1; }
        uint32_t date2 = date_buf(d2, y2);
        uint32_t b3[4] = {club_away, date2, club_home, 1};
        uint32_t m2 = call_this(FN_ADD_FRIENDLY, f, 4, b3);
        if (!m2) { set_msg("o estadio do visitante ja tem jogo no dia seguinte (jogo de volta)"); return 0; }
        g_mem[m2 + 0x18] = 3;
        uint32_t b4[2] = {m2, 0};
        call_this(FN_FRIENDLY_REPLY, f, 2, b4);
        fr2_day = d2, fr2_year = y2;
        fprintf(stderr, "recomp: liga: cup tie: leg 2 on day %d/%d\n", d2, y2);
    }
    return 1;
}

static uint32_t find_player(uint32_t club, const char *name)
{
    for (int i = 0; i < 50; i++) {
        uint32_t s = rd32(g_mem, club + CLUB_SQUAD + (uint32_t)i * 4);
        if (!s || !rd32(g_mem, s + 0x61)) continue;
        char full[256];
        snprintf(full, sizeof full, "%s %s", gstr(rd32(g_mem, s + 4)), gstr(rd32(g_mem, s + 8)));
        if (same_name(gstr(rd32(g_mem, s + 0xc)), name) || same_name(full, name) || same_name(gstr(rd32(g_mem, s + 8)), name))
            return s;
    }
    return 0;
}

/* A ban in days of body 0 that lasts through the match day (the referee assault pattern, 0x55e3dc..0x55e47a). */
static void ban(uint32_t staff, int days)
{
    static uint32_t rec;
    if (!rec) rec = win_static_alloc(0x20);
    memset(g_mem + rec, 0, 0x14);
    g_mem[rec] = 0xff;
    wr16(g_mem, rec + 2, (uint16_t)days);
    memcpy(g_mem + rec + 4, g_mem + GAME_DATE, 8);
    g_mem[rec + 0xc] = g_mem[rec + 0xd] = g_mem[rec + 0xe] = 0xff;
    g_mem[rec + 0x10] = 3;
    g_mem[rec + 0x13] = 2;
    uint32_t d = rd32(g_mem, DISCIPLINE), id = rd32(g_mem, staff);
    uint32_t a1[2] = {id, 1};
    call_this(FN_BODY_ENTRY, rd32(g_mem, rd32(g_mem, d)), 2, a1);   /* body 0: [[D]] */
    uint32_t a2[2] = {id, rec};
    call_this(FN_ADD_BAN, d, 2, a2);
}

/* Injury::end_player_injury 0x62e700, thiscall (Staff*, post news), ret 8: the injury ends as on its last day. */
#define FN_END_INJURY 0x62e700u

static int heal(uint32_t staff)
{
    uint32_t inj = rd32(g_mem, INJURY);
    uint32_t a[1] = {staff};
    if (!inj || !call_this(FN_INJURY_OF, inj, 1, a)) return 0;
    uint32_t b[2] = {staff, 0};
    call_this(FN_END_INJURY, inj, 2, b);
    fprintf(stderr, "recomp: liga: %s is fit again\n", staff_name(staff));
    return 1;
}

/* Every injured player of the two squads is fit for the match (heal_all=1, the default), or only those named. The
 * players that the site keeps out (suspended or injured in an earlier round) get a ban afterwards. */
static void apply_heals(void)
{
    int n = 0;
    if (heal_all)
        for (int c = 0; c < 2; c++)
            for (int i = 0; i < 50; i++) {
                uint32_t s = rd32(g_mem, (c ? club_away : club_home) + CLUB_SQUAD + (uint32_t)i * 4);
                if (s && rd32(g_mem, s + 0x61)) n += heal(s);
            }
    for (int i = 0; i < heal_n; i++) {
        uint32_t s = find_player(!strcmp(heal_side[i], "home") ? club_home : club_away, heal_name[i]);
        if (s) n += heal(s);
        else fprintf(stderr, "recomp: liga: player to heal not found: %s\n", heal_name[i]);
    }
    if (n) fprintf(stderr, "recomp: liga: %d injuries ended for the match\n", n);
}

static void apply_bans(void)
{
    for (int i = 0; i < suspend_n; i++) {
        int last = legs == 2 && suspend_games[i] > 1 ? serial(fr2_day, fr2_year) : serial(fr_day, fr_year);
        int days = last - serial(today_day(), today_year()) + 1;
        uint32_t club = !strcmp(suspend_side[i], "home") ? club_home : club_away;
        uint32_t s = find_player(club, suspend_name[i]);
        if (!s) { fprintf(stderr, "recomp: liga: suspended player not found: %s\n", suspend_name[i]); continue; }
        ban(s, days);
        fprintf(stderr, "recomp: liga: %s out for %d days (%s)\n", staff_name(s), days, suspend_why[i]);
    }
}

/* ---------- PNG of the screen (stored deflate blocks: no zlib) ---------- */

static uint32_t crc_table[256];
static uint32_t crc(uint32_t c, const uint8_t *p, size_t n)
{
    if (!crc_table[1])
        for (uint32_t i = 0; i < 256; i++) {
            uint32_t k = i;
            for (int j = 0; j < 8; j++) k = k & 1 ? 0xedb88320u ^ (k >> 1) : k >> 1;
            crc_table[i] = k;
        }
    c ^= 0xffffffffu;
    while (n--) c = crc_table[(c ^ *p++) & 0xff] ^ (c >> 8);
    return c ^ 0xffffffffu;
}

static void be32(uint8_t *p, uint32_t v) { p[0] = (uint8_t)(v >> 24); p[1] = (uint8_t)(v >> 16); p[2] = (uint8_t)(v >> 8); p[3] = (uint8_t)v; }

static void chunk(FILE *f, const char *type, const uint8_t *data, uint32_t n)
{
    uint8_t h[8];
    be32(h, n);
    memcpy(h + 4, type, 4);
    fwrite(h, 1, 8, f);
    if (n) fwrite(data, 1, n, f);
    uint32_t c = crc(crc(0, (const uint8_t *)type, 4), data, n);
    be32(h, c);
    fwrite(h, 1, 4, f);
}

uint32_t win_primary_pixels(void);

static void save_png(const char *name)
{
    uint32_t px = win_primary_pixels();
    int w = (int)rt_screen_w, h = (int)rt_screen_h;
    if (!px || w <= 0 || h <= 0) return;
    size_t row = (size_t)w * 3 + 1, raw_n = row * (size_t)h;
    uint8_t *raw = malloc(raw_n);
    for (int y = 0; y < h; y++) {
        uint8_t *r = raw + row * (size_t)y;
        r[0] = 0;
        for (int x = 0; x < w; x++) {
            uint16_t v = rd16(g_mem, px + (uint32_t)(y * w + x) * 2);
            r[1 + x * 3] = (uint8_t)((v >> 11 & 31) * 255 / 31);
            r[2 + x * 3] = (uint8_t)((v >> 5 & 63) * 255 / 63);
            r[3 + x * 3] = (uint8_t)((v & 31) * 255 / 31);
        }
    }
    size_t blocks = (raw_n + 65534) / 65535, z_n = 2 + raw_n + blocks * 5 + 4;
    uint8_t *z = malloc(z_n), *q = z;
    *q++ = 0x78, *q++ = 0x01;
    uint32_t s1 = 1, s2 = 0;
    for (size_t at = 0; at < raw_n; at += 65535) {
        size_t n = raw_n - at < 65535 ? raw_n - at : 65535;
        *q++ = at + n >= raw_n;
        *q++ = (uint8_t)n, *q++ = (uint8_t)(n >> 8), *q++ = (uint8_t)~n, *q++ = (uint8_t)(~n >> 8);
        memcpy(q, raw + at, n);
        for (size_t i = 0; i < n; i++) { s1 = (s1 + raw[at + i]) % 65521; s2 = (s2 + s1) % 65521; }
        q += n;
    }
    be32(q, s2 << 16 | s1);
    q += 4;
    char path[1100];
    out_path(path, sizeof path, name);
    FILE *f = fopen(path, "wb");
    if (f) {
        static const uint8_t sig[8] = {0x89, 'P', 'N', 'G', 13, 10, 26, 10};
        fwrite(sig, 1, 8, f);
        uint8_t ihdr[13] = {0};
        be32(ihdr, (uint32_t)w);
        be32(ihdr + 4, (uint32_t)h);
        ihdr[8] = 8, ihdr[9] = 2;
        chunk(f, "IHDR", ihdr, 13);
        chunk(f, "IDAT", z, (uint32_t)(q - z));
        chunk(f, "IEND", NULL, 0);
        fclose(f);
        fprintf(stderr, "recomp: liga: screenshot %s\n", path);
    }
    free(raw);
    free(z);
}

/* ---------- the tactic of a block, in the .tct layout of Formation::save_to_disk 0x5b6900 ---------- */

static void save_tct(uint32_t block, const char *name)
{
    char path[1100];
    out_path(path, sizeof path, name);
    FILE *f = fopen(path, "wb");
    if (!f) return;
    static const struct { uint32_t off, n; } parts[] = {
        {0x65, 0xc8}, {0x187b, 4}, {0x12d, 0x16}, {0x143, 0xb}, {0x14e, 0x16}, {0x164, 0x420}, {0x584, 4},
        {0x188b, 0x58}, {0x5b4, 0xb}};
    uint8_t v[4] = {0x5e, 0xec, 0x98, 0x00};
    fwrite(v, 1, 4, f);
    uint8_t nm[0x32];
    for (int i = 0; i < 0x32; i++) nm[i] = (uint8_t)~g_mem[block + 0x33 + i];
    fwrite(nm, 1, sizeof nm, f);
    for (size_t i = 0; i < sizeof parts / sizeof parts[0]; i++) fwrite(g_mem + block + parts[i].off, 1, parts[i].n, f);
    uint8_t end[4] = {0xf2, 0xff, 0xff, 0xf2};
    fwrite(end, 1, 4, f);
    fclose(f);
    fprintf(stderr, "recomp: liga: tactic saved to %s\n", path);
}

/* The whole tactic block (0x18e3 bytes) the match used, for the screens of the second opening: there the club of a
 * manager who left the network game (or was disconnected after the match) is a computer club whose current tactic
 * (Tactics::get_club_tactic 0x896660) is a computer block, not the one he played with; report_screens puts this
 * block in its place before the tactics screen opens. */
#define TACTIC_BLOCK 0x18e3u
#define FN_CLUB_TACTIC 0x896660u     /* thiscall [0xde1d08] (club, team 0): the club's current tactic block */
#define TACTIC_STORE 0xde1d08u
static void save_blk(uint32_t block, const char *name)
{
    char path[1100];
    out_path(path, sizeof path, name);
    FILE *f = fopen(path, "wb");
    if (!f) return;
    fwrite(g_mem + block, 1, TACTIC_BLOCK, f);
    fclose(f);
}
static void restore_blk(uint32_t club, const char *name)
{
    char path[1100];
    out_path(path, sizeof path, name);
    FILE *f = fopen(path, "rb");
    if (!f || !club) { if (f) fclose(f); return; }
    static uint8_t buf[TACTIC_BLOCK];
    size_t n = fread(buf, 1, TACTIC_BLOCK, f);
    fclose(f);
    uint32_t a[2] = {club, 0};
    uint32_t block = n == TACTIC_BLOCK ? call_this(FN_CLUB_TACTIC, rd32(g_mem, TACTIC_STORE), 2, a) : 0;
    if (!block) return;
    memcpy(g_mem + block, buf, TACTIC_BLOCK);
    fprintf(stderr, "recomp: liga: the match's tactic (%s) put in the club's block 0x%x\n", name, block);
}

/* VAR asked on the site (cmd.txt "var=ID"): the tactics both clubs are using now (the engine's copies, which the
 * match uses and a change of tactic during the match updates), for the moderation to check. Asked before kick-off,
 * they are taken at kick-off, or at the latest at the end of the match (the record wrap); asked after the match,
 * there is nothing to take. */
static int var_req[16], var_n;
static uint32_t our_entry(void);
static int entry_over(uint32_t e);
static void var_take(uint32_t eng, int over)
{
    for (int i = 0; i < var_n; i++) {
        char name[64];
        if (eng && !over) {
            snprintf(name, sizeof name, "var_%d_mandante.tct", var_req[i]);
            save_tct(eng + 0x91e2u, name);
            snprintf(name, sizeof name, "var_%d_visitante.tct", var_req[i]);
            save_tct(eng + 0x91e2u + 0x18e3u, name);
        } else {
            char q[1100];
            snprintf(name, sizeof name, "var_%d_sem_partida.txt", var_req[i]);
            out_path(q, sizeof q, name);
            FILE *c = fopen(q, "w");
            if (c) { fputs("a partida ja tinha terminado\n", c); fclose(c); }
        }
    }
    var_n = 0;
}
static void var_service(void)
{
    if (!var_n) return;
    uint32_t e = our_entry(), eng = e ? rd32(g_mem, e + 0x57) : 0;
    int over = e && entry_over(e);
    if (eng || over) var_take(eng, over);
}

/* ---------- the result ---------- */

typedef struct { int side, slot, minute, second; } Card;
static Card cards[64];
static int card_n;
static uint32_t card_record;
static int record_index = -1;

static int is_our(uint32_t fixture)
{
    if (phase < P_RUN || !fixture) return 0;
    uint32_t h = rd32(g_mem, fixture + 0x1c), a = rd32(g_mem, fixture + 0x20);
    int clubs = (h == club_home && a == club_away) || (h == club_away && a == club_home);
    int day = (int16_t)rd16(g_mem, fixture + 0x2a), year = (int16_t)rd16(g_mem, fixture + 0x28);
    return clubs && ((day == fr_day && year == fr_year) || (legs == 2 && day == fr2_day && year == fr2_year));
}

/* Which leg a fixture of ours is (1, or 2 the day after in a cup tie). */
static int leg_of(uint32_t fixture)
{
    if (!is_our(fixture)) return 0;
    return legs == 2 && (int16_t)rd16(g_mem, fixture + 0x2a) == fr2_day ? 2 : 1;
}

/* The files of a leg: leg 2's have "_2" before the extension (result_2.txt, stats_2.txt, tatica_mandante_2.tct); in a
 * leg's files "home" is that leg's home club (leg 2: the job's away club), as the site's match of that leg. */
static const char *leg_file(const char *name)
{
    static char buf[128];
    if (cur_leg != 2) return name;
    const char *dot = strrchr(name, '.');
    snprintf(buf, sizeof buf, "%.*s_2%s", (int)(dot ? dot - name : (int)strlen(name)), name, dot ? dot : "");
    return buf;
}
static uint32_t leg_home(void) { return cur_leg == 2 ? club_away : club_home; }

/* ---------- the match clock: end the friendly at a minute (docs/research/2026-11-09-liga-disconnect.md, part 2) ----------
 * Engine (this of run_match_steps 0x6b98c0): s16 +0x8ed0 the clock, 11 ticks a minute (event minute = tick / 11,
 * shown + 1); s16 +0x8ed4 the end of the current period (495, then 990); s8 +0x8eb7 the added time; +0x4792 the
 * fixture copy (+0x45/+0x46 half-time score); bytes +0xf5bd/+0xf5f3 the goals. period_completed 0x6bd930 ends the
 * match when the clock passes 990 + added time (0x6bda68), through the normal full time: final whistle, state 2,
 * record_match 0x7293f0, apply_result 0x6b5f00. A friendly has no extra time (fixture flags +0x38 = 0). */
#define MATCH_DAY 0xb67a50u
#define ENG_CLOCK 0x8ed0u
#define ENG_PERIOD_END 0x8ed4u
#define ENG_ADDED 0x8eb7u

/* Our entry in today's match day: MATCH_DAY [0xb67a50], entries at [+0x19], 0x69 bytes, count [+0x21]; entry +0 the
 * fixture, +0x57 the engine (once the match is made), +0x5b the view block, +0x67 the state (2 or 8 finished). */
static uint32_t our_entry(void)
{
    uint32_t md = rd32(g_mem, MATCH_DAY);
    if (!md) return 0;
    uint32_t arr = rd32(g_mem, md + 0x19);
    int n = (int32_t)rd32(g_mem, md + 0x21);
    for (int i = 0; arr && i < n && i < 2000; i++) {
        uint32_t e = arr + (uint32_t)i * 0x69u;
        if (is_our(rd32(g_mem, e))) return e;
    }
    return 0;
}

static int entry_over(uint32_t e) { return e && (g_mem[e + 0x67] == 2 || g_mem[e + 0x67] == 8); }

/* The clock jumps past the end of the second half (990 + 127 keeps any added time drawn later in the same tick,
 * 0x6b9f96, below it), so the next tick is full time. In the first half the half-time score is the score now. */
static void jump_to_full_time(uint32_t eng, int minute)
{
    uint32_t log = rd32(g_mem, eng + 0x8f7au), fx = rd32(g_mem, eng + 0x4792u);
    end_log_before = log ? (int16_t)rd16(g_mem, log + 6) : 0;
    end_eng = eng;
    end_min = minute;
    if ((int16_t)rd16(g_mem, eng + ENG_PERIOD_END) == 495 && fx) {
        g_mem[fx + 0x45] = g_mem[eng + 0xf5bdu];
        g_mem[fx + 0x46] = g_mem[eng + 0xf5f3u];
    }
    fprintf(stderr, "recomp: liga: the friendly ends at %d' (tick %d, period end %d)\n", minute,
            (int16_t)rd16(g_mem, eng + ENG_CLOCK), (int16_t)rd16(g_mem, eng + ENG_PERIOD_END));
    wr16(g_mem, eng + ENG_CLOCK, 990 + 127);
    wr16(g_mem, eng + ENG_PERIOD_END, 990);
    g_mem[eng + ENG_ADDED] = 0;
    end_state = 1;
}

/* After that full time: the clock back to the minute (record +0x4d "last minute" = the minute, as 90 for a whole
 * match), and every log entry and player minute byte (MATCH_PLAYER +0x17/+0x20/+0x21/+0x22, engine + 0x4796 + k *
 * 0x1be, which fill_match_record 0x729ff0 copies) after the jump put on the last minute. */
static void end_fixup(uint32_t eng)
{
    if (end_state != 1 || eng != end_eng) return;
    end_state = 2;
    int m = end_min - 1;                                   /* stored minute, shown as the limit */
    wr16(g_mem, eng + ENG_CLOCK, (uint16_t)(end_min * 11));
    uint32_t log = rd32(g_mem, eng + 0x8f7au);
    int n = log ? (int16_t)rd16(g_mem, log + 6) : 0;
    for (int i = end_log_before; i < n && i < 700; i++) {
        uint32_t e = log + 0x720u + 14u * (uint32_t)i;
        if (g_mem[e + 4] > m) g_mem[e + 4] = (uint8_t)m;
    }
    static const int fields[4] = {0x17, 0x20, 0x21, 0x22};
    for (int k = 0; k < 40; k++) {
        uint32_t mp = eng + 0x4796u + (uint32_t)k * 0x1beu;
        for (int f = 0; f < 4; f++)
            if (g_mem[mp + fields[f]] != 0xff && g_mem[mp + fields[f]] > m) g_mem[mp + fields[f]] = (uint8_t)m;
    }
}

/* The limit of the job: checked inside the tick, from the game's random (RT_WRAP 0x90cfc0 in user32.c), which the
 * engine calls many times a tick, so the match ends right at the limit, watched or played in the background. */
extern uint32_t (*win_random_hook)(uint32_t esp, uint32_t edi, uint32_t result);
static uint32_t limit_entry;
static uint32_t liga_random(uint32_t esp, uint32_t edi, uint32_t result)
{
    (void)esp; (void)edi;
    if (limit_min <= 0 || end_state || phase != P_RUN) return result;
    if (!rd32(g_mem, MATCH_DAY)) { limit_entry = 0; return result; }
    if (!limit_entry) limit_entry = our_entry();
    uint32_t eng = limit_entry ? rd32(g_mem, limit_entry + 0x57) : 0;
    if (!eng) return result;
    int tick = (int16_t)rd16(g_mem, eng + ENG_CLOCK), end = (int16_t)rd16(g_mem, eng + ENG_PERIOD_END);
    /* in the first half's added time the clock passes 495..519 before the second half restarts at 495 */
    if (tick >= limit_min * 11 && (end == 990 || (end == 495 && limit_min <= 45))) jump_to_full_time(eng, limit_min);
    return result;
}

/* ---------- a human who drops: hold the days and pause the match (part 1 of the same doc) ----------
 * View block V = [entry + 0x5b]: +0x05 + 4*ch / byte +0x105 the viewers, +0x45 + 4*ch / +0x106 ready, +0xc5 + 4*ch /
 * byte +0x108 the pause flags and count. While the count is not 0, MATCH_DAY 0x6b55c0 does not step the engine
 * (0x6b5657); the other human's match screen shows "Paused" (0x725b54). Channel 0 (the host) is never a viewer, so
 * its flag is ours. */
#define MATCH_SCREEN 0x718e90u          /* build of the match screen */
#define FN_OPEN_MATCH 0x718aa0u         /* cdecl (staff, entry) */
#define FN_SCREENS_BASE 0x803d80u       /* thiscall SCREENS () */
#define SCREENS 0xb74450u
#define CUR_CHANNEL 0xb77c7au
#define TOP_SCREEN(ch) (CHANNEL_RECORDS + 0x0eu + 0x300u * (uint32_t)(ch))

static uint32_t paused_view;

static void pause_match(uint32_t e, int on)
{
    uint32_t v = e ? rd32(g_mem, e + 0x5b) : 0;
    if (v != paused_view && paused_view) paused_view = 0;     /* the match day ended */
    if (!v) return;
    if (on && !paused_view) {
        wr32(g_mem, v + 0xc5, 1);
        g_mem[v + 0x108]++;
        paused_view = v;
        fprintf(stderr, "recomp: liga: match paused\n");
    } else if (!on && paused_view == v) {
        wr32(g_mem, v + 0xc5, 0);
        if (g_mem[v + 0x108]) g_mem[v + 0x108]--;
        paused_view = 0;
        fprintf(stderr, "recomp: liga: match resumed\n");
    }
}

/* The channel (>= 1) whose resumed manager runs this club, with the staff; 0 none. */
static int channel_of(uint32_t club, uint32_t *staff_out)
{
    for (int ch = 1; ch < 16; ch++) {
        int count = (int16_t)rd16(g_mem, CHANNEL_COUNTS + (uint32_t)ch * 2);
        for (int r = 0; r < count && r < 16; r++) {
            uint32_t st = rd32(g_mem, CHANNEL_RECORDS + (uint32_t)ch * 0x300u + (uint32_t)r * 0x30u + 2);
            if (st && g_mem[st + STAFF_STATE] == 1 && rd32(g_mem, st + STAFF_CLUB) == club) {
                if (staff_out) *staff_out = st;
                return ch;
            }
        }
    }
    return 0;
}

/* This channel watches the match, running (top screen the match screen of our entry, state 4). */
static int watching(int ch, uint32_t e)
{
    uint32_t node = rd32(g_mem, TOP_SCREEN(ch));
    return node && rd32(g_mem, node) == MATCH_SCREEN && rd32(g_mem, node + 0x14) == e && rd32(g_mem, node + 0x1c) == 4;
}

/* The full statistics of the match for the site (docs/research/2026-11-09-liga-match-stats.md): the team blocks
 * (Estatisticas Jogo 0x71e750, Zonas Accao 0x720a32), the player rows (Dados <club> 0x721cd0) and the commentary,
 * each logged entry through its own text function 0x6d8d10 (thiscall, entry, record, fixture id, line; ret 0x10). */
#define FN_EVENT_TEXT 0x6d8d10u

static uint32_t row_of(uint32_t rec, int side, int slot);
static uint32_t row_staff(uint32_t row);

static int pct(uint32_t tb, uint32_t won, uint32_t all)
{
    int a = (int16_t)rd16(g_mem, tb + all), w = (int16_t)rd16(g_mem, tb + won);
    return a > 0 ? w * 100 / a : -1;
}

/* live: the same lines while the match runs, for the site's live match screen (aovivo.txt, every few seconds from
 * liga_hold). The game keeps the record of a running match current itself: the commentary step fills it
 * (fill_match_record 0x729ff0 called at 0x6b55ae and 0x6b591c), and the live tabs read it ([entry + 0x5f]). The live
 * file adds the minute, the score so far (the record's goal events: +0x57, 4 bytes each: side, slot, type, minute)
 * and those events. */
/* The live screen's timing: when each entry of the engine's log appeared (host ms since the first one), noted at each
 * commentary step (one per shown line) and engine step, so that the site shows the lines spaced as the coaches saw them.
 * Their texts are kept once made (FN_EVENT_TEXT for each new entry only). A new engine (leg 2, or a restart) starts over. */
#define LIVE_MAX 700
static uint64_t live_t0, live_ent_t[LIVE_MAX];
static char *live_ent_txt[LIVE_MAX];
static int live_ent_n;
static uint32_t live_eng;
static void live_note(uint32_t eng)
{
    uint32_t log = eng ? rd32(g_mem, eng + 0x8f7au) : 0;
    int n = log ? (int16_t)rd16(g_mem, log + 6u) : 0;
    uint64_t now = SDL_GetTicks64();
    if (eng != live_eng || n < live_ent_n) {
        for (int i = 0; i < LIVE_MAX; i++) { free(live_ent_txt[i]); live_ent_txt[i] = NULL; }
        live_eng = eng; live_ent_n = 0; live_t0 = now;
    }
    for (; live_ent_n < n && live_ent_n < LIVE_MAX; live_ent_n++) live_ent_t[live_ent_n] = now - live_t0;
}

static void write_stats_file(uint32_t eng, uint32_t rec, uint32_t fix, int live, int over)
{
    char path[1100], final[1100];
    out_path(path, sizeof path, live ? "aovivo.txt.tmp" : leg_file("stats.txt"));
    out_path(final, sizeof final, "aovivo.txt");
    FILE *f = fopen(path, "w");
    if (!f) return;
    int home_first = rd32(g_mem, fix + 0x1c) == leg_home();
    const char *side_name[2] = {home_first ? "home" : "away", home_first ? "away" : "home"};
    if (live) {
        int goals[2] = {0, 0};
        fprintf(f, "leg=%d\nminute=%d\nover=%d\n", cur_leg ? cur_leg : leg_of(fix), over ? g_mem[rec + 0x4d] + 1 : live_minute, over);   /* +0x4d: the last minute */
        for (int i = 0; i < 50; i++) {
            uint32_t e = rec + 0x57u + 4u * (uint32_t)i;
            if (g_mem[e] == 0xff) break;
            int side = g_mem[e], slot = g_mem[e + 1], type = g_mem[e + 2], minute = g_mem[e + 3] + 1;
            const char *t = type == 1 ? "goal" : type == 2 ? "own" : type == 3 ? "pen" : type == 5 ? "red" : type == 6 ? "injury" : NULL;
            if (!t || side > 1) continue;
            if (type == 1 || type == 3) goals[side]++;
            if (type == 2) goals[!side]++;
            uint32_t st = row_staff(row_of(rec, side, slot));
            fprintf(f, "event=%s;%s;%d;%s\n", side_name[side], t, minute, st ? staff_name(st) : "");
        }
        fprintf(f, "score=%d;%d\n", home_first ? goals[0] : goals[1], home_first ? goals[1] : goals[0]);
        /* the kit colours of each club (0x53b640, cdecl (club, kit 1, u16 *fg, u16 *bg), RGB565), as the game paints
         * the club's name on its screens */
        if (!scratch) scratch = win_static_alloc(0x400);
        for (int sd = 0; sd < 2; sd++) {
            uint32_t club = rd32(g_mem, fix + (sd ? 0x20u : 0x1cu));
            if (!club) continue;
            wr16(g_mem, scratch + 0x3f0, 0); wr16(g_mem, scratch + 0x3f2, 0);
            uint32_t a[4] = {club, 1, scratch + 0x3f0, scratch + 0x3f2};
            call_c(0x53b640u, 4, a);
            uint16_t fg = rd16(g_mem, scratch + 0x3f0), bg = rd16(g_mem, scratch + 0x3f2);
            #define RGB(c) ((c) >> 11 & 31) * 255 / 31, ((c) >> 5 & 63) * 255 / 63, ((c) & 31) * 255 / 31
            fprintf(f, "colours=%s;%02x%02x%02x;%02x%02x%02x\n", side_name[sd], RGB(fg), RGB(bg));
            #undef RGB
        }
        /* yellow cards: the engine log's entries 8185 (side +6, slot +5, minute +4), as record_match reads them */
        uint32_t lg = eng ? rd32(g_mem, eng + 0x8f7au) : 0;
        int ln = lg ? (int16_t)rd16(g_mem, lg + 6u) : 0;
        for (int i = 0; i < ln && i < 700; i++) {
            uint32_t e = lg + 0x720u + 14u * (uint32_t)i;
            int sd = (int8_t)g_mem[e + 6], sl = (int8_t)g_mem[e + 5];
            if (rd16(g_mem, e) - 8000 != 185 || sd < 0 || sd > 1 || sl < 0 || sl > 19) continue;
            uint32_t st = row_staff(row_of(rec, sd, sl));
            if (st) fprintf(f, "event=%s;yellow;%d;%s\n", side_name[sd], g_mem[e + 4] + 1, staff_name(st));
        }
    }
    uint32_t tb0 = rec + 0x11f, tb1 = rec + 0x11f + 0x625;
    int ph = g_mem[tb0 + 0x22], pa = g_mem[tb1 + 0x22];
    int poss = ph && pa ? ph : 50;
    for (int sd = 0; sd < 2; sd++) {
        uint32_t tb = sd ? tb1 : tb0;
        int shots = g_mem[tb + 8], on = g_mem[tb + 9];
        int head = pct(tb, 0x1b, 0x19);
        if (sd) head = pct(tb0, 0x1b, 0x19) < 0 ? -1 : 100 - pct(tb0, 0x1b, 0x19);   /* as the panel shows it (0x71eed1) */
        fprintf(f, "team=%s;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d\n", side_name[sd], shots, on, shots - on,
                g_mem[tb + 0xa], g_mem[tb + 0xb], g_mem[tb + 0xc], g_mem[tb + 0xd], g_mem[tb + 0xe], g_mem[tb + 0xf],
                g_mem[tb + 0x10], pct(tb, 0x13, 0x11), pct(tb, 0x17, 0x15), head, sd ? 100 - poss : poss);
    }
    for (int sd = 0; sd < 2; sd++)
        for (int slot = 0; slot < 20; slot++) {
            uint32_t row = row_of(rec, sd, slot), st = row_staff(row);
            if (!st) continue;
            int on_min = g_mem[row + 0x32];
            if (slot >= 11 && on_min == 0xff) continue;          /* on the bench, never came on */
            int shirt = g_mem[row + 0x1c] ? g_mem[row + 0x1c] : slot + 1;
            int cap = slot == g_mem[(sd ? tb1 : tb0) + 0x34];
            #define MIN1(b) (g_mem[row + (b)] == 0xff ? -1 : g_mem[row + (b)] + 1)
            fprintf(f, "player=%s;%d;%d;%s;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d;%d\n",
                    side_name[sd], slot, shirt, staff_name(st), cap, g_mem[row + 0x35], g_mem[row + 0x21], g_mem[row + 0x27],
                    g_mem[row + 0x25], g_mem[row + 0x26], g_mem[row + 0x3e], g_mem[row + 0x3f], g_mem[row + 0x40],
                    g_mem[row + 0x41], g_mem[row + 0x42], g_mem[row + 0x43], g_mem[row + 0x44], g_mem[row + 0x45],
                    g_mem[row + 0x46], g_mem[row + 0x47], g_mem[row + 0x28], g_mem[row + 0x29], g_mem[row + 0x2a],
                    g_mem[row + 0x2b], (int8_t)g_mem[row + 0x20], g_mem[row + 0x2c], g_mem[row + 0x2d],
                    slot >= 11 ? MIN1(0x32) : 0, MIN1(0x30), MIN1(0x33), MIN1(0x34));
            #undef MIN1
        }
    uint32_t log = eng ? rd32(g_mem, eng + 0x8f7au) : 0;
    int n = log ? (int16_t)rd16(g_mem, log + 6u) : 0;
    uint32_t fid = rd32(g_mem, fix);
    if (live) live_note(eng);
    for (int i = 0; i < n && i < 700; i++) {
        uint32_t e = log + 0x720u + 14u * (uint32_t)i;
        if (live && i < live_ent_n && live_ent_txt[i]) {    /* made before: the same lines, with when they appeared */
            for (char *l = live_ent_txt[i]; *l;) {
                char *nl = strchr(l, '\n');
                fprintf(f, "linet=%d;%d;%llu;%.*s\n", g_mem[e + 4] + 1, rd16(g_mem, e) - 8000, (unsigned long long)live_ent_t[i],
                        (int)(nl ? nl - l : (long)strlen(l)), l);
                if (!nl) break;
                l = nl + 1;
            }
            continue;
        }
        char all[8 * 600] = "";
        size_t used = 0;
        for (int line = 0; line < 8; line++) {
            uint32_t a[4] = {e, rec, fid, (uint32_t)line};
            uint32_t t = call_this(FN_EVENT_TEXT, log, 4, a);
            if (!t || !g_mem[t]) break;
            char u[600];
            to_utf8((const char *)g_mem + t, u, sizeof u);
            if (live) {
                fprintf(f, "linet=%d;%d;%llu;%s\n", g_mem[e + 4] + 1, rd16(g_mem, e) - 8000,
                        (unsigned long long)(i < live_ent_n ? live_ent_t[i] : SDL_GetTicks64() - live_t0), u);
                used += (size_t)snprintf(all + used, sizeof all - used, "%s%s", used ? "\n" : "", u);
            } else fprintf(f, "line=%d;%d;%s\n", g_mem[e + 4] + 1, rd16(g_mem, e) - 8000, u);
        }
        if (live && i < live_ent_n && used) live_ent_txt[i] = strdup(all);
    }
    fclose(f);
    if (live) { remove(final); rename(path, final); return; }
    fprintf(stderr, "recomp: liga: statistics written (%d log entries)\n", n);
}

static void write_stats(uint32_t eng, uint32_t rec, uint32_t fix) { write_stats_file(eng, rec, fix, 0, 1); }

void o_007293f0(void);

/* Match_Stats::record_match, thiscall (engine, record): the engine and its log are alive. */
RT_WRAP(007293f0, liga_record_match)
{
    uint32_t eng = rt_arg(0), rec = rt_arg(1);
    uint32_t fix = eng ? rd32(g_mem, eng + 0x4792u) : 0;
    if (phase == P_RUN && is_our(fix)) {
        cur_leg = leg_of(fix);
        end_fixup(eng);                                     /* an early end: the minutes after the limit */
        card_n = 0;
        card_record = rec;
        uint32_t ev = rd32(g_mem, eng + 0x8f7au);
        int n = ev ? (int16_t)rd16(g_mem, ev + 6u) : 0;
        for (int i = 0; i < n && i < 700 && card_n < 64; i++) {
            uint32_t e = ev + 0x720u + 14u * (uint32_t)i;
            int id = rd16(g_mem, e) - 8000;
            if (id == 185 || id == 183) {
                Card *c = &cards[card_n++];
                c->minute = g_mem[e + 4] + 1;
                c->slot = (int8_t)g_mem[e + 5];
                c->side = (int8_t)g_mem[e + 6];
                c->second = id == 183;
            }
        }
        /* The tactics the match used: copied into the engine at kick-off (MATCH_MAN::init 0x6db869). */
        save_tct(eng + 0x91e2u, leg_file("tatica_mandante.tct"));
        save_tct(eng + 0x91e2u + 0x18e3u, leg_file("tatica_visitante.tct"));
        save_blk(eng + 0x91e2u, leg_file("tatica_mandante.blk"));
        save_blk(eng + 0x91e2u + 0x18e3u, leg_file("tatica_visitante.blk"));
        if (var_n) var_take(eng, 0);   /* a VAR still waiting: the tactics of this match */
        o_007293f0();
        if (!rt_unwinding) { write_stats(eng, rec, fix); write_stats_file(eng, rec, fix, 1, 1); }
        return;
    }
    o_007293f0();
}

static uint32_t row_of(uint32_t rec, int side, int slot)
{
    return rec + 0x11fu + 0x625u * (uint32_t)side + 0x71u + 0x49u * (uint32_t)slot;
}

static uint32_t row_staff(uint32_t row)
{
    int32_t id = (int32_t)rd32(g_mem, row);
    if (id < 0 || id >= (int32_t)rd32(g_mem, STAFF_COUNT)) return 0;
    return rd32(g_mem, STAFF_TABLE) + (uint32_t)id * STAFF_SIZE;
}

static void report(uint32_t fix, uint32_t entry, uint32_t rec)
{
    char path[1100];
    out_path(path, sizeof path, leg_file("result.txt"));
    FILE *f = fopen(path, "w");
    if (!f) return;
    int home_first = rd32(g_mem, fix + 0x1c) == leg_home();  /* the fixture's home is the leg's home */
    const char *side_name[2] = {home_first ? "home" : "away", home_first ? "away" : "home"};
    int8_t g[8];
    for (int i = 0; i < 8; i++) g[i] = (int8_t)g_mem[entry + 4 + 0x43 + i];
    int hg = g[4] >= 0 ? g[4] : g[0], ag = g[5] >= 0 ? g[5] : g[1];   /* after extra time when played */
    fprintf(f, "fixture_home=%s\nfixture_away=%s\n", club_name(rd32(g_mem, fix + 0x1c)), club_name(rd32(g_mem, fix + 0x20)));
    fprintf(f, "hg=%d\nag=%d\n", home_first ? hg : ag, home_first ? ag : hg);
    if (g[6] >= 0) fprintf(f, "hp=%d\nap=%d\n", home_first ? g[6] : g[7], home_first ? g[7] : g[6]);
    fprintf(f, "record=%d\nleg=%d\n", (int32_t)rd32(g_mem, fix + 8), cur_leg);
    if (interrupted_min) fprintf(f, "interrupted=%d\n", interrupted_min);
    if (limit_min) fprintf(f, "limit=%d\n", limit_min);
    for (int i = 0; i < drop_n; i++)
        fprintf(f, "drop=%s;%s;%d;%d\n", drops[i].side, drops[i].who, drops[i].minute, drops[i].back_s);
    for (int i = 0; i < 50; i++) {
        uint32_t e = rec + 0x57u + 4u * (uint32_t)i;
        if (g_mem[e] == 0xff) break;
        int side = g_mem[e], slot = g_mem[e + 1], type = g_mem[e + 2], minute = g_mem[e + 3] + 1;
        const char *t = type == 1 ? "goal" : type == 2 ? "own" : type == 3 ? "pen" : type == 5 ? "red" : type == 6 ? "injury" : NULL;
        if (!t || side > 1) continue;
        uint32_t st = row_staff(row_of(rec, side, slot));
        if (!st) continue;
        fprintf(f, "event=%s;%s;%d;%s;\n", side_name[side], t, minute, staff_name(st));
    }
    for (int i = 0; i < card_n; i++) {
        if (cards[i].second || cards[i].side < 0 || cards[i].side > 1) continue;  /* a second yellow is in the red event */
        uint32_t st = row_staff(row_of(rec, cards[i].side, cards[i].slot));
        if (st) fprintf(f, "event=%s;yellow;%d;%s;\n", side_name[cards[i].side], cards[i].minute, staff_name(st));
    }
    /* Injuries of this match with their length (Injury +0x09 the fixture id, +0x28 days to full fitness). */
    uint32_t inj = rd32(g_mem, INJURY), fid = rd32(g_mem, fix);
    for (int s = 0; s < 2; s++)
        for (int r = 0; r < 20; r++) {
            uint32_t row = row_of(rec, s, r), st = row_staff(row);
            if (!st) continue;
            int rating = g_mem[row + 0x35];
            if (rating > 0 && rating <= 10) fprintf(f, "rating=%s;%s;%d\n", side_name[s], staff_name(st), rating);
            if (!g_mem[row + 0x1f]) continue;
            uint32_t a[1] = {st};
            uint32_t ir = inj ? call_this(FN_INJURY_OF, inj, 1, a) : 0;
            if (!ir || rd32(g_mem, ir + 9) != fid) continue;
            fprintf(f, "injury=%s;%s;%d\n", side_name[s], staff_name(st), (int16_t)rd16(g_mem, ir + 0x28));
        }
    fclose(f);
    fprintf(stderr, "recomp: liga: result %d x %d written\n", home_first ? hg : ag, home_first ? ag : hg);
}

void o_006b5f00(void);

/* ---------- a cup tie: between the legs (docs/research/2026-11-10-liga-two-legs.md) ----------
 * Fitness record [[0xb63d28]] + staff id * 0x1f: +0 the date of its last update, +0x08 fitness, +0x0a match condition
 * (both 0..10000; get_condition 0x62c590 = +0x08 * +0x0a / 10000), +0x0c fatigue, +0x0e the current injury (-1 none).
 * With the record dated today the lazy daily update 0x62c680 does nothing (0x62c77c). */
static int16_t fatigue_before[2][50];

static uint32_t fitness_rec(uint32_t staff)
{
    uint32_t base = rd32(g_mem, rd32(g_mem, INJURY));
    return base ? base + rd32(g_mem, staff) * 0x1fu : 0;
}

static void save_fatigue(void)
{
    for (int c = 0; c < 2; c++)
        for (int i = 0; i < 50; i++) {
            uint32_t st = rd32(g_mem, (c ? club_away : club_home) + CLUB_SQUAD + (uint32_t)i * 4), fr = st ? fitness_rec(st) : 0;
            fatigue_before[c][i] = fr ? (int16_t)rd16(g_mem, fr + 0x0c) : 0;
        }
}

/* The players' condition at the end of the match, for the screens of the second opening: its save is made at the
 * next human turn, after the night's rest, so the tactics screen there showed the next day's condition. condicao.bin:
 * per player of the match record (the 11 and who came on) the staff id (u32) and the condition in % (the record row
 * +0x20, the "CON" of the site's statistics), taken when the match is applied. report_start writes it back into the
 * fitness record (fitness 100%, match condition = it, so get_condition 0x62c590 gives it), dated today so that the
 * lazy daily update 0x62c680 keeps it. */
static uint32_t row_of(uint32_t rec, int side, int slot);
static uint32_t row_staff(uint32_t row);
static void save_condition(uint32_t rec, const char *name)
{
    char p[1100];
    out_path(p, sizeof p, name);
    FILE *f = fopen(p, "wb");
    if (!f) return;
    int n = 0;
    for (int sd = 0; sd < 2; sd++)
        for (int slot = 0; slot < 20; slot++) {
            uint32_t row = row_of(rec, sd, slot), st = row_staff(row);
            if (!st || (slot >= 11 && g_mem[row + 0x32] == 0xff)) continue;   /* on the bench, never came on */
            int8_t cond = (int8_t)g_mem[row + 0x20];
            if (cond <= 0 || cond > 100) continue;
            uint32_t id = rd32(g_mem, st);
            fwrite(&id, 4, 1, f);
            fwrite(&cond, 1, 1, f);
            n++;
        }
    fclose(f);
    fprintf(stderr, "recomp: liga: condition of %d players at the end of the match saved\n", n);
}
static void restore_condition(const char *name)
{
    char p[1100];
    out_path(p, sizeof p, name);
    FILE *f = fopen(p, "rb");
    if (!f) return;
    uint32_t base = rd32(g_mem, rd32(g_mem, INJURY)), count = rd32(g_mem, STAFF_COUNT), id;
    int8_t cond;
    int n = 0;
    while (base && fread(&id, 4, 1, f) == 1 && fread(&cond, 1, 1, f) == 1) {
        if (id >= count) continue;
        uint32_t fr = base + id * 0x1fu;
        memcpy(g_mem + fr, g_mem + GAME_DATE, 8);     /* dated today: no daily update over it */
        wr16(g_mem, fr + 0x08, 10000);
        wr16(g_mem, fr + 0x0a, (uint16_t)(cond * 100));
        n++;
    }
    fclose(f);
    fprintf(stderr, "recomp: liga: condition at the end of the match put back for %d players\n", n);
}

/* The morning of leg 2 (the human turn of that day, before its match day is built, 0x5cccd0): everyone not injured
 * back to 100%, with the fatigue of before leg 1. */
static void full_condition(void)
{
    int n = 0;
    for (int c = 0; c < 2; c++)
        for (int i = 0; i < 50; i++) {
            uint32_t st = rd32(g_mem, (c ? club_away : club_home) + CLUB_SQUAD + (uint32_t)i * 4);
            if (!st || !rd32(g_mem, st + 0x61)) continue;
            uint32_t fr = fitness_rec(st);
            if (!fr || rd16(g_mem, fr + 0x0e) != 0xffff) continue;
            memcpy(g_mem + fr, g_mem + GAME_DATE, 8);
            wr16(g_mem, fr + 0x08, 10000);
            wr16(g_mem, fr + 0x0a, 10000);
            wr16(g_mem, fr + 0x0c, (uint16_t)fatigue_before[c][i]);
            n++;
        }
    fprintf(stderr, "recomp: liga: leg 2: %d players at full condition\n", n);
}

static void leg2_bans(uint32_t rec)
{
    int days = serial(fr2_day, fr2_year) - serial(today_day(), today_year()) + 1;
    int fixture_home_is_job_home = 1;   /* leg 1: the fixture's home is the job's home */
    for (int i = 0; i < 50; i++) {      /* red cards (type 5, a second yellow too) */
        uint32_t e = rec + 0x57u + 4u * (uint32_t)i;
        if (g_mem[e] == 0xff) break;
        if (g_mem[e + 2] != 5 || g_mem[e] > 1) continue;
        uint32_t st = row_staff(row_of(rec, g_mem[e], g_mem[e + 1]));
        if (st) { ban(st, days); fprintf(stderr, "recomp: liga: %s sent off in leg 1: out of leg 2\n", staff_name(st)); }
    }
    for (int i = 0; i < card_n; i++) {  /* one more yellow for a player on the edge */
        if (cards[i].side < 0 || cards[i].side > 1) continue;
        uint32_t st = row_staff(row_of(rec, cards[i].side, cards[i].slot));
        if (!st) continue;
        const char *side = (cards[i].side == 0) == fixture_home_is_job_home ? "home" : "away";
        for (int h = 0; h < hang_n; h++)
            if (!strcmp(hang_side[h], side) && same_name(staff_name(st), hang_name[h])) {
                ban(st, days);
                fprintf(stderr, "recomp: liga: %s booked in leg 1 with a suspension pending: out of leg 2\n", staff_name(st));
            }
    }
}

/* What belongs to one match: the early end, the drop pause, the live minute. */
static void leg_reset(void)
{
    limit_entry = 0; end_state = 0; end_eng = 0; interrupting = 0; interrupted_min = 0;
    live_started = 0; live_minute = 0; paused_view = 0; held = 0;
    limit_min = 0;                      /* a limit is for leg 1 (the rest of an interrupted leg) */
}

/* A copy of one out file to another, when the other is missing. */
static void out_copy_missing(const char *from, const char *to)
{
    char a[1100], b[1100];
    out_path(a, sizeof a, from);
    out_path(b, sizeof b, to);
    FILE *t = fopen(b, "rb");
    if (t) { fclose(t); return; }
    FILE *f = fopen(a, "rb");
    if (!f) return;
    char tmp[1100];
    snprintf(tmp, sizeof tmp, "%s.tmp", b);
    FILE *o = fopen(tmp, "wb");
    if (o) {
        char buf[8192];
        size_t n;
        while ((n = fread(buf, 1, sizeof buf, f)) > 0) fwrite(buf, 1, n, o);
        fclose(o);
        rename(tmp, b);
        fprintf(stderr, "recomp: liga: %s missing at the result: %s in its place\n", to, from);
    }
    fclose(f);
}

/* match_day_apply_match_result, (entry): once per match of the day, on the host. */
RT_WRAP(006b5f00, liga_apply_result)
{
    uint32_t entry = rt_arg(0);
    uint32_t fix = entry ? rd32(g_mem, entry) : 0, rec = entry ? rd32(g_mem, entry + 0x5fu) : 0;
    int ours = phase == P_RUN && is_our(fix) && rec;
    if (ours) cur_leg = leg_of(fix);
    if (ours && cur_leg == 1 && legs == 2) save_fatigue();
    o_006b5f00();
    if (!ours || rt_unwinding) return;
    if (cur_leg != 2) {
        /* The match record (liga_record_match) did not run for this match (seen on the rest of an interrupted match in a
         * network game, ended early with both coaches dropping at the end): the statistics of the last live picture and
         * the tactics of the kick-off, so the site still gets them. */
        out_copy_missing("aovivo.txt", "stats.txt");
        out_copy_missing("tatica_mandante_inicio.tct", "tatica_mandante.tct");
        out_copy_missing("tatica_visitante_inicio.tct", "tatica_visitante.tct");
    }
    if (cur_leg == 2) record_index2 = (int32_t)rd32(g_mem, fix + 8);
    else record_index = (int32_t)rd32(g_mem, fix + 8);    /* the stored match record (Match_Stats 0x729820) */
    report(fix, entry, rec);
    if (cur_leg == 1 && legs == 2 && !interrupted_min) {
        /* Leg 1 of a cup tie: the days go on to leg 2 (tomorrow). A sending-off, or one more yellow card for a player
         * on the edge of a suspension, is a ban for leg 2 (a friendly's red card makes none, 0x7e8270). */
        leg2_bans(rec);
        leg_reset();
        cur_leg = 2;
        set_msg("jogo de ida terminado; o jogo de volta e amanha (todos com 100% de condicao)");
        write_status("");
        return;
    }
    save_condition(rec, "condicao.bin");
    phase = P_REPORT;
    set_msg("jogo terminado, tirando os prints");
    write_status("");
}

/* ---------- the report's screens ---------- */

enum { S_NONE, S_OPEN_DETAILS, S_OPEN_TACTICS };
static int want_open;
static uint32_t want_club;
static int step, opened;
static uint64_t step_at, nudge_at;

void win_inject_click(int x, int y);

static void click(int x, int y) { win_inject_click(x, y); }

void o_007615d0(void);

/* The menu bar handler, cdecl (s16 widget): most screens' inputs end here. */
RT_WRAP(007615d0, liga_menu_bar)
{
    /* A manager who dropped during the match and took his club back (Manager Status, which passes every widget here,
     * -1 too, 0x820d14): straight back to the match screen as Continue -> "Proceed to the match?" does
     * (0x725d6d..0x725dc5), registered as a viewer and ready (as 0x6b46d3, 0x6b52d1). He presses Kick Off Match and
     * the pause ends when both watch it. */
    int ch = (int16_t)rd16(g_mem, CUR_CHANNEL);
    if (held && paused_view && ch > 0 && ch < 16 && phase == P_RUN) {
        uint32_t e = our_entry(), v = e ? rd32(g_mem, e + 0x5b) : 0, sh = 0, sa = 0;
        int ch_h = channel_of(club_home, &sh), ch_a = channel_of(club_away, &sa);
        uint32_t staff = ch_h == ch ? sh : ch_a == ch ? sa : 0;
        int mine = staff != 0;
        uint32_t node = rd32(g_mem, TOP_SCREEN(ch));
        uint32_t a1[1] = {staff};
        if (v && mine && staff && !entry_over(e) && !(node && rd32(g_mem, node) == MATCH_SCREEN) &&
            !call_this(FN_IS_HOLIDAY, rd32(g_mem, HUMANS), 1, a1)) {
            Cpu saved = cpu;
            cpu.ecx = SCREENS;
            rt_callback(FN_SCREENS_BASE, 0, NULL);
            uint32_t a[2] = {staff, e};
            rt_callback(FN_OPEN_MATCH, 2, a);
            cpu = saved;
            uint32_t at = v + 5u + 4u * (uint32_t)ch;
            if (!rd32(g_mem, at)) { wr32(g_mem, at, 1); g_mem[v + 0x105]++; }
            at = v + 0x45u + 4u * (uint32_t)ch;
            if (!rd32(g_mem, at)) { wr32(g_mem, at, 1); g_mem[v + 0x106]++; }
            fprintf(stderr, "recomp: liga: channel %d back at the match screen\n", ch);
            rt_ret_cdecl((uint32_t)-4);
            return;
        }
    }
    if (want_open) {
        Cpu saved = cpu;
        if (want_open == S_OPEN_DETAILS) {
            uint32_t a[1] = {(uint32_t)record_index};
            rt_callback(FN_OPEN_DETAILS, 1, a);
        } else {
            uint32_t a[6] = {want_club, 0, 0, 0, 0xffffffffu, 0};
            rt_callback(FN_OPEN_TACTICS, 6, a);
        }
        cpu = saved;
        want_open = S_NONE;
        opened = 1;
        rt_ret_cdecl((uint32_t)-4);
        return;
    }
    o_007615d0();
}

/* The steps after the match: {kind, x, y, file}. kind: o open details, t open tactics (x = 0 home, 1 away),
 * c click, s screenshot, w wait. */
typedef struct { char kind; int x, y; const char *file; } Step;
static const Step steps[] = {
    {'o', 0, 0, NULL},
    {'c', 185, 97, NULL}, {'s', 0, 0, "01_panorama_jogo.png"},
    {'c', 358, 97, NULL}, {'s', 0, 0, "02_estatisticas_jogo.png"},
    {'c', 531, 97, NULL}, {'s', 0, 0, "03_zonas_acao.png"},
    {'c', 704, 97, NULL}, {'s', 0, 0, "04_relatorio_jogo.png"},
    {'c', 214, 527, NULL}, {'s', 0, 0, "05_dados_mandante.png"},
    {'c', 445, 527, NULL}, {'s', 0, 0, "06_classificacoes_jogadores.png"},
    {'c', 675, 527, NULL}, {'s', 0, 0, "07_dados_visitante.png"},
    {'t', 0, 0, NULL}, {'s', 0, 0, "08_tatica_mandante.png"}, {'c', 358, 572, NULL},
    {'t', 1, 0, NULL}, {'s', 0, 0, "09_tatica_visitante.png"}, {'c', 358, 572, NULL},
    {0, 0, 0, NULL}};

/* A cup tie's report: the match details of leg 2 after leg 1's screens, its files with "2_" before the name, without
 * the tactics (the clubs' current tactic, already taken). */
static int report_pass;

static void report_screens(uint64_t now)
{
    if (now < step_at) return;
    const Step *s = &steps[step];
    /* leg 2's record: from the job in the second opening (report=1), or the one this network game just played when the
     * screens run here (the managers left the full-time screens before the human turn's save, liga_turn) */
    int rec2 = report_mode ? report_record2 : record_index2;
    if (!s->kind && report_pass == 0 && rec2 >= 0) {
        report_pass = 1;
        record_index = rec2;
        step = 0;
        step_at = now + 2500;
        return;
    }
    if (report_pass == 1 && s->kind == 't') s = &steps[(int)(sizeof steps / sizeof steps[0]) - 1];
    if (!s->kind) {
        char p[1100];
        out_path(p, sizeof p, "done.txt");
        FILE *f = fopen(p, "w");
        if (f) { fputs("ok\n", f); fclose(f); }
        phase = P_DONE;
        set_msg("relatorio pronto");
        write_status("");
        return;
    }
    if (s->kind == 'o' || s->kind == 't') {
        if (!want_open && !opened) {
            if (s->kind == 'o' && record_index < 0) {
                /* no match record: no match screens, the tactics screens still */
                set_msg("o jogo nao tem registro de partida: so os prints das taticas");
                while (steps[step].kind && steps[step].kind != 't') step++;
                step_at = now + 500;
                return;
            }
            want_open = s->kind == 'o' ? S_OPEN_DETAILS : S_OPEN_TACTICS;
            want_club = s->x ? club_away : club_home;
            if (s->kind == 't' && report_mode) {
                /* the kick-off's tactic (formation and eleven as the coach set them), else the one of the end */
                const char *ini = s->x ? "tatica_visitante_inicio.blk" : "tatica_mandante_inicio.blk";
                char q[1100];
                out_path(q, sizeof q, ini);
                FILE *t = fopen(q, "rb");
                if (t) fclose(t);
                restore_blk(want_club, t ? ini : (s->x ? "tatica_visitante.blk" : "tatica_mandante.blk"));
            }
            nudge_at = now + 3000;
            return;
        }
        if (want_open) {
            /* The current screen's input did not reach the menu bar: a left bar click goes there. */
            if (now >= nudge_at) { click(45, 165); nudge_at = now + 4000; }
            return;
        }
        opened = 0;
        step++;
        step_at = now + 2500;
        return;
    }
    if (s->kind == 'c') click(s->x, s->y);
    if (s->kind == 's') {
        char name[64];
        snprintf(name, sizeof name, "%s%s", report_pass ? "2_" : "", s->file);
        save_png(name);
    }
    step++;
    step_at = now + (s->kind == 'c' ? 1800 : 600);
}

/* The friendly is finished in today's match day: MATCH_DAY [0xb67a50], entries at [+0x19], 0x69 bytes, count [+0x21],
 * entry +0 the Fixture, +0x67 the engine state, 2 or 8 = finished (docs/research/2026-11-09-liga-match-result.md). */
static int match_finished(void)
{
    uint32_t md = rd32(g_mem, 0xb67a50u);
    if (!md) return 0;
    uint32_t arr = rd32(g_mem, md + 0x19);
    int n = (int32_t)rd32(g_mem, md + 0x21);
    for (int i = 0; arr && i < n && i < 2000; i++) {
        uint32_t e = arr + (uint32_t)i * 0x69u;
        if (is_our(rd32(g_mem, e))) return g_mem[e + 0x67] == 2 || g_mem[e + 0x67] == 8;
    }
    return 0;
}

/* ---------- a human who drops (docs/research/2026-11-09-liga-disconnect.md) ---------- */


static void add_drop(const char *side, uint32_t staff)
{
    if (drop_n >= 32) return;
    Drop *d = &drops[drop_n++];
    snprintf(d->side, sizeof d->side, "%s", side);
    snprintf(d->who, sizeof d->who, "%s", staff ? staff_name(staff) : "?");
    d->minute = live_started && !end_state ? live_minute : -1;
    d->back_s = -1;
    d->at = SDL_GetTicks64();
    char p[1100];
    out_path(p, sizeof p, "desconexoes.txt");
    FILE *f = fopen(p, "a");
    if (f) { fprintf(f, "drop=%s;%s;%d\n", d->side, d->who, d->minute); fclose(f); }
    char m[256];
    snprintf(m, sizeof m, "jogo pausado: o tecnico %s (%s) desconectou%s", d->who, side, d->minute > 0 ? "" : " antes da partida");
    set_msg(m);
}

static void add_back(const char *side)
{
    for (int i = drop_n - 1; i >= 0; i--)
        if (!strcmp(drops[i].side, side) && drops[i].back_s < 0) {
            drops[i].back_s = (int)((SDL_GetTicks64() - drops[i].at) / 1000);
            char p[1100];
            out_path(p, sizeof p, "desconexoes.txt");
            FILE *f = fopen(p, "a");
            if (f) { fprintf(f, "back=%s;%s;%d\n", side, drops[i].who, drops[i].back_s); fclose(f); }
            char m[256];
            snprintf(m, sizeof m, "o tecnico %s (%s) voltou depois de %d s", drops[i].who, side, drops[i].back_s);
            set_msg(m);
            return;
        }
}

/* cmd.txt from the sidecar: "interromper=1" ends the friendly now (the site's Remarcar after a drop). */
static void read_cmd(void)
{
    char p[1100];
    out_path(p, sizeof p, "cmd.txt");
    FILE *f = fopen(p, "r");
    if (!f) return;
    char line[128];
    int stop = 0;
    while (fgets(line, sizeof line, f)) {
        if (!strncmp(line, "interromper=1", 13)) stop = 1;
        else if (!strncmp(line, "var=", 4) && var_n < 16) var_req[var_n++] = atoi(line + 4);
    }
    fclose(f);
    remove(p);
    if (!stop || interrupting) return;
    uint32_t e = our_entry(), eng = e ? rd32(g_mem, e + 0x57) : 0;
    if ((!eng || entry_over(e)) && legs == 2 && cur_leg == 2 && record_index >= 0 && phase == P_RUN) {
        /* the time is up between the legs (a friendly's hour): leg 1 was played, leg 2 not started. Its result is already
         * sent; the screens of leg 1 are still taken (the save for them at the next human turn, liga_turn) */
        phase = P_REPORT;
        set_msg("tempo esgotado antes do jogo de volta: tirando os prints do jogo de ida");
        write_status("");
        return;
    }
    if (!eng || entry_over(e)) {
        /* nothing played: no result; the sidecar ends the program */
        char q[1100];
        out_path(q, sizeof q, "cancelado.txt");
        FILE *c = fopen(q, "w");
        if (c) { fputs("ok\n", c); fclose(c); }
        set_msg("partida nao iniciada: host encerrado");
        phase = P_DONE;
        write_status("");
        win_quit_now();
        return;
    }
    interrupting = 1;
    interrupted_min = (int16_t)rd16(g_mem, eng + ENG_CLOCK) / 11 + 1;
    jump_to_full_time(eng, interrupted_min);
    pause_match(e, 0);
    held = 0;
    char m[128];
    snprintf(m, sizeof m, "partida interrompida aos %d'", interrupted_min);
    set_msg(m);
    write_status("");
}

/* The live match screen of the site (aovivo.txt): the record as it stands, at most every 0.6 s. Called from the host's
 * input poll and from each commentary step of the match (0x6b55c0): while the match runs the host's own screen loop
 * does not poll (only when the match is paused), but the commentary steps go on, one per line. */
static void live_tick(void)
{
    static uint64_t live_at;
    uint64_t t = SDL_GetTicks64();
    if (phase != P_RUN || report_mode) return;
    uint32_t e = our_entry(), eng = e ? rd32(g_mem, e + 0x57) : 0;
    uint32_t rec = e ? rd32(g_mem, e + 0x5f) : 0, fix = eng ? rd32(g_mem, eng + 0x4792u) : 0;
    if (!eng || !rec || !fix || entry_over(e) || !is_our(fix)) return;
    live_note(eng);                                         /* when each line appeared: at every step */
    if (t - live_at < 600) return;                          /* the file: a few times a second */
    {
        /* The kick-off (the first step of the match): the coaches' tactics as MATCH_MAN::init 0x6db869 copied them into
         * the engine, and the players' condition, for the tactics screens of the second opening (the formation and the
         * eleven as each coach set them, before any change or substitution). Leg 1 only in a cup tie (its screens). */
        static int kick_saved;
        if (!kick_saved && cur_leg != 2 && (int16_t)rd16(g_mem, eng + ENG_CLOCK) > 0) {   /* the ball is rolling */
            kick_saved = 1;
            save_blk(eng + 0x91e2u, "tatica_mandante_inicio.blk");
            save_blk(eng + 0x91e2u + 0x18e3u, "tatica_visitante_inicio.blk");
            save_tct(eng + 0x91e2u, "tatica_mandante_inicio.tct");          /* the files of the end, when they are missing */
            save_tct(eng + 0x91e2u + 0x18e3u, "tatica_visitante_inicio.tct");
            save_condition(rec, "condicao_inicio.bin");
            fprintf(stderr, "recomp: liga: tactics of the kick-off saved (minute %d)\n", (int16_t)rd16(g_mem, eng + ENG_CLOCK) / 11 + 1);
        }
    }
    live_at = t;
    live_started = 1;
    if (!end_state) live_minute = (int16_t)rd16(g_mem, eng + ENG_CLOCK) / 11 + 1;
    write_stats_file(eng, rec, fix, 1, 0);
}

void o_006b55c0(void);

/* The commentary step (thiscall, the human game record; docs/research/2026-10-15-commentary-speed-inventory.md): one
 * per shown line, also while the host's screen loop does not poll. */
RT_WRAP(006b55c0, liga_commentary_step)
{
    o_006b55c0();
    if (!rt_unwinding) live_tick();
}

void o_006b98c0(void);

/* run_match_steps 0x6b98c0 (thiscall on the engine): every path that moves a match on calls it, the network match of
 * remote channels included, so the live file follows the match minute by minute. */
RT_WRAP(006b98c0, liga_engine_step)
{
    o_006b98c0();
    if (!rt_unwinding) live_tick();
}

/* Every input poll in RUN: who is here, the drops, the pause and the held days. */
static void liga_hold(void)
{
    uint32_t sh = 0, sa = 0;
    int h = test_mode || channel_of(club_home, &sh), a = test_mode || channel_of(club_away, &sa);
    static uint32_t last_staff[2];
    if (sh) last_staff[0] = sh;
    if (sa) last_staff[1] = sa;
    uint32_t e = our_entry(), eng = e ? rd32(g_mem, e + 0x57) : 0;
    int over = entry_over(e);
    if (eng) {
        live_started = 1;
        if (!over && !end_state) live_minute = (int16_t)rd16(g_mem, eng + ENG_CLOCK) / 11 + 1;
    }
    if (end_state == 1 && over) { end_fixup(eng); live_minute = end_min; }   /* the screens show the last minute */
    live_tick();
    if (limit_min > 0 && !win_random_hook) win_random_hook = liga_random;
    int changed = 0;
    if (!h != absent_home) { absent_home = !h; changed = 1; if (absent_home) add_drop("home", last_staff[0]); else add_back("home"); }
    if (!a != absent_away) { absent_away = !a; changed = 1; if (absent_away) add_drop("away", last_staff[1]); else add_back("away"); }
    int ch_h = channel_of(club_home, NULL), ch_a = channel_of(club_away, NULL);
    int both_watch = !eng || (watching(ch_h, e) && watching(ch_a, e));
    int hold = !interrupting && !over && (absent_home || absent_away || (paused_view && !both_watch));
    if (!test_mode) pause_match(e, hold);
    if (hold) {
        /* the day and the match day cannot end with a club missing: the host's channel stays not ready and its holiday
         * stamp fresh (as Latest Scores does, 0x71b436..0x71b444), so the holiday continue does not fire */
        g_mem[CHANNEL_RECORDS + 0x1e] = 0;
        uint32_t staff = host_staff();
        if (staff) {
            uint32_t ms = call_c(FN_MS, 0, NULL);
            uint32_t args[2] = {ms, staff};
            call_this(FN_STAMP, rd32(g_mem, HUMANS), 2, args);
        }
    }
    if (hold != held) { held = hold; changed = 1; if (!hold && live_started) set_msg("partida retomada"); }
    if (changed) write_status(!absent_home && !absent_away ? "home,away" : absent_home && absent_away ? "" : absent_home ? "away" : "home");
}

/* ---------- each input poll of the host ---------- */

static void liga_poll(void)
{
    if (phase == P_OFF || phase == P_DONE) return;
    if (report_mode && phase != P_REPORT) return;
    if (!rd32(g_mem, DATA_LOADED) || !rd32(g_mem, HUMANS)) return;
    uint64_t now = SDL_GetTicks64();
    static uint64_t last;
    if (phase == P_REPORT) {
        wr32(g_mem, COUNTDOWN0, 0xffffffffu);              /* the host does not continue by itself */
        if (!report_mode) {
            /* The network game: the screens are taken by the second opening of the game, on the save made at the next
             * human turn (liga_turn). Only when no turn comes (the managers left the full-time screens without going
             * on) they are taken here, after the host's manager is back from holiday: on holiday the left bar asks
             * "Voltar de ferias?" and that box covered every screen. */
            static uint64_t since;
            static int back, kicked;
            if (!since) since = now;
            /* The league's rule: 60 s after the end of the (last) match, the managers who are still in the game are
             * disconnected, so that the host goes on alone to the turn whose save gives the screens. */
            if (!kicked && now - since >= 60000) {
                kicked = 1;
                uint32_t h[16];
                int n = nc_peer_list(h, NULL, NULL, 16);
                for (int i = 0; i < n; i++) nc_kick(h[i]);
                fprintf(stderr, "recomp: liga: 60 s after the match: %d manager(s) disconnected\n", n);
                if (n) { set_msg("fim de jogo: tecnicos desconectados para os prints"); write_status(""); }
            }
            if (now - since < 120000) return;
            if (!back) {
                back = 1;
                uint32_t staff = host_staff();
                uint32_t a[1] = {staff};
                if (staff && call_this(FN_IS_HOLIDAY, rd32(g_mem, HUMANS), 1, a)) holiday(staff, 0);
                step_at = now + 3000;
                set_msg("os tecnicos nao continuaram: tirando os prints aqui mesmo");
                write_status("");
                return;
            }
        }
        report_screens(now);
        return;
    }
    if (phase == P_RUN && club_home && club_away && !prep_mode) liga_hold();
    if (now - last < 1000) return;
    last = now;
    if (phase == P_RUN && !prep_mode) { read_cmd(); var_service(); }
    if (phase != P_RUN && phase != P_WAIT_PLAYERS && phase != P_START) return;
    if (!club_home) club_home = club_by_name(job_home);
    if (!club_away) club_away = club_by_name(job_away);
    if (!live_started) { release_callups(); settle_players(); }   /* no call-up, nobody unhappy, in the two clubs */
    uint32_t staff = host_staff();
    if (!staff) return;
    if (phase == P_WAIT_PLAYERS && prep_mode) {
        /* Preparation (the sidecar's first run): the save goes to the day before the match with nobody joined, the
         * host on holiday, no offer for the two clubs; testrun.c saves it as samesave.sav and ends the program. */
        int year = job_year > 0 ? job_year : today_year();
        int target = serial(job_day >= 0 ? job_day : dmy_to_day(28, 12, year), year) - 1;
        int days = target - serial(today_day(), today_year());
        char p[1100];
        out_path(p, sizeof p, "prep.txt");
        FILE *f = fopen(p, "w");
        if (f) { fprintf(f, days > 0 ? "days=%d\n" : "skip\n", days); fclose(f); }
        if (days <= 0) { set_msg("o save ja esta na vespera do jogo"); win_quit_now(); }
        char v[16];
        snprintf(v, sizeof v, "%d", days);
#ifdef _WIN32
        _putenv_s("RECOMP_SAVE_AFTER_DAYS", v);
#else
        setenv("RECOMP_SAVE_AFTER_DAYS", v, 1);
#endif
        holiday(staff, 1);
        phase = P_RUN;
        snprintf(status_msg, sizeof status_msg, "preparando o save: %d dias ate a vespera do jogo", days);
        fprintf(stderr, "recomp: liga: %s\n", status_msg);
        write_status("");
        if (rd32(g_mem, 0xb77c90u) && rd32(g_mem, 0xb77c80u) == 1) click(705, 572);   /* Finish */
        return;
    }
    if (phase == P_WAIT_PLAYERS) {
        if (!club_home || !club_away) {
            set_msg(!club_home ? "clube mandante nao encontrado no save" : "clube visitante nao encontrado no save");
            write_status("");
            return;
        }
        int h = club_here(club_home), a = club_here(club_away);
        char present[64];
        snprintf(present, sizeof present, "%s%s%s", h ? "home" : "", h && a ? "," : "", a ? "away" : "");
        static char last_present[64] = "-";
        if (strcmp(present, last_present)) {
            snprintf(last_present, sizeof last_present, "%s", present);
            set_msg(h && a ? "os dois tecnicos chegaram" : "esperando os tecnicos");
            write_status(present);
        }
        if (!h || !a) return;
        phase = P_START;
    }
    if (phase == P_START) {
        if (!add_friendly()) { write_status(""); phase = P_DONE; return; }
        apply_heals();
        apply_bans();
        holiday(staff, 1);
        start_day = today_day();

        phase = P_RUN;
        set_msg("amistoso marcado, jogo liberado");
        write_status("home,away");
        if (rd32(g_mem, 0xb77c90u) && rd32(g_mem, 0xb77c80u) == 1) click(705, 572);   /* Finish on Manager Status */
        return;
    }
    if (phase == P_RUN) {
        /* Finish on Manager Status starts the game and can take the host off holiday: keep it on holiday, so that
         * it never holds the days and its club's matches go to its assistant. Not on Manager Status itself. */
        uint32_t top = rd32(g_mem, 0xb74450u + 0x7d4u + 0x0eu);
        uint32_t build = top ? rd32(g_mem, top) : 0;
        uint32_t a[1] = {staff};
        if (build != 0x81ff10u && !call_this(FN_IS_HOLIDAY, rd32(g_mem, HUMANS), 1, a)) {
            holiday(staff, 1);
            fprintf(stderr, "recomp: liga: host on holiday again\n");
        }
        /* A host on holiday continues by itself only through the menu bar's idle path, which some screens do not
         * call (the news screen calls it only for Continue, 0x7896a7..0x7896be; the squad screen on a stop day):
         * after 10 s on such a screen, the host's channel is marked ready (record 0 +0x1e). */
        static uint64_t idle_since;
        if (!held && build && build != 0x81ff10u && !g_mem[0xb74c42u]) {
            if (!idle_since) idle_since = now;
            else if (now - idle_since > 10000) {
                g_mem[0xb74c42u] = 1;
                idle_since = 0;
                fprintf(stderr, "recomp: liga: host screen %#x: ready\n", build);
            }
        } else idle_since = 0;
        static int away_done;                               /* tests: after the first day, the joiners' assistants play */
        if (!away_done && getenv("CM0102_LIGA_TEST_AWAY") && today_day() != start_day) {
            away_done = 1;
            for (uint32_t ch = 1; ch < 16; ch++)
                for (int r = 0; r < (int16_t)rd16(g_mem, CHANNEL_COUNTS + ch * 2) && r < 16; r++) {
                    uint32_t st = rd32(g_mem, CHANNEL_RECORDS + ch * 0x300u + (uint32_t)r * 0x30u + 2);
                    if (st && g_mem[st + STAFF_STATE] == 1) holiday(st, 1);
                }
        }
        /* The match is over but the day waits for the humans (their full-time screens, or players who left with the
         * connection still open): after 90 s on Latest Scores with the match finished, every channel is marked
         * ready (record 0 +0x1e), so the monitor returns and the result is recorded (0x6b481a..0x6b48bc). */
        static uint64_t over_since;
        if (!held && build == 0x71b300u && match_finished()) {
            if (!over_since) over_since = now;
            else if (now - over_since > 90000) {
                for (uint32_t ch = 0; ch < 16; ch++)
                    if ((int16_t)rd16(g_mem, CHANNEL_COUNTS + ch * 2) > 0) g_mem[CHANNEL_RECORDS + ch * 0x300u + 0x1e] = 1;
                over_since = now;
                fprintf(stderr, "recomp: liga: match over, the waiting players are marked ready\n");
            }
        } else over_since = 0;
        static int ticks;
        if (++ticks % 10 == 0) {
            char present[64];
            int h = club_here(club_home), a = club_here(club_away);
            snprintf(present, sizeof present, "%s%s%s", h ? "home" : "", h && a ? "," : "", a ? "away" : "");
            write_status(present);
        }
    }
}

/* The screenshots are not taken in the network game: the joiners' channels (full-time screens, waiting records, players
 * who left) keep the host's own screen loop from the menu bar path the screens need. So, at the first human turn after
 * the result (testrun.c's human turn, a safe place for a save, as the Auto Save), the network game is saved as
 * liga-relatorio.sav and the program ends; the sidecar then loads that save in single player with report=1 and
 * record=<index>, and only the screens run (the path tested without joiners). */
#define SAVE_GAME 0x0082e430u      /* cdecl (path, flags), the Auto Save's call 0x7617d8 with flags 0x16 */
#define GAME_OPTIONS 0xae3138u     /* +0xf: the save folder */

static void liga_turn(void)
{
    static int full_done;
    if (!report_mode && phase == P_RUN && legs == 2 && !full_done && fr2_day >= 0 && today_day() == fr2_day && today_year() == fr2_year) {
        full_done = 1;
        /* an injury of leg 1 ends for leg 2 (the league's rule: injured on the 28th, fit on the 29th); the bans of
         * leg 1 (sent off, or booked with a suspension pending) are bans, not injuries, and stay */
        int healed = 0;
        for (int c = 0; c < 2; c++)
            for (int i = 0; i < 50; i++) {
                uint32_t s = rd32(g_mem, (c ? club_away : club_home) + CLUB_SQUAD + (uint32_t)i * 4);
                if (s && rd32(g_mem, s + 0x61)) healed += heal(s);
            }
        fprintf(stderr, "recomp: liga: leg 2: %d injuries of leg 1 ended\n", healed);
        full_condition();
    }
    if (report_mode || phase != P_REPORT) return;
    static int saved;
    if (saved) return;
    saved = 1;
    char path[512];
    snprintf(path, sizeof path, "%sliga-relatorio.sav", (const char *)(g_mem + rd32(g_mem, GAME_OPTIONS) + 0xf));
    Cpu keep = cpu;
    uint32_t args[2] = {rt_alloc_str(path), 0x16};
    rt_callback(SAVE_GAME, 2, args);
    cpu = keep;
    char p[1100];
    out_path(p, sizeof p, "report.txt");
    FILE *f = fopen(p, "w");
    if (f) {
        fprintf(f, "save=liga-relatorio.sav\nrecord=%d\n", record_index);
        if (record_index2 >= 0) fprintf(f, "record2=%d\n", record_index2);
        fclose(f);
    }
    phase = P_DONE;
    set_msg("resultado salvo; os prints saem numa segunda abertura do jogo");
    write_status("");
    fprintf(stderr, "recomp: liga: saved %s for the screenshots\n", path);
    win_quit_now();
}

/* Report mode: the save of the match is loaded in single player; the human comes back from holiday so that the left
 * bar is a normal one (a click on the manager's item reaches the menu bar handler), then the screens run. */
static void report_start(void)
{
    static int done;
    if (!report_mode || done || phase == P_OFF) return;
    if (!rd32(g_mem, DATA_LOADED) || !rd32(g_mem, HUMANS)) return;
    uint32_t staff = host_staff();
    if (!staff) return;
    if (!club_home) club_home = club_by_name(job_home);
    if (!club_away) club_away = club_by_name(job_away);
    done = 1;
    uint32_t a[1] = {staff};
    if (call_this(FN_IS_HOLIDAY, rd32(g_mem, HUMANS), 1, a)) holiday(staff, 0);
    /* the tactics screens show the kick-off: the condition at the kick-off (condicao_inicio.bin), else the end's */
    {
        char q[1100];
        out_path(q, sizeof q, "condicao_inicio.bin");
        FILE *t = fopen(q, "rb");
        if (t) fclose(t);
        restore_condition(t ? "condicao_inicio.bin" : "condicao.bin");
    }
    record_index = report_record;
    phase = P_REPORT;
    step = 0;
    step_at = SDL_GetTicks64() + 5000;
    set_msg("tirando os prints");
    write_status("");
}

/* offers.c: no transfer or loan offer that touches the two clubs (as buyer or seller), from the load on. */
extern int (*offers_liga_block)(uint32_t buyer, uint32_t seller);
static int liga_offer_block(uint32_t buyer, uint32_t seller)
{
    if (phase == P_OFF || !club_home || !club_away) return 0;
    int b = buyer == club_home || buyer == club_away || seller == club_home || seller == club_away;
    if (b) fprintf(stderr, "recomp: liga: offer blocked (%s -> %s)\n", buyer ? gstr(buyer + CLUB_SHORT) : "?",
                   seller ? gstr(seller + CLUB_SHORT) : "?");
    return b;
}

extern void (*win_liga_poll)(void);
/* Roster mode: the squads of the league's clubs in the save (name and best position, engine_fit.c), for the site's
 * team pages; written to roster.txt, then the program ends. */
static void roster_dump(void)
{
    if (!roster_mode || phase != P_WAIT_PLAYERS || !rd32(g_mem, DATA_LOADED) || !rd32(g_mem, CLUB_COUNT)) return;
    char path[1100];
    out_path(path, sizeof path, "roster.txt");
    FILE *f = fopen(path, "w");
    if (!f) { win_quit_now(); return; }
    for (int t = 0; t < roster_n; t++) {
        uint32_t club = club_by_name(roster_team[t]);
        fprintf(f, "club=%s;%s\n", roster_team[t], club ? club_name(club) : "");
        if (!club) continue;
        for (int i = 0; i < 50; i++) {
            uint32_t st = rd32(g_mem, club + CLUB_SQUAD + (uint32_t)i * 4);
            uint32_t pd = st ? rd32(g_mem, st + 0x61) : 0;
            if (!pd) continue;
            int fit = 0;
            uint16_t code = engine_best_position(pd, &fit);
            fprintf(f, "p=%s;%s\n", staff_name(st), engine_position_name(code));
        }
    }
    fclose(f);
    phase = P_DONE;
    fprintf(stderr, "recomp: liga: rosters of %d clubs written\n", roster_n);
    win_quit_now();
}

static void poll_all(void)
{
    static int loaded;
    if (!loaded) { loaded = 1; load_job(); }
    roster_dump();
    report_start();
    liga_poll();
}

extern void (*win_liga_turn)(void);
__attribute__((constructor)) static void liga_register(void)
{
    win_liga_poll = poll_all;
    offers_liga_block = liga_offer_block;
    win_liga_turn = liga_turn;
}

/* ---------- only the two clubs of the match for a joiner (docs/research/2026-11-09-liga-select-team.md) ---------- */

#define NETWORK_SESSION 0xb77c90u
#define HOST_FLAG 0xb77c80u
#define CURRENT_CHANNEL 0xb77c7au
#define FN_TITLE 0x839570u          /* cdecl (): the game's title text */
#define FN_CONFIRM 0x591840u        /* confirm_push, 7 arguments */

/* The rule applies on a remote channel of the hosted game, once the clubs are known. */
static int restrict_on(void)
{
    if (phase == P_OFF || !club_home || !club_away) return 0;
    if (!rd32(g_mem, NETWORK_SESSION) || rd32(g_mem, HOST_FLAG) != 1) return 0;
    uint32_t ch = (uint32_t)(int16_t)rd16(g_mem, CURRENT_CHANNEL);
    if (ch >= 16) return 0;
    return (int16_t)rd16(g_mem, CHANNEL_RECORDS + ch * 0x300u) != 0;
}

/* The channel already holds a manager of one of the two clubs (one player, one club). */
static int channel_has_club(void)
{
    uint32_t ch = (uint32_t)(int16_t)rd16(g_mem, CURRENT_CHANNEL);
    int count = (int16_t)rd16(g_mem, CHANNEL_COUNTS + ch * 2);
    for (int r = 0; r < count && r < 16; r++) {
        uint32_t staff = rd32(g_mem, CHANNEL_RECORDS + ch * 0x300u + (uint32_t)r * 0x30u + 2);
        if (!staff || g_mem[staff + STAFF_STATE] != 1) continue;
        uint32_t c = rd32(g_mem, staff + STAFF_CLUB);
        if (c == club_home || c == club_away) return 1;
    }
    return 0;
}

static int club_allowed(uint32_t club)
{
    return (club == club_home || club == club_away) && !channel_has_club();
}

static uint32_t guest_text(int k, const char *s)
{
    static uint32_t buf[3];
    if (!buf[k]) buf[k] = win_static_alloc(256);
    snprintf((char *)g_mem + buf[k], 256, "%s", s);
    return buf[k];
}

static void refuse(void)
{
    char text[256];
    snprintf(text, sizeof text, "Nesta partida da liga voc\xea s\xf3 pode escolher %s ou %s, e s\xf3 um deles.",
             gstr(club_home + CLUB_LONG), gstr(club_away + CLUB_LONG));
    Cpu saved = cpu;
    uint32_t title = rt_callback(FN_TITLE, 0, NULL);
    uint32_t args[7] = {title, guest_text(0, "Clube Indispon\xedvel"), guest_text(1, text), 0,
                        rd16(g_mem, 0xae3184u), rd16(g_mem, 0xae31a8u), 0};
    rt_callback(FN_CONFIRM, 7, args);
    cpu = saved;
}

void o_00822a60(void);

/* open_take_control_confirm, cdecl (club): the only way to take a club in a network game. */
RT_WRAP(00822a60, liga_take_control)
{
    uint32_t club = rt_arg(0);
    if (!restrict_on() || club_allowed(club)) { o_00822a60(); return; }
    refuse();
    rt_ret_cdecl(0);
}

static int in_select_team;
void o_00822260(void);
void o_00544820(void);

/* The Select Team build, cdecl (): while it runs, only the two clubs can be managed (the list shows only them). */
RT_WRAP(00822260, liga_select_team_build)
{
    in_select_team = restrict_on();
    o_00822260();
    in_select_team = 0;
}

/* club_can_be_managed, cdecl (club), returns AL; 19 other callers keep the original answer. */
RT_WRAP(00544820, liga_club_can_be_managed)
{
    uint32_t club = rt_arg(0);
    if (in_select_team && club != club_home && club != club_away) { rt_ret_cdecl(0); return; }
    o_00544820();
}

void o_00820950(void);

/* Manager Status input, cdecl (s16 widget): a joiner may resume only a manager of the two clubs. */
RT_WRAP(00820950, liga_manager_status_input)
{
    int16_t w = (int16_t)rt_arg(0);
    if (w >= 0 && restrict_on()) {
        uint32_t ch = (uint32_t)(int16_t)rd16(g_mem, CURRENT_CHANNEL);
        uint32_t display = rd32(g_mem, 0xb74c4cu + 0x300u * ch);
        int id = display ? (int16_t)rd16(g_mem, display + 0xba966u + 0x18cu * (uint32_t)w) : 0;
        if (id == 0x18) {
            uint32_t staff = rd32(g_mem, display + 0xba9a6u + 0x18cu * (uint32_t)w);
            if (staff && !club_allowed(rd32(g_mem, staff + STAFF_CLUB))) { refuse(); rt_ret_cdecl((uint32_t)-4); return; }
        }
    }
    o_00820950();
}

/* ---------- no injury outside the match for the two clubs ---------- */

/* Injury::add_injury 0x62d250, thiscall (char type, int backdate, Staff *player, Fixture*, int, int, char, int),
 * ret 0x20, the injury index or -1 (docs/research/function-map/injury.cpp.md). Its callers are the training and daily
 * checks, the illness outbreak, the new game and the match (Injury::apply_match_effects 0x62c080, call at 0x62c28a).
 * For a player of the two clubs, from the load until the match is played, only the match's own injuries go in:
 * the others answer -1, as the original does for a player that gets no injury (0x62dc82). */
#define MATCH_INJURY_RETURN 0x62c28fu

static int in_squad(uint32_t club, uint32_t staff)
{
    if (!club) return 0;
    for (int i = 0; i < 50; i++)
        if (rd32(g_mem, club + CLUB_SQUAD + (uint32_t)i * 4) == staff) return 1;
    return 0;
}

/* The call-ups of the two clubs' players are taken back (NationalTeams::remove_player_from_squad 0x7762f0 without its
 * nation lookup: the player's national side is staff +0x24, the one add_player_to_squad 0x776250 sets; out of its tactics
 * through 0x896c60 on the tactics store [0xde1d08], out of its squad slots +0xd7, then +0x24, +0x28 and the squad bits of
 * +0x5e cleared). The coaches' own games (CM do PC) get the players free from the host, so they can pick them; the host
 * does it every second until the ball rolls, before the joiners come and on every day the save goes through. */
static void release_callups(void)
{
    for (int c = 0; c < 2; c++) {
        uint32_t club = c ? club_away : club_home;
        if (!club) continue;
        for (int i = 0; i < 50; i++) {
            uint32_t st = rd32(g_mem, club + CLUB_SQUAD + (uint32_t)i * 4);
            if (!st) continue;
            uint32_t nc = rd32(g_mem, st + 0x24);
            if (!nc) continue;
            uint32_t a[4] = {nc, st, 1, 1}, b[4] = {nc, st, 0, 1};
            call_this(0x896c60u, rd32(g_mem, TACTIC_STORE), 4, a);
            call_this(0x896c60u, rd32(g_mem, TACTIC_STORE), 4, b);
            for (int k = 0; k < 50; k++)
                if (rd32(g_mem, nc + CLUB_SQUAD + (uint32_t)k * 4) == st) wr32(g_mem, nc + CLUB_SQUAD + (uint32_t)k * 4, 0);
            wr32(g_mem, st + 0x24, 0);
            g_mem[st + 0x28] = 0;
            g_mem[st + 0x5e] &= 3;
            fprintf(stderr, "recomp: liga: %s released from the national squad\n", staff_name(st));
        }
    }
}

/* A player unhappy at his club (his contract, CONTRACT_MANAGER::get_contract 0x4cf5a0 on [0xae1050]: happiness +0x44
 * below 0, grievances +0x45, the transfer request bit 8 of +0x4e) plays the league match as a settled one: the game's
 * own STAFF_CONTRACT::reset_morale_state 0x866ee0 (contract, staff, club) clears it, as for a player who joins a club.
 * The host does it with the call-ups, every second until the ball rolls. */
static void settle_players(void)
{
    for (int c = 0; c < 2; c++) {
        uint32_t club = c ? club_away : club_home;
        if (!club) continue;
        for (int i = 0; i < 50; i++) {
            uint32_t st = rd32(g_mem, club + CLUB_SQUAD + (uint32_t)i * 4);
            if (!st) continue;
            uint32_t a[1] = {st};
            uint32_t k = call_this(0x4cf5a0u, rd32(g_mem, 0xae1050u), 1, a);
            if (!k || !((int8_t)g_mem[k + 0x44] < 0 || rd32(g_mem, k + 0x45) || (g_mem[k + 0x4e] & 8))) continue;
            fprintf(stderr, "recomp: liga: %s settled (happiness %d, grievances %#x, flags %#x)\n", staff_name(st),
                    (int8_t)g_mem[k + 0x44], rd32(g_mem, k + 0x45), g_mem[k + 0x4e]);
            uint32_t b[2] = {st, club};
            call_this(0x866ee0u, k, 2, b);
        }
    }
}

/* NationalTeams::get_international_duty_club 0x7757d0 (thiscall NationalTeams*, Staff* player, Date* date, Club* club,
 * char* comment, Club* opponent, ret 0x14): the national side that holds a player on a date, or null when he is free.
 * The team pick (MATCH_MAN::place_selected_players 0x6dbc0c) leaves out a player it returns a side for, so a league match
 * on a date next to an international one lost the called-up players. In a league match no one is away with his country:
 * for the players of the two clubs the answer is "free" while the host runs. */
void o_007757d0(void);
RT_WRAP(007757d0, liga_international_duty)
{
    uint32_t player = rt_arg(0);
    int ours = phase != P_OFF && player && (in_squad(club_home, player) || in_squad(club_away, player));
    o_007757d0();
    if (ours && cpu.eax) {
        static uint32_t told[64];
        static int told_n;
        int seen = 0;
        for (int i = 0; i < told_n; i++) seen |= told[i] == player;
        if (!seen && told_n < 64) { told[told_n++] = player; fprintf(stderr, "recomp: liga: %s kept from international duty\n", staff_name(player)); }
        cpu.eax = 0;
    }
}

/* MATCH_MAN::make_substitutions 0x6e1090 (thiscall MATCH_MAN*, char fill_keeper_slot, ret 4): the computer's
 * substitutions. Its callers ask HUMAN_MANAGER 0x5fd480 first and call it only for a side no human manages (0x6c5816 →
 * 0x6c5854, 0x6c59bf → 0x6c59f9 and 0x6d0e20 → 0x6d0e3f: the computer's own changes, with 0; seen in a test run, returns
 * 0x6c5859, 0x6c59fe and 0x6d0e44). A coach who drops hands his side to the computer until the pause comes, and it made
 * substitutions he did not make. In a league match nobody but the two coaches changes the sides: those calls do nothing
 * for our match once the ball rolls (sides at engine + 0x9032 and + 0x9032 + 0xd0). The calls that fill a side that must
 * be filled (an injury, a sent-off keeper) still run. */
void o_006e1090(void);
RT_WRAP(006e1090, liga_computer_substitutions)
{
    uint32_t ret = rd32(g_mem, cpu.esp), self = cpu.ecx;
    if (phase == P_RUN && (ret == 0x6c5859u || ret == 0x6c59feu || ret == 0x6d0e44u) && (rt_arg(0) & 0xffu) == 0) {
        uint32_t e = our_entry(), eng = e ? rd32(g_mem, e + 0x57) : 0;
        if (eng && (self == eng + 0x9032u || self == eng + 0x9032u + 0xd0u) && (int16_t)rd16(g_mem, eng + ENG_CLOCK) > 0) {
            static uint32_t told;
            if (told != eng) { told = eng; fprintf(stderr, "recomp: liga: a computer substitution blocked in the league match\n"); }
            rt_ret_stdcall(0, 1);
            return;
        }
    }
    o_006e1090();
}

void o_0062d250(void);

RT_WRAP(0062d250, liga_add_injury)
{
    uint32_t player = rt_arg(2), ret = rd32(g_mem, cpu.esp);
    if (phase != P_OFF && phase < P_REPORT && player && ret != MATCH_INJURY_RETURN &&
        (in_squad(club_home, player) || in_squad(club_away, player))) {
        fprintf(stderr, "recomp: liga: injury outside the match blocked: %s\n", staff_name(player));
        rt_ret_stdcall(0xffffffffu, 8);
        return;
    }
    o_0062d250();
}
