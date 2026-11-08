/* The web build's host parts (docs/research/2026-11-08-web-port-design.md): the guest memory and the start.
 *
 * Start. win/main.c is compiled with -Dmain=recomp_main (tools/web/Makefile). main() here runs in the game's
 * worker (PROXY_TO_PTHREAD). It builds the file tree of WasmFS before the game starts:
 *   /game  the game folder, read only: each file of the page's manifest (tools/web/make_manifest.py) is fetched
 *          from the server on first use, in 1 MB blocks with HTTP range requests (web_http_fs.cpp).
 *   /user  the user folder (saves, settings): memory for now; OPFS in step 4 of the plan.
 * Then it calls the game's main with --game /game. */
#include "../host.h"
#include "../rt_host.h"

#include <emscripten.h>
#include <emscripten/wasmfs.h>
#include <errno.h>
#include <pthread.h>
#include <fcntl.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

/* The guest memory: one block from the top of emscripten's heap. Fresh wasm memory reads as zero and the browser
 * gives its pages on first use, so no page is touched here (emscripten's mmap would clear the whole block). */
void *host_reserve(size_t size)
{
    const uintptr_t align = 0x10000;
    void *p = sbrk((intptr_t)(size + align));
    if (p == (void *)-1) return NULL;
    uintptr_t a = ((uintptr_t)p + align - 1) & ~(align - 1);
    fprintf(stderr, "web: guest memory %u MB at 0x%08x\n", (unsigned)(size >> 20), (unsigned)a);
    return (void *)a;
}

int recomp_main(int argc, char **argv);

#ifndef WEB_IMAGE_SIZE
#define WEB_IMAGE_SIZE 7389184      /* GS Mod v8's cm0102 - DB 2002-03.exe */
#endif

/* Folders and files below /game come from mkdir and open: the fetch backend names each by its path below /game
 * (its URL: the game URL, "/", the path), which wasmfs_create_file would not give it. */
static void make_dirs(const char *path)
{
    char tmp[1024];
    snprintf(tmp, sizeof tmp, "%s", path);
    for (char *p = tmp + 1; *p; p++) {
        if (*p != '/') continue;
        *p = 0;
        mkdir(tmp, 0777);
        *p = '/';
    }
    mkdir(tmp, 0777);
}

void web_user_import_pending(void);                              /* web_user.c */

backend_t web_http_fs_create(const char *url);                   /* web_http_fs.cpp */
void web_http_fs_file(const char *path, double size);
void web_http_fs_gzip(const char *path);
void web_http_fs_stats(uint64_t *requests, uint64_t *bytes, uint32_t *cached_blocks);

/* A line on the console when the game folder was read again (the design doc's measurements of the traffic). */
static void *log_traffic(void *arg)
{
    (void)arg;
    uint64_t last = 0;
    for (;;) {
        sleep(5);
        uint64_t req, bytes;
        uint32_t cached;
        web_http_fs_stats(&req, &bytes, &cached);
        if (req == last) continue;
        last = req;
        fprintf(stderr, "web: game folder read: %llu requests, %llu KB, %u MB cached\n", (unsigned long long)req,
                (unsigned long long)(bytes >> 10), cached);
    }
    return NULL;
}

int main(int argc, char **argv)
{
    (void)argc; (void)argv;
    /* The page (index.html) fetched the manifest before the start and gives the URL of the game folder. */
    MAIN_THREAD_EM_ASM({ Module.webMemory = wasmMemory; });    /* the page's view of the shared memory */
    char *url = (char *)MAIN_THREAD_EM_ASM_INT({ return stringToNewUTF8(Module.webGameUrl || ''); });
    char *manifest = (char *)MAIN_THREAD_EM_ASM_INT({ return stringToNewUTF8(Module.webManifest || ''); });
    /* Settings of the runtime from the page's address: index.html?env=RECOMP_TRACE=1&env=... */
    char *env = (char *)MAIN_THREAD_EM_ASM_INT({ return stringToNewUTF8(Module.webEnv || ''); });
    for (char *kv = strtok(env, "\n"); kv; kv = strtok(NULL, "\n")) {
        char *eq = strchr(kv, '=');
        if (!eq) continue;
        *eq = 0;
        setenv(kv, eq + 1, 1);
        fprintf(stderr, "web: %s=%s\n", kv, eq + 1);
    }
    free(env);
    backend_t http = web_http_fs_create(url);
    int files = 0, dirs = 0;
    /* The sizes first: the backend makes each file of the manifest with its size when open() creates it. */
    for (char *line = manifest; line && *line;) {
        char *end = strchr(line, '\n');
        if (end) *end = 0;
        char *name = line[0] == 'f' && line[1] == ' ' ? strchr(line + 2, ' ') : NULL;
        if (name) web_http_fs_file(name + 1, strtod(line + 2, NULL));
        if (line[0] == 'g' && line[1] == ' ') web_http_fs_gzip(line + 2);
        if (!end) break;
        *end = '\n';
        line = end + 1;
    }
    if (wasmfs_create_directory("/game", 0777, http)) {
        fprintf(stderr, "web: cannot make /game: %s\n", strerror(errno));
        return 1;
    }
    for (char *line = strtok(manifest, "\n"); line; line = strtok(NULL, "\n")) {
        /* "d <path>" or "f <size> <path>", paths below the game folder with '/' */
        char path[1024];
        if (line[0] == 'd' && line[1] == ' ') {
            snprintf(path, sizeof path, "/game/%s", line + 2);
            make_dirs(path);
            dirs++;
        } else if (line[0] == 'f' && line[1] == ' ') {
            char *name = strchr(line + 2, ' ');
            if (!name) continue;
            snprintf(path, sizeof path, "/game/%s", name + 1);
            char *slash = strrchr(path, '/');
            *slash = 0;
            make_dirs(path);
            *slash = '/';
            int fd = open(path, O_CREAT | O_RDONLY, 0444);
            if (fd < 0) fprintf(stderr, "web: cannot make %s: %s\n", path, strerror(errno));
            else { close(fd); files++; }
        } else if (line[0] == 'l' && line[1] == ' ') {
            /* "l <path> <target>": a folder that is another one (GS Mod reads Data023, which is its Data) */
            char *target = strchr(line + 2, ' ');
            if (!target) continue;
            *target++ = 0;
            snprintf(path, sizeof path, "/game/%s", line + 2);
            char to[1024];
            snprintf(to, sizeof to, "/game/%s", target);
            if (symlink(to, path)) fprintf(stderr, "web: cannot link %s: %s\n", path, strerror(errno));
        }
    }
#ifdef CM0102_IMAGE_NAME
    /* The image the build was made from: a mod's folder may hold it under another name (GS Mod: cm0102_2002.exe
     * or "cm0102 - DB 2002-03.exe"). Any exe of the folder's top with the same size stands in for it. */
    {
        struct stat st;
        char want[512];
        snprintf(want, sizeof want, "/game/%s", CM0102_IMAGE_NAME);
        if (stat(want, &st) != 0) {
            const char *names[] = {"cm0102_2002.exe", "cm0102 - DB 2002-03.exe", "cm0102.exe", "cm0102_GS.exe"};
            for (unsigned i = 0; i < sizeof names / sizeof names[0]; i++) {
                char alt[512];
                snprintf(alt, sizeof alt, "/game/%s", names[i]);
                if (stat(alt, &st) == 0 && st.st_size == WEB_IMAGE_SIZE && symlink(alt, want) == 0) {
                    fprintf(stderr, "web: the image %s is %s\n", CM0102_IMAGE_NAME, names[i]);
                    break;
                }
            }
        }
    }
#endif
    free(manifest);
    free(url);
    mkdir("/user", 0777);
    /* Test runs: WEB_SETTINGS is a settings.txt for the user folder, its lines separated by ';'. */
    const char *settings = getenv("WEB_SETTINGS");
    if (settings) {
        FILE *f = fopen("/user/settings.txt", "w");
        for (const char *p = settings; f && *p; p++) fputc(*p == ';' ? '\n' : *p, f);
        if (f) { fputc('\n', f); fclose(f); }
    }
    setenv("RECOMP_USER_DIR", "/user", 0);
    setenv("HOME", "/user", 0);
    fprintf(stderr, "web: game folder: %d folders, %d files\n", dirs, files);
    web_user_import_pending();          /* the saves and settings that the page keeps in IndexedDB */
    pthread_t logger;
    if (!pthread_create(&logger, NULL, log_traffic, NULL)) pthread_detach(logger);

    char *args[] = {"cm0102", "--game", "/game", NULL};
    return recomp_main(3, args);
}
