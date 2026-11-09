/* The user folder of the web build (docs/research/2026-11-08-web-gs-mvp.md, "Saves").
 *
 * /user (saves, game.cfg, settings.txt) is a WasmFS memory folder. The page keeps its files in IndexedDB
 * (tools/web/site/index.html, Module.webUser):
 *
 *   - At the start, and when the player sends a save from the PC ("Enviar save"), the page gives a file as a Blob
 *     URL. web_user_import reads it here, in the game's worker, with a synchronous XMLHttpRequest for the Blob and
 *     FileReaderSync on 4 MB slices, so a 154 MB save never sits whole in JavaScript memory.
 *   - When the game wrote a file (host/posix.c calls the hooks below at open, close, rename and delete) and then
 *     left it alone for QUIET_MS, the file's bytes go to the page in 8 MB pieces (synchronous calls to the main
 *     thread, which copies each piece before the call returns), and the page stores them as one Blob in IndexedDB.
 *     Renames and deletes go to the page as such. The game's work files (temp/, *.tmp) are not kept. */
#include <emscripten.h>
#include <emscripten/threading.h>
#include <fcntl.h>
#include <pthread.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/stat.h>
#include <unistd.h>

#define CHUNK (8u << 20)
#define MAX_FD 1024
#define MAX_DIRTY 32

static char *fd_path[MAX_FD];
static char dirty[MAX_DIRTY][512];
static int ndirty;
static pthread_mutex_t lock = PTHREAD_MUTEX_INITIALIZER;

static int in_user(const char *p) { return p && !strncmp(p, "/user/", 6); }

/* The game's work files (temp/, *.tmp: the history files it rewrites many times a day) stay in memory only. */
static int kept(const char *p)
{
    if (!in_user(p) || strstr(p, "/temp/")) return 0;
    size_t n = strlen(p);
    return !(n >= 4 && !strcasecmp(p + n - 4, ".tmp"));
}

/* --- the start and "Enviar save": a Blob URL of the page into /user ------------------------------------------ */

EM_JS(double, web_blob_open, (const char *url), {
    var x = new XMLHttpRequest();
    x.open('GET', UTF8ToString(url), false);
    x.responseType = 'blob';
    try { x.send(null); } catch (e) { return -1; }
    if (!x.response) return -1;
    Module.webImportBlob = x.response;
    Module.webImportReader = new FileReaderSync();
    return x.response.size;
});
EM_JS(int, web_blob_read, (double at, int n, uint8_t *dst), {
    var b = Module.webImportBlob.slice(at, at + n);
    var a = new Uint8Array(Module.webImportReader.readAsArrayBuffer(b));
    HEAPU8.set(a, dst >>> 0);              /* addresses above 2 GB: unsigned */
    return a.length;
});
EM_JS(void, web_blob_close, (void), { Module.webImportBlob = null; Module.webImportReader = null; });

static void make_parents(const char *path)
{
    char tmp[512];
    snprintf(tmp, sizeof tmp, "%s", path);
    for (char *p = tmp + 1; *p; p++)
        if (*p == '/') { *p = 0; mkdir(tmp, 0777); *p = '/'; }
}

/* path: below /user. 0 when the file is there. */
int web_user_import(const char *path, const char *url)
{
    if (!in_user(path)) return -1;
    double size = web_blob_open(url);
    if (size < 0) { fprintf(stderr, "web: user folder: cannot read %s\n", url); return -1; }
    make_parents(path);
    int fd = open(path, O_WRONLY | O_CREAT | O_TRUNC, 0666);
    if (fd < 0) { web_blob_close(); return -1; }
    uint8_t *buf = malloc(4u << 20);
    double at = 0;
    int ok = buf != NULL;
    while (ok && at < size) {
        int n = (int)(size - at < (4u << 20) ? size - at : (4u << 20));
        int got = web_blob_read(at, n, buf);
        ok = got == n && write(fd, buf, (size_t)n) == n;
        at += n;
    }
    free(buf);
    close(fd);
    web_blob_close();
    fprintf(stderr, "web: user folder: %s %s (%.0f bytes)\n", ok ? "loaded" : "FAILED", path, size);
    return ok ? 0 : -1;
}

/* The page asks at the start and on "Enviar save": "path\nurl\n" pairs, then each file is read. */
void web_user_import_pending(void)
{
    char *list = (char *)MAIN_THREAD_EM_ASM_INT({ return stringToNewUTF8(Module.webUser ? Module.webUser.takeImports() : ''); });
    if (!list) return;
    char *save = NULL;
    for (char *path = strtok_r(list, "\n", &save); path; path = strtok_r(NULL, "\n", &save)) {
        char *url = strtok_r(NULL, "\n", &save);
        if (!url) break;
        web_user_import(path, url);
        MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.imported(UTF8ToString($0)); }, url);
    }
    free(list);
}

/* --- the game's writes into IndexedDB -------------------------------------------------------------------------- */

static void sync_file(const char *path)
{
    int fd = open(path, O_RDONLY);
    if (fd < 0) return;
    struct stat st;
    if (fstat(fd, &st) < 0 || S_ISDIR(st.st_mode)) { close(fd); return; }
    uint8_t *buf = malloc(CHUNK);
    if (!buf) { close(fd); return; }
    MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.begin(UTF8ToString($0), $1); }, path, (double)st.st_size);
    long n;
    while ((n = read(fd, buf, CHUNK)) > 0)
        MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.piece(HEAPU8.slice($0 >>> 0, ($0 >>> 0) + $1)); }, buf, (int)n);
    MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.end(); });
    free(buf);
    close(fd);
}

/* A file is sent when the game left it alone for QUIET_MS: the game opens and closes a save about 130 times while
 * it writes it, so a send at each close would copy the 150 MB again and again. Sends run on the game's thread (from
 * SDL_PollEvent, web_sdl.c), between the game's own file calls, so a file never changes while it is read. */
#define QUIET_MS 1500

static double dirty_at[MAX_DIRTY];

static int open_for_write(const char *path)
{
    for (int i = 0; i < MAX_FD; i++)
        if (fd_path[i] && !strcmp(fd_path[i], path)) return 1;
    return 0;
}

static void note_dirty(const char *path)
{
    pthread_mutex_lock(&lock);
    int i;
    for (i = 0; i < ndirty && strcmp(dirty[i], path); i++) {}
    if (i == ndirty && ndirty < MAX_DIRTY) snprintf(dirty[ndirty++], sizeof dirty[0], "%s", path);
    if (i < MAX_DIRTY) dirty_at[i] = emscripten_get_now();
    pthread_mutex_unlock(&lock);
}

static int forget_dirty(const char *path)
{
    int found = 0;
    pthread_mutex_lock(&lock);
    for (int i = 0; i < ndirty; i++)
        if (!strcmp(dirty[i], path)) {
            memmove(dirty[i], dirty[i + 1], sizeof dirty[0] * (size_t)(ndirty - i - 1));
            memmove(&dirty_at[i], &dirty_at[i + 1], sizeof dirty_at[0] * (size_t)(ndirty - i - 1));
            ndirty--, i--, found = 1;
        }
    pthread_mutex_unlock(&lock);
    return found;
}

/* The game's thread, often (SDL_PollEvent). force: every dirty file now. */
void web_user_poll(int force)
{
    double now = emscripten_get_now();
    for (;;) {
        char path[512] = "";
        pthread_mutex_lock(&lock);
        for (int i = 0; i < ndirty; i++)
            if ((force || now - dirty_at[i] >= QUIET_MS) && !open_for_write(dirty[i])) {
                snprintf(path, sizeof path, "%s", dirty[i]);
                break;
            }
        pthread_mutex_unlock(&lock);
        if (!path[0]) return;
        forget_dirty(path);
        sync_file(path);
    }
}

void web_user_opened(int fd, const char *path, int flags)
{
    if (fd < 0 || fd >= MAX_FD) return;
    free(fd_path[fd]);
    fd_path[fd] = NULL;
    if (kept(path) && (flags & (O_WRONLY | O_RDWR | O_CREAT | O_TRUNC))) fd_path[fd] = strdup(path);
}

void web_user_closed(int fd)
{
    if (fd >= 0 && fd < MAX_FD && fd_path[fd]) {
        char *p = fd_path[fd];
        fd_path[fd] = NULL;
        note_dirty(p);
        free(p);
    }
}

void web_user_fopened(const char *path, const char *mode)
{
    if (kept(path) && strpbrk(mode, "wa+")) note_dirty(path);
}

void web_user_deleted(const char *path)
{
    if (!kept(path)) return;
    forget_dirty(path);
    MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.remove(UTF8ToString($0)); }, path);
}

void web_user_renamed(const char *from, const char *to)
{
    if (kept(from) && forget_dirty(from)) {            /* not sent yet: send it under its new name */
        MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.remove(UTF8ToString($0)); }, from);
        if (kept(to)) note_dirty(to);
    } else if (kept(from) && kept(to)) {
        forget_dirty(to);
        MAIN_THREAD_EM_ASM({ Module.webUser && Module.webUser.rename(UTF8ToString($0), UTF8ToString($1)); }, from, to);
    } else if (kept(to)) note_dirty(to);
    else if (kept(from)) web_user_deleted(from);
}
