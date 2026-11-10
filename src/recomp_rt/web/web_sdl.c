/* The part of SDL2 that the runtime uses, for the web build (docs/research/2026-11-08-web-port-design.md).
 *
 * The game runs in a worker (PROXY_TO_PTHREAD). This file draws into a frame of 32-bit pixels in the shared
 * memory and publishes it; the page (tools/web/site/cm0102.html) copies the newest frame to its canvas on each
 * animation frame. The page writes input events into a ring in the same memory, and SDL_PollEvent reads them.
 * No SDL library, no WebGL and no call to the browser's main thread per frame.
 *
 * The shared block (WebShared, int32 words, read by the page through Module.webShared):
 *   magic, frame_seq, frame_index, w, h, frame[0], frame[1], ev_head (page writes), ev_tail (game writes),
 *   ev_cap, ev ring address, cursor, quit, imports (the page counts files it gives to /user, web_user.c).
 * Each event is 8 words: type, then the fields below (WEB_EV_*). */
#include <SDL.h>

#include <emscripten.h>
#include <emscripten/threading.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>
#include <unistd.h>

enum { WEB_EV_MOTION = 1, WEB_EV_BUTTON = 2, WEB_EV_WHEEL = 3, WEB_EV_KEY = 4, WEB_EV_TEXT = 5, WEB_EV_QUIT = 6,
       WEB_EV_FOCUS = 7 };
#define WEB_EV_CAP 1024

typedef struct {
    int32_t magic, frame_seq, frame_index, w, h, frame[2];
    int32_t ev_head, ev_tail, ev_cap, ev_ring;
    int32_t cursor, quit;
    int32_t imports;
} WebShared;

static WebShared shared;
static int32_t ev_ring[WEB_EV_CAP * 8];
static char error[256] = "";

struct SDL_Window { int w, h; Uint32 flags; };
struct SDL_Renderer { SDL_Window *window; int lw, lh; Uint8 r, g, b, a; uint32_t *fb; };
struct SDL_Texture { Uint32 format; int w, h; uint16_t *px; };
struct SDL_Cursor { int shape; };

static SDL_Window the_window;
static SDL_Renderer the_renderer;
static uint32_t *frames[2];

static int fail(const char *text) { snprintf(error, sizeof error, "%s", text); return -1; }
const char *SDL_GetError(void) { return error; }

int SDL_Init(Uint32 flags)
{
    (void)flags;
    if (shared.magic) return 0;
    shared.magic = 0x43344d43;              /* "CM4C" */
    shared.ev_cap = WEB_EV_CAP;
    shared.ev_ring = (int32_t)(intptr_t)ev_ring;
    /* The page learns the address of the shared block (on the browser's main thread, once). No comma outside
     * parentheses: EM_ASM is a macro. */
    MAIN_THREAD_EM_ASM({
        var s = {};
        s.addr = $0;
        s.memory = wasmMemory;
        Module.webShared = s;
        if (Module.onWebShared) Module.onWebShared(s);
    }, &shared);
    return 0;
}

int SDL_InitSubSystem(Uint32 flags)
{
    if (flags & SDL_INIT_AUDIO) return fail("web build: no sound yet");
    return SDL_Init(flags);
}
void SDL_QuitSubSystem(Uint32 flags) { (void)flags; }
void SDL_Quit(void) { __atomic_store_n(&shared.quit, 1, __ATOMIC_SEQ_CST); }
void SDL_free(void *p) { free(p); }
char *SDL_getenv(const char *name) { return getenv(name); }
int SDL_setenv(const char *name, const char *value, int overwrite) { return setenv(name, value, overwrite); }
SDL_bool SDL_SetHint(const char *name, const char *value) { (void)name; (void)value; return SDL_TRUE; }
const char *SDL_GetHint(const char *name) { (void)name; return NULL; }
void SDL_GetVersion(SDL_version *v) { v->major = 2; v->minor = 32; v->patch = 10; }

/* Time. */
static double start_ms = -1;
Uint64 SDL_GetTicks64(void)
{
    double now = emscripten_get_now();
    if (start_ms < 0) start_ms = now;
    return (Uint64)(now - start_ms);
}
Uint32 SDL_GetTicks(void) { return (Uint32)SDL_GetTicks64(); }
void SDL_Delay(Uint32 ms) { usleep((useconds_t)ms * 1000u); }    /* a futex wait: only the worker sleeps */

/* Displays: one screen of the size of the browser window. */
static int screen_w = 1920, screen_h = 1080;
int SDL_GetNumVideoDisplays(void) { return 1; }
const char *SDL_GetDisplayName(int d) { (void)d; return "browser"; }
int SDL_GetDisplayBounds(int d, SDL_Rect *r) { (void)d; *r = (SDL_Rect){0, 0, screen_w, screen_h}; return 0; }
int SDL_GetDisplayUsableBounds(int d, SDL_Rect *r) { return SDL_GetDisplayBounds(d, r); }
int SDL_GetDisplayDPI(int d, float *ddpi, float *hdpi, float *vdpi)
{
    (void)d;
    if (ddpi) *ddpi = 96; if (hdpi) *hdpi = 96; if (vdpi) *vdpi = 96;
    return 0;
}
int SDL_GetNumDisplayModes(int d) { (void)d; return 1; }
int SDL_GetDisplayMode(int d, int i, SDL_DisplayMode *m)
{
    (void)d; (void)i;
    *m = (SDL_DisplayMode){SDL_PIXELFORMAT_ARGB8888, screen_w, screen_h, 60, NULL};
    return 0;
}
int SDL_GetDesktopDisplayMode(int d, SDL_DisplayMode *m) { return SDL_GetDisplayMode(d, 0, m); }
const char *SDL_GetCurrentVideoDriver(void) { return "web"; }
const char *SDL_GetCurrentAudioDriver(void) { return NULL; }

/* The window is the page's canvas. */
SDL_Window *SDL_CreateWindow(const char *title, int x, int y, int w, int h, Uint32 flags)
{
    (void)title; (void)x; (void)y;
    SDL_Init(0);
    the_window = (SDL_Window){w, h, (flags & ~SDL_WINDOW_HIDDEN) | SDL_WINDOW_SHOWN | SDL_WINDOW_INPUT_FOCUS};
    return &the_window;
}
Uint32 SDL_GetWindowFlags(SDL_Window *w) { return w ? w->flags : 0; }
int SDL_GetWindowDisplayIndex(SDL_Window *w) { (void)w; return 0; }
void SDL_GetWindowSize(SDL_Window *w, int *x, int *y) { if (x) *x = w->w; if (y) *y = w->h; }
void SDL_GetWindowSizeInPixels(SDL_Window *w, int *x, int *y) { SDL_GetWindowSize(w, x, y); }
void SDL_GL_GetDrawableSize(SDL_Window *w, int *x, int *y) { SDL_GetWindowSize(w, x, y); }
void SDL_SetWindowSize(SDL_Window *w, int x, int y) { w->w = x; w->h = y; }
void SDL_GetWindowPosition(SDL_Window *w, int *x, int *y) { (void)w; if (x) *x = 0; if (y) *y = 0; }
void SDL_SetWindowPosition(SDL_Window *w, int x, int y) { (void)w; (void)x; (void)y; }
void SDL_GetWindowMinimumSize(SDL_Window *w, int *x, int *y) { (void)w; if (x) *x = 0; if (y) *y = 0; }
void SDL_SetWindowMinimumSize(SDL_Window *w, int x, int y) { (void)w; (void)x; (void)y; }
int SDL_GetWindowBordersSize(SDL_Window *w, int *t, int *l, int *b, int *r)
{
    (void)w;
    if (t) *t = 0; if (l) *l = 0; if (b) *b = 0; if (r) *r = 0;
    return 0;
}
int SDL_SetWindowFullscreen(SDL_Window *w, Uint32 flags)
{
    (void)w; (void)flags;
    return fail("web build: full screen comes from the page's button");
}
int SDL_SetWindowDisplayMode(SDL_Window *w, const SDL_DisplayMode *m) { (void)w; (void)m; return 0; }
void SDL_SetWindowTitle(SDL_Window *w, const char *t) { (void)w; (void)t; }
void SDL_ShowWindow(SDL_Window *w) { w->flags |= SDL_WINDOW_SHOWN; }
void SDL_HideWindow(SDL_Window *w) { (void)w; }
void SDL_RaiseWindow(SDL_Window *w) { (void)w; }

/* The renderer: software, into the published frame. */
SDL_Renderer *SDL_CreateRenderer(SDL_Window *w, int index, Uint32 flags)
{
    (void)index; (void)flags;
    the_renderer.window = w;
    the_renderer.lw = w->w;
    the_renderer.lh = w->h;
    return &the_renderer;
}
int SDL_GetRendererInfo(SDL_Renderer *r, SDL_RendererInfo *info)
{
    (void)r;
    memset(info, 0, sizeof *info);
    info->name = "web";
    info->flags = SDL_RENDERER_SOFTWARE;
    return 0;
}
int SDL_GetRendererOutputSize(SDL_Renderer *r, int *w, int *h)
{
    if (w) *w = r->lw;
    if (h) *h = r->lh;
    return 0;
}
static uint32_t *back_frame(SDL_Renderer *r)
{
    int next = shared.frame_index ^ 1;
    size_t n = (size_t)r->lw * (size_t)r->lh;
    if (shared.w != r->lw || shared.h != r->lh || !frames[0]) {
        free(frames[0]);
        free(frames[1]);
        frames[0] = calloc(n, 4);
        frames[1] = calloc(n, 4);
        shared.frame[0] = (int32_t)(intptr_t)frames[0];
        shared.frame[1] = (int32_t)(intptr_t)frames[1];
        shared.w = r->lw;
        shared.h = r->lh;
    }
    return frames[next];
}
int SDL_RenderSetLogicalSize(SDL_Renderer *r, int w, int h)
{
    if (w && h) { r->lw = w; r->lh = h; }
    return 0;
}
int SDL_RenderSetIntegerScale(SDL_Renderer *r, SDL_bool on) { (void)r; (void)on; return 0; }
int SDL_RenderSetScale(SDL_Renderer *r, float x, float y) { (void)r; (void)x; (void)y; return 0; }
void SDL_RenderGetScale(SDL_Renderer *r, float *x, float *y) { (void)r; if (x) *x = 1; if (y) *y = 1; }
void SDL_RenderGetViewport(SDL_Renderer *r, SDL_Rect *v) { *v = (SDL_Rect){0, 0, r->lw, r->lh}; }
int SDL_SetRenderTarget(SDL_Renderer *r, SDL_Texture *t) { (void)r; return t ? fail("web build: no render targets") : 0; }
int SDL_SetRenderDrawColor(SDL_Renderer *r, Uint8 cr, Uint8 cg, Uint8 cb, Uint8 ca)
{
    r->r = cr; r->g = cg; r->b = cb; r->a = ca;
    return 0;
}
int SDL_RenderClear(SDL_Renderer *r)
{
    r->fb = back_frame(r);
    memset(r->fb, 0, (size_t)r->lw * (size_t)r->lh * 4);
    return 0;
}
/* Pixels are RGBA bytes in memory order (the page's ImageData). */
static uint32_t rgba(Uint8 r, Uint8 g, Uint8 b) { return 0xff000000u | (uint32_t)b << 16 | (uint32_t)g << 8 | r; }

int SDL_RenderFillRect(SDL_Renderer *r, const SDL_Rect *rect)
{
    if (!r->fb) r->fb = back_frame(r);
    SDL_Rect a = rect ? *rect : (SDL_Rect){0, 0, r->lw, r->lh};
    uint32_t c = rgba(r->r, r->g, r->b);
    for (int y = a.y < 0 ? 0 : a.y; y < a.y + a.h && y < r->lh; y++)
        for (int x = a.x < 0 ? 0 : a.x; x < a.x + a.w && x < r->lw; x++) r->fb[(size_t)y * r->lw + x] = c;
    return 0;
}
int SDL_RenderCopy(SDL_Renderer *r, SDL_Texture *t, const SDL_Rect *src, const SDL_Rect *dst)
{
    (void)src; (void)dst;
    if (!r->fb) r->fb = back_frame(r);
    if (!t || !t->px) return 0;
    int w = t->w < r->lw ? t->w : r->lw, h = t->h < r->lh ? t->h : r->lh;
    for (int y = 0; y < h; y++) {
        const uint16_t *s = t->px + (size_t)y * t->w;
        uint32_t *d = r->fb + (size_t)y * r->lw;
        for (int x = 0; x < w; x++) {
            uint32_t p = s[x];
            uint32_t r5 = p >> 11, g6 = (p >> 5) & 63, b5 = p & 31;
            d[x] = rgba((Uint8)(r5 << 3 | r5 >> 2), (Uint8)(g6 << 2 | g6 >> 4), (Uint8)(b5 << 3 | b5 >> 2));
        }
    }
    return 0;
}
void SDL_RenderPresent(SDL_Renderer *r)
{
    if (!r->fb) return;
    int next = shared.frame_index ^ 1;
    __atomic_store_n(&shared.frame_index, next, __ATOMIC_SEQ_CST);
    __atomic_add_fetch(&shared.frame_seq, 1, __ATOMIC_SEQ_CST);
    r->fb = NULL;
}
int SDL_RenderReadPixels(SDL_Renderer *r, const SDL_Rect *rect, Uint32 f, void *px, int pitch)
{
    (void)r; (void)rect; (void)f; (void)px; (void)pitch;
    return fail("web build: no read back");
}

SDL_Texture *SDL_CreateTexture(SDL_Renderer *r, Uint32 format, int access, int w, int h)
{
    (void)r;
    if (format != SDL_PIXELFORMAT_RGB565 || access != SDL_TEXTUREACCESS_STREAMING) {
        fail("web build: only the streaming RGB565 texture");
        return NULL;
    }
    SDL_Texture *t = calloc(1, sizeof *t);
    t->format = format;
    t->w = w;
    t->h = h;
    t->px = calloc((size_t)w * (size_t)h, 2);
    return t;
}
void SDL_DestroyTexture(SDL_Texture *t)
{
    if (!t) return;
    free(t->px);
    free(t);
}
int SDL_UpdateTexture(SDL_Texture *t, const SDL_Rect *rect, const void *px, int pitch)
{
    (void)rect;
    for (int y = 0; y < t->h; y++) memcpy(t->px + (size_t)y * t->w, (const uint8_t *)px + (size_t)y * pitch, (size_t)t->w * 2);
    return 0;
}
int SDL_SetTextureScaleMode(SDL_Texture *t, SDL_ScaleMode m) { (void)t; (void)m; return 0; }
int SDL_GetTextureScaleMode(SDL_Texture *t, SDL_ScaleMode *m) { (void)t; *m = SDL_ScaleModeNearest; return 0; }

/* Surfaces (screen dumps, the display report): not in the web build. */
SDL_Surface *SDL_CreateRGBSurfaceWithFormat(Uint32 flags, int w, int h, int depth, Uint32 format)
{
    (void)flags; (void)w; (void)h; (void)depth; (void)format;
    fail("web build: no surfaces");
    return NULL;
}
SDL_Surface *SDL_CreateRGBSurfaceWithFormatFrom(void *px, int w, int h, int depth, int pitch, Uint32 format)
{
    (void)px; (void)pitch;
    return SDL_CreateRGBSurfaceWithFormat(0, w, h, depth, format);
}
SDL_Surface *SDL_ConvertSurfaceFormat(SDL_Surface *s, Uint32 format, Uint32 flags)
{
    (void)s; (void)format; (void)flags;
    return NULL;
}
void SDL_FreeSurface(SDL_Surface *s) { (void)s; }
int SDL_FillRect(SDL_Surface *s, const SDL_Rect *r, Uint32 c) { (void)s; (void)r; (void)c; return -1; }
Uint32 SDL_MapRGB(const SDL_PixelFormat *f, Uint8 r, Uint8 g, Uint8 b) { (void)f; return rgba(r, g, b); }
SDL_RWops *SDL_RWFromFile(const char *file, const char *mode) { (void)file; (void)mode; return NULL; }
int SDL_SaveBMP_RW(SDL_Surface *s, SDL_RWops *dst, int freedst) { (void)s; (void)dst; (void)freedst; return -1; }

/* The mouse pointer: the page sets the CSS cursor from shared.cursor. */
static SDL_Cursor cursors[SDL_NUM_SYSTEM_CURSORS];
SDL_Cursor *SDL_CreateSystemCursor(SDL_SystemCursor id)
{
    if ((int)id < 0 || id >= SDL_NUM_SYSTEM_CURSORS) return NULL;
    cursors[id].shape = (int)id;
    return &cursors[id];
}
/* The game hides the pointer while it builds a screen (ShowCursor(FALSE)) and shows it again after: showing it
 * must bring back the last shape, or the pointer stays hidden until the next SetCursor (a click). */
static int cursor_shape, cursor_hidden;
void SDL_SetCursor(SDL_Cursor *c)
{
    if (!c) return;
    cursor_shape = c->shape;
    if (!cursor_hidden) __atomic_store_n(&shared.cursor, c->shape, __ATOMIC_SEQ_CST);
}
int SDL_ShowCursor(int toggle)
{
    if (toggle == SDL_QUERY) return cursor_hidden ? SDL_DISABLE : SDL_ENABLE;
    cursor_hidden = toggle == SDL_DISABLE;
    __atomic_store_n(&shared.cursor, cursor_hidden ? -1 : cursor_shape, __ATOMIC_SEQ_CST);
    return toggle;
}

/* Text, links and boxes. A box goes to the page's console; the page may show it later (design doc, step 5). */
void SDL_StartTextInput(void) {}
int SDL_SetClipboardText(const char *text) { (void)text; return fail("web build: no clipboard"); }
int SDL_OpenURL(const char *url)
{
    MAIN_THREAD_EM_ASM({ window.open(UTF8ToString($0), '_blank'); }, url);
    return 0;
}
int SDL_ShowSimpleMessageBox(Uint32 flags, const char *title, const char *message, SDL_Window *w)
{
    (void)flags; (void)w;
    fprintf(stderr, "message box: %s: %s\n", title, message);
    return 0;
}

/* Keys: the page sends SDL key codes (cm0102.html, keyCode()). */
SDL_Keycode SDL_GetKeyFromName(const char *name)
{
    if (!name || !*name) return SDLK_UNKNOWN;
    if (!name[1]) return (SDL_Keycode)(unsigned char)(name[0] >= 'A' && name[0] <= 'Z' ? name[0] + 32 : name[0]);
    static const struct { const char *name; SDL_Keycode k; } named[] = {
        {"Space", SDLK_SPACE}, {"Return", SDLK_RETURN}, {"Escape", SDLK_ESCAPE}, {"Backspace", SDLK_BACKSPACE},
        {"Tab", SDLK_TAB}, {"Left", SDLK_LEFT}, {"Right", SDLK_RIGHT}, {"Up", SDLK_UP}, {"Down", SDLK_DOWN},
        {"PageUp", SDLK_PAGEUP}, {"PageDown", SDLK_PAGEDOWN}, {"Home", SDLK_HOME}, {"End", SDLK_END},
        {"Delete", SDLK_DELETE}, {"AC Back", SDLK_AC_BACK},
    };
    for (size_t i = 0; i < sizeof named / sizeof named[0]; i++)
        if (!strcasecmp(named[i].name, name)) return named[i].k;
    if ((name[0] == 'F' || name[0] == 'f') && atoi(name + 1) >= 1 && atoi(name + 1) <= 12)
        return SDLK_F1 + atoi(name + 1) - 1;
    return SDLK_UNKNOWN;
}
SDL_Scancode SDL_GetScancodeFromKey(SDL_Keycode k)
{
    if (k >= 'a' && k <= 'z') return (SDL_Scancode)(SDL_SCANCODE_A + (k - 'a'));
    if (k & SDLK_SCANCODE_MASK) return (SDL_Scancode)(k & ~SDLK_SCANCODE_MASK);
    return SDL_SCANCODE_UNKNOWN;
}

/* Events from the page's ring. */
void web_user_import_pending(void);
void web_user_poll(int force);

int SDL_PollEvent(SDL_Event *e)
{
    web_user_poll(0);                      /* the game's writes into IndexedDB (web_user.c) */
    static int32_t imports_seen;
    int32_t imports = __atomic_load_n(&shared.imports, __ATOMIC_SEQ_CST);
    if (imports != imports_seen) {         /* "Enviar save": a file for /user while the game runs */
        imports_seen = imports;
        web_user_import_pending();
    }
    int32_t tail = shared.ev_tail, head = __atomic_load_n(&shared.ev_head, __ATOMIC_SEQ_CST);
    if (tail == head) return 0;
    const int32_t *v = ev_ring + (size_t)(tail % WEB_EV_CAP) * 8;
    if (e) {
        memset(e, 0, sizeof *e);
        switch (v[0]) {
        case WEB_EV_MOTION:
            e->type = SDL_MOUSEMOTION;
            e->motion.x = v[1]; e->motion.y = v[2];
            break;
        case WEB_EV_BUTTON:
            e->type = v[4] ? SDL_MOUSEBUTTONDOWN : SDL_MOUSEBUTTONUP;
            e->button.x = v[1]; e->button.y = v[2]; e->button.button = (Uint8)v[3];
            e->button.state = v[4] ? SDL_PRESSED : SDL_RELEASED; e->button.clicks = 1;
            break;
        case WEB_EV_WHEEL:
            e->type = SDL_MOUSEWHEEL;
            e->wheel.y = v[1];
            break;
        case WEB_EV_KEY:
            e->type = v[3] ? SDL_KEYDOWN : SDL_KEYUP;
            e->key.keysym.sym = v[1]; e->key.keysym.mod = (Uint16)v[2];
            e->key.keysym.scancode = SDL_GetScancodeFromKey(v[1]);
            e->key.state = v[3] ? SDL_PRESSED : SDL_RELEASED; e->key.repeat = (Uint8)v[4];
            break;
        case WEB_EV_TEXT:
            e->type = SDL_TEXTINPUT;
            memcpy(e->text.text, &v[1], 16);
            e->text.text[16] = 0;
            break;
        case WEB_EV_QUIT:
            e->type = SDL_QUIT;
            break;
        case WEB_EV_FOCUS:
            e->type = SDL_WINDOWEVENT;
            e->window.event = v[1] ? SDL_WINDOWEVENT_FOCUS_GAINED : SDL_WINDOWEVENT_FOCUS_LOST;
            break;
        default:
            e->type = SDL_FIRSTEVENT;
            break;
        }
    }
    __atomic_store_n(&shared.ev_tail, tail + 1, __ATOMIC_SEQ_CST);
    return 1;
}

/* Sound: none yet (design doc, step 6: an AudioWorklet that reads a ring of the mixed samples). */
SDL_AudioDeviceID SDL_OpenAudioDevice(const char *d, int c, const SDL_AudioSpec *want, SDL_AudioSpec *have, int ch)
{
    (void)d; (void)c; (void)want; (void)have; (void)ch;
    fail("web build: no sound yet");
    return 0;
}
void SDL_PauseAudioDevice(SDL_AudioDeviceID d, int p) { (void)d; (void)p; }
void SDL_LockAudioDevice(SDL_AudioDeviceID d) { (void)d; }
void SDL_UnlockAudioDevice(SDL_AudioDeviceID d) { (void)d; }
SDL_AudioStream *SDL_NewAudioStream(SDL_AudioFormat sf, Uint8 sc, int sr, SDL_AudioFormat df, Uint8 dc, int dr)
{
    (void)sf; (void)sc; (void)sr; (void)df; (void)dc; (void)dr;
    return NULL;
}
int SDL_AudioStreamPut(SDL_AudioStream *s, const void *b, int n) { (void)s; (void)b; (void)n; return -1; }
int SDL_AudioStreamFlush(SDL_AudioStream *s) { (void)s; return -1; }
int SDL_AudioStreamAvailable(SDL_AudioStream *s) { (void)s; return 0; }
int SDL_AudioStreamGet(SDL_AudioStream *s, void *b, int n) { (void)s; (void)b; (void)n; return 0; }
void SDL_FreeAudioStream(SDL_AudioStream *s) { (void)s; }
