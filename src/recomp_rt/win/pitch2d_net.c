/* 2D match view in a network game: the host's engine frames to Bosman Edition joiners.
 *
 * A joiner's game has no engine (it only shows the screens of the host, run_network_client 0x7fdc00), so a
 * Bosman Edition host puts its frames on the joiner's match screen itself: the match screen build 0x718e90
 * gets three more text widgets outside the screen (x past 800 in the 800 x 600 units of Display::add_item
 * 0x55f990), and each frame goes into them with ScreenManager::set_widget_text 0x801c70 (network opcode 8,
 * text). The original draws nothing off the screen, so a joiner with the original program or a mod sees
 * the screen as before. A Bosman Edition joiner finds the widgets by their text and plays the frames.
 *
 * Texts (every character printable, no '<' or '%'):
 *   "P2D" seq(2 digits) count(1 digit) release(2 digits) then count frames of 25 characters each, the last
 *     frame is seq; the frames up to the frame release may play (their commentary line shows):
 *     22 places (home slots 0..10, away 0..10): code col * 12 + row, 108 = not on the pitch;
 *     the ball's place; its height 0..9 as a code; the holder side * 11 + slot, 22 = none.
 *   "P2N" side(digit) then per slot: number (2 digits) name (up to 9 characters) '|'. */
#include "win.h"
#include "pitch2d_frame.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <SDL.h>

extern uint32_t keys_display;
int net_session_hosting(void);

#define SCREENS 0xb74450u
#define DISPLAYS 0xb74c4cu
#define PLAYER_SLOT 0xb77c7au
#define ADD_ITEM 0x55f990u
#define SET_TEXT 0x801c70u
#define W_FIRST 0xba95eu
#define W_SIZE 0x18cu
#define W_COUNT 0x12e9a0u
#define W_TEXT 0x80u

/* RECOMP_PITCH2D_NETTEST=1: a game of one's own plays the host's and the joiner's part on its own screen
 * (slot 0), so the coding of the frames can be tested without a second game. */
int pitch2d_nettest(void)
{
    static int v = -1;
    if (v < 0) { const char *e = getenv("RECOMP_PITCH2D_NETTEST"); v = e && *e == '1'; }
    return v;
}

static int hosting(void) { return net_session_hosting() || pitch2d_nettest(); }

/* 108 + 1 codes: digits and letters, then cp1252 0xc0..0xff. */
static char code_of(int v)
{
    static const char low[] = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
    if (v < 0) v = 0;
    if (v < 62) return low[v];
    return (char)(0xc0 + (v - 62 < 63 ? v - 62 : 63));
}

static int value_of(unsigned char c)
{
    if (c >= '0' && c <= '9') return c - '0';
    if (c >= 'A' && c <= 'Z') return c - 'A' + 10;
    if (c >= 'a' && c <= 'z') return c - 'a' + 36;
    if (c >= 0xc0) return c - 0xc0 + 62;
    return -1;
}

/* ---- host ---- */

#define HOST_FRAMES 64
#define FRAME_CHARS 25
static char host_code[HOST_FRAMES][FRAME_CHARS];
static unsigned host_seq;                  /* frames made so far */
static unsigned host_tick[HOST_FRAMES];    /* the engine tick of each frame */
extern unsigned pitch2d_released_engine_tick;
static char host_names[2][200];

static int slots_widget[16] = {-1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1, -1};
static uint32_t slots_display[16];
static unsigned slots_sent[16], slots_release[16];
static char slots_names_sent[16][2][200];

static int slot_now(void)
{
    int s = (int16_t)rd16(g_mem, PLAYER_SLOT);
    return s >= 0 && s < 16 ? s : -1;
}

static uint32_t display_now(void)
{
    int s = (int16_t)rd16(g_mem, PLAYER_SLOT);
    return rd32(g_mem, DISPLAYS + (uint32_t)(int32_t)s * 0x300u);
}

static uint32_t call_this(uint32_t fn, uint32_t self, int n, const uint32_t *args)
{
    Cpu saved = cpu;
    cpu.ecx = self;
    uint32_t r = rt_callback(fn, n, args);
    cpu = saved;
    return r;
}

static void set_text(int widget, const char *text)
{
    static uint32_t buf;
    if (!buf) buf = win_static_alloc(256);
    win_put_str(buf, text, 256);
    uint32_t a[2] = {(uint32_t)(int32_t)(int16_t)widget, buf};
    call_this(SET_TEXT, SCREENS, 2, a);
}

/* The match screen build of a player slot (pitch2d.c, after the original's build): three widgets off the
 * screen. Only a host makes them, and only for a joiner's slot. */
void pitch2d_net_screen_built(void)
{
    int s = slot_now();
    if (s < 0) return;
    slots_widget[s] = -1;
    if (!hosting() || (s == 0 && !pitch2d_nettest())) return;
    static uint32_t buf;
    if (!buf) buf = win_static_alloc(256);
    win_put_str(buf, "P2", 256);
    int first = -1;
    for (int k = 0; k < 3; k++) {
        uint32_t w[18] = {2, 900, (uint32_t)(620 + k * 4), 902, (uint32_t)(622 + k * 4), 0, 0, 0, 0, 0, 1, 1, 0, buf,
                          0, 0, 0, 0xffffffffu};
        int i = (int16_t)call_this(ADD_ITEM, display_now(), 18, w);
        if (i < 0) return;
        if (k == 0) first = i;
    }
    slots_widget[s] = first;
    slots_display[s] = display_now();
    slots_sent[s] = host_seq > 9 ? host_seq - 9 : 0;
    memset(slots_names_sent[s], 0, sizeof slots_names_sent[s]);
    if (getenv("RECOMP_PITCH2D_LOG")) fprintf(stderr, "recomp: pitch2d net widgets %d for slot %d\n", first, s);
}

void pitch2d_net_host_frame(const P2Frame *f, unsigned tick)
{
    if (!hosting()) return;
    char *c = host_code[host_seq % HOST_FRAMES];
    host_tick[host_seq % HOST_FRAMES] = tick;
    for (int s = 0; s < 2; s++)
        for (int i = 0; i < 11; i++)
            c[s * 11 + i] = code_of(f->on[s][i] ? (int)f->col[s][i] * 12 + (int)f->row[s][i] : 108);
    c[22] = code_of((int)f->bcol * 12 + (int)f->brow);
    c[23] = code_of(f->bh > 9 ? 9 : (int)f->bh);
    c[24] = code_of(f->hs >= 0 && f->hi >= 0 ? f->hs * 11 + f->hi : 22);
    host_seq++;
    for (int s = 0; s < 2; s++) {
        char *n = host_names[s];
        int at = snprintf(n, 200, "P2N%d", s);
        for (int i = 0; i < 11 && at < 190; i++) {
            char nm[10];
            int k = 0;
            for (const char *p = f->name[s][i]; *p && k < 9; p++)
                if (*p != '|' && *p != '<' && *p != '%') nm[k++] = *p;
            nm[k] = 0;
            at += snprintf(n + at, (size_t)(200 - at), "%02d%s|", f->num[s][i] % 100, nm);
        }
    }
}

/* Sends what the current slot's joiner has not seen: called before each commentary line is shown and after
 * each commentary step (commentary.c), in the context of the human whose match screen it is. */
void pitch2d_net_send(void)
{
    int s = slot_now();
    if (s < 0 || slots_widget[s] < 0 || !hosting() || slots_display[s] != display_now()) return;
    uint32_t d = slots_display[s];
    if (slots_widget[s] + 2 >= (int16_t)rd16(g_mem, d + W_COUNT)) { slots_widget[s] = -1; return; }
    for (int side = 0; side < 2; side++)
        if (strcmp(slots_names_sent[s][side], host_names[side]) && host_names[side][0]) {
            set_text(slots_widget[s] + 1 + side, host_names[side]);
            snprintf(slots_names_sent[s][side], 200, "%s", host_names[side]);
        }
    /* The release: the last frame whose tick has its line shown. */
    unsigned release = 0;
    int have_release = 0;
    for (unsigned k = host_seq; k-- > 0 && host_seq - k <= HOST_FRAMES;)
        if ((int)(host_tick[k % HOST_FRAMES] - pitch2d_released_engine_tick) <= 0) { release = k; have_release = 1; break; }
    if (slots_sent[s] >= host_seq && (!have_release || release == slots_release[s])) return;
    unsigned n = host_seq - slots_sent[s];
    if (n > 9) n = 9;
    if (n == 0) n = host_seq ? 1 : 0;
    if (!n) return;
    char text[256];
    unsigned last = host_seq - 1;
    int at = snprintf(text, sizeof text, "P2D%02u%u%02u", last % 100, n, have_release ? release % 100 : 99);
    for (unsigned k = host_seq - n; k < host_seq; k++) {
        memcpy(text + at, host_code[k % HOST_FRAMES], FRAME_CHARS);
        at += FRAME_CHARS;
    }
    text[at] = 0;
    set_text(slots_widget[s], text);
    slots_sent[s] = host_seq;
    slots_release[s] = release;
}

/* ---- joiner ---- */

static int net_seen;                       /* frames came from the host in this match screen */
static uint64_t net_last;
static int last_seq = -1;
static char names[2][11][16];
static unsigned char nums[2][11];

static void decode_names(const char *t)
{
    int side = t[3] - '0';
    if (side < 0 || side > 1) return;
    const char *p = t + 4;
    for (int i = 0; i < 11 && *p; i++) {
        if (p[0] < '0' || p[0] > '9' || p[1] < '0' || p[1] > '9') return;
        nums[side][i] = (unsigned char)((p[0] - '0') * 10 + (p[1] - '0'));
        p += 2;
        int k = 0;
        while (*p && *p != '|' && k < 15) names[side][i][k++] = *p++;
        names[side][i][k] = 0;
        while (*p && *p != '|') p++;
        if (*p == '|') p++;
    }
}

static unsigned local_tick;                /* the joiner's count of frames */
static unsigned seq_tick[100];             /* host seq (mod 100) -> local tick */

static void decode_frames(const char *t)
{
    if (strlen(t) < 8) return;
    int seq = (t[3] - '0') * 10 + (t[4] - '0'), n = t[5] - '0', rel = (t[6] - '0') * 10 + (t[7] - '0');
    if (seq < 0 || seq > 99 || n < 1 || n > 9 || (int)strlen(t) < 8 + n * FRAME_CHARS) return;
    int fresh = seq == last_seq ? 0 : last_seq < 0 ? n : (seq - last_seq + 100) % 100;
    if (fresh > n) fresh = n;
    last_seq = seq;
    for (int k = n - fresh; k < n; k++) {
        const unsigned char *c = (const unsigned char *)t + 8 + k * FRAME_CHARS;
        P2Frame f;
        memset(&f, 0, sizeof f);
        for (int s = 0; s < 2; s++)
            for (int i = 0; i < 11; i++) {
                int v = value_of(c[s * 11 + i]);
                if (v < 0 || v >= 108) continue;
                f.on[s][i] = 1;
                f.col[s][i] = (float)(v / 12);
                f.row[s][i] = (float)(v % 12);
                f.num[s][i] = nums[s][i];
                memcpy(f.name[s][i], names[s][i], 16);
            }
        int b = value_of(c[22]), h = value_of(c[23]), hd = value_of(c[24]);
        if (b >= 0 && b < 108) { f.bcol = (float)(b / 12); f.brow = (float)(b % 12); }
        f.bh = h > 0 ? (float)h : 0;
        f.hs = f.hi = -1;
        if (hd >= 0 && hd < 22) { f.hs = (signed char)(hd / 11); f.hi = (signed char)(hd % 11); }
        local_tick++;
        seq_tick[((seq - (n - 1 - k)) % 100 + 100) % 100] = local_tick;
        pitch2d_push(&f, local_tick);
    }
    if (rel >= 0 && rel < 99 && seq_tick[rel]) pitch2d_release(seq_tick[rel]);
    net_seen = 1;
    net_last = SDL_GetTicks64();
}

/* A joiner, each 40 ms (pitch2d.c): reads the host's widgets of the shown screen. Returns 1 while the host
 * sends frames. */
int pitch2d_net_join_tick(void)
{
    uint32_t d = keys_display;
    static uint32_t last_display;
    if (!d) return 0;
    if (d != last_display) { last_display = d; }
    int n = (int16_t)rd16(g_mem, d + W_COUNT);
    if (n <= 0 || n > 3000) return 0;
    for (int i = n - 1; i >= 0 && i >= n - 400; i--) {
        const char *t = (const char *)g_mem + d + W_FIRST + (uint32_t)i * W_SIZE + W_TEXT;
        if (t[0] != 'P' || t[1] != '2') continue;
        if (t[2] == 'N') decode_names(t);
        else if (t[2] == 'D') decode_frames(t);
    }
    if (net_seen && SDL_GetTicks64() - net_last > 30000) { net_seen = 0; last_seq = -1; }
    return net_seen;
}

int pitch2d_net_active(void) { return net_seen; }
