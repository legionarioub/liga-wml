/* The game folder of the web build: a WasmFS backend whose files are read from the web server on demand
 * (docs/research/2026-11-08-web-port-design.md, "Files").
 *
 * Each read that needs bytes not yet here makes one synchronous HTTP range request (XMLHttpRequest in the game's
 * worker, where a synchronous request is allowed) for the 1 MB blocks that hold them. The blocks stay in a cache of
 * WEB_HTTP_CACHE_MB, the least recently used going first, so the 200 MB language.ldb never needs to be in memory
 * whole. The sizes come from the page's manifest (web_host.c): no HEAD request for each file.
 *
 * Why not emscripten's fetch backend (wasmfs_create_fetch_backend): it reads through a helper thread, and in about
 * half of the starts in Chrome its creation never returned (prototype runs, 2026-11-08); it also keeps every byte it
 * ever fetched and asks the server for each file's size first.
 *
 * Files that are not in the manifest and are created below the folder (a file the game writes next to its data)
 * live in memory, as with WasmFS's memory backend. Files of the manifest are read only.
 *
 * This uses WasmFS's internal classes (system/lib/wasmfs of emscripten 4.0.9), which emscripten may change. */
#include "backend.h"
#include "file.h"
#include "memory_backend.h"
#include "wasmfs.h"

#include <emscripten.h>

#include <list>
#include <mutex>
#include <string>
#include <unordered_map>
#include <vector>

#include <errno.h>
#include <stdio.h>
#include <stdlib.h>

using namespace wasmfs;

/* Reads [start, start + len) of url into dst; the bytes read, or -status when the server refused. */
EM_JS(int, web_http_get, (const char *url, double start, int len, uint8_t *dst), {
    var x = new XMLHttpRequest();
    x.open('GET', UTF8ToString(url).split('%').join('%25').split('#').join('%23').split('?').join('%3F'), false);
    x.responseType = 'arraybuffer';
    x.setRequestHeader('Range', 'bytes=' + start + '-' + (start + len - 1));
    try {
        x.send(null);
    } catch (e) {
        return -1;
    }
    if (x.status != 206 && x.status != 200) return -(x.status || 1);
    var b = new Uint8Array(x.response);
    if (x.status == 200) b = b.subarray(start, start + len);    /* a server without ranges: the whole file came */
    if (b.length > len) b = b.subarray(0, len);
    HEAPU8.set(b, dst >>> 0);
    return b.length;
});

/* The whole of url (a gzip file that the server sends with Content-Encoding: gzip, so the browser inflates it) into
 * dst, which holds size bytes. The bytes read, or -status. */
EM_JS(int, web_http_get_whole, (const char *url, double size, uint8_t *dst), {
    var x = new XMLHttpRequest();
    x.open('GET', UTF8ToString(url).split('%').join('%25').split('#').join('%23').split('?').join('%3F'), false);
    x.responseType = 'arraybuffer';
    try {
        x.send(null);
    } catch (e) {
        return -1;
    }
    if (x.status != 200) return -(x.status || 1);
    var b = new Uint8Array(x.response);
    if (b.length != size) return -2;
    HEAPU8.set(b, dst >>> 0);
    return b.length;
});

namespace {

const size_t BLOCK = 1u << 20;
const size_t RUN_MAX = 8;            /* blocks in one request at most */

std::mutex cache_mutex;
size_t cache_max_blocks = 192;       /* WEB_HTTP_CACHE_MB */
std::unordered_map<std::string, off_t> sizes;   /* path below the folder -> size, from the manifest */
std::unordered_map<std::string, bool> gzipped;  /* files with a <path>.gz beside them ("g" lines of the manifest) */
std::string base_url;
uint64_t stat_requests, stat_bytes;

class HttpFile;
HttpFile *kept_whole;                /* the last gz file closed keeps its bytes until another one is closed */
struct Key {
    HttpFile *file;
    uint32_t block;
    bool operator==(const Key &o) const { return file == o.file && block == o.block; }
};
struct KeyHash {
    size_t operator()(const Key &k) const { return std::hash<void *>()(k.file) ^ (size_t)k.block * 0x9e3779b97f4a7c15ull; }
};
struct Entry {
    std::vector<uint8_t> data;
    std::list<Key>::iterator lru;
};
std::list<Key> lru;                  /* the front: used last */
std::unordered_map<Key, Entry, KeyHash> blocks;

class HttpFile : public DataFile {
    friend class HttpDirectory;
    std::string url;
    off_t size;
    bool gz;                         /* read whole from url + ".gz" on first read, kept while the file is open */
    std::vector<uint8_t> whole;
    int opens = 0;

    int open(oflags_t flags) override
    {
        if ((flags & O_ACCMODE) != O_RDONLY) return -EACCES;
        opens++;
        return 0;
    }
    int close() override
    {
        std::lock_guard<std::mutex> lock(cache_mutex);
        if (opens > 0 && --opens == 0 && !whole.empty() && kept_whole != this) {
            if (kept_whole) kept_whole->drop_whole();
            kept_whole = this;       /* GS Mod opens language.ldb twice at the start */
        }
        return 0;
    }
    void drop_whole() { if (!opens) std::vector<uint8_t>().swap(whole); }
    int flush() override { return 0; }
    off_t getSize() override { return size; }
    int setSize(off_t) override { return -EACCES; }
    ssize_t write(const uint8_t *, size_t, off_t) override { return -EACCES; }

    /* The blocks first..last (all missing), in one request. */
    int fetch(uint32_t first, uint32_t last)
    {
        off_t start = (off_t)first * BLOCK;
        off_t end = (off_t)(last + 1) * BLOCK;
        if (end > size) end = size;
        std::vector<uint8_t> buf((size_t)(end - start));
        int n = web_http_get(url.c_str(), (double)start, (int)buf.size(), buf.data());
        if (n < 0) {
            fprintf(stderr, "web: %s: HTTP %d\n", url.c_str(), -n);
            return -EIO;
        }
        if ((size_t)n < buf.size()) buf.resize((size_t)n);
        stat_requests++;
        stat_bytes += (uint64_t)n;
        for (uint32_t b = first; b <= last; b++) {
            size_t at = (size_t)(b - first) * BLOCK;
            if (at >= buf.size()) break;
            size_t take = buf.size() - at < BLOCK ? buf.size() - at : BLOCK;
            lru.push_front(Key{this, b});
            Entry &e = blocks[Key{this, b}];
            e.data.assign(buf.begin() + at, buf.begin() + at + take);
            e.lru = lru.begin();
        }
        while (blocks.size() > cache_max_blocks) {
            blocks.erase(lru.back());
            lru.pop_back();
        }
        return 0;
    }

    ssize_t read(uint8_t *buf, size_t len, off_t offset) override
    {
        if (offset < 0) return -EINVAL;
        if (offset >= size || !len) return 0;
        if ((off_t)len > size - offset) len = (size_t)(size - offset);
        std::lock_guard<std::mutex> lock(cache_mutex);
        if (gz) {
            if (whole.empty()) {
                whole.resize((size_t)size);
                int n = web_http_get_whole((url + ".gz").c_str(), (double)size, whole.data());
                if (n != (int)size) {
                    fprintf(stderr, "web: %s.gz: HTTP %d, reading by ranges\n", url.c_str(), -n);
                    std::vector<uint8_t>().swap(whole);
                    gz = false;
                } else {
                    stat_requests++;
                    stat_bytes += (uint64_t)size;
                }
            }
            if (gz) {
                memcpy(buf, whole.data() + offset, len);
                return (ssize_t)len;
            }
        }
        uint32_t first = (uint32_t)(offset / BLOCK), last = (uint32_t)((offset + (off_t)len - 1) / BLOCK);
        /* Fetch the missing blocks, consecutive ones together. */
        for (uint32_t b = first; b <= last;) {
            if (blocks.count(Key{this, b})) { b++; continue; }
            uint32_t e = b;
            while (e < last && e - b + 1 < RUN_MAX && !blocks.count(Key{this, e + 1})) e++;
            if (int err = fetch(b, e)) return err;
            b = e + 1;
        }
        size_t done = 0;
        for (uint32_t b = first; b <= last; b++) {
            auto it = blocks.find(Key{this, b});
            if (it == blocks.end()) return done ? (ssize_t)done : -EIO;   /* evicted by its own read: a huge read */
            lru.splice(lru.begin(), lru, it->second.lru);
            off_t block_at = (off_t)b * BLOCK;
            size_t from = (size_t)(offset + (off_t)done - block_at);
            size_t take = it->second.data.size() > from ? it->second.data.size() - from : 0;
            if (take > len - done) take = len - done;
            memcpy(buf + done, it->second.data.data() + from, take);
            done += take;
            if (take == 0) break;
        }
        return (ssize_t)done;
    }

public:
    HttpFile(const std::string &url, off_t size, bool gz, mode_t mode, backend_t backend)
        : DataFile(mode, backend), url(url), size(size), gz(gz) {}
};

class HttpDirectory : public MemoryDirectory {
    std::string path;    /* below the folder, "" for the folder itself */

    std::string child(const std::string &name) const { return path.empty() ? name : path + "/" + name; }

    std::shared_ptr<DataFile> insertDataFile(const std::string &name, mode_t mode) override
    {
        std::shared_ptr<DataFile> f;
        auto it = sizes.find(child(name));
        if (it != sizes.end()) f = std::make_shared<HttpFile>(base_url + "/" + child(name), it->second,
                                                               gzipped.count(child(name)) > 0, 0444, getBackend());
        else f = std::make_shared<MemoryDataFile>(mode, getBackend());
        insertChild(name, f);
        return f;
    }
    std::shared_ptr<Directory> insertDirectory(const std::string &name, mode_t mode) override
    {
        auto d = std::make_shared<HttpDirectory>(child(name), mode, getBackend());
        insertChild(name, d);
        return d;
    }

public:
    HttpDirectory(const std::string &path, mode_t mode, backend_t backend) : MemoryDirectory(mode, backend), path(path) {}
};

class HttpBackend : public Backend {
public:
    std::shared_ptr<DataFile> createFile(mode_t mode) override { return std::make_shared<MemoryDataFile>(mode, this); }
    std::shared_ptr<Directory> createDirectory(mode_t mode) override
    {
        return std::make_shared<HttpDirectory>("", mode, this);
    }
    std::shared_ptr<Symlink> createSymlink(std::string target) override
    {
        return std::make_shared<MemorySymlink>(target, this);
    }
};

} // namespace

extern "C" {

/* The backend for the folder at url; then wasmfs_create_directory(path, mode, backend), then mkdir and
 * open(O_CREAT) of each folder and file of the manifest below it, after web_http_fs_file gave its size. */
backend_t web_http_fs_create(const char *url)
{
    base_url = url;
    while (!base_url.empty() && base_url.back() == '/') base_url.pop_back();
    const char *mb = getenv("WEB_HTTP_CACHE_MB");
    if (mb && atoi(mb) >= 8) cache_max_blocks = (size_t)atoi(mb);
    return wasmFS.addBackend(std::make_unique<HttpBackend>());
}

/* A file of the manifest: its path below the folder ('/') and its size. */
void web_http_fs_file(const char *path, double size) { sizes[path] = (off_t)size; }
/* A file of the manifest whose gzip copy <path>.gz lies beside it on the server. */
void web_http_fs_gzip(const char *path) { gzipped[path] = true; }

/* Requests and bytes so far (the design doc's measurements). */
void web_http_fs_stats(uint64_t *requests, uint64_t *bytes, uint32_t *cached_blocks)
{
    std::lock_guard<std::mutex> lock(cache_mutex);
    *requests = stat_requests;
    *bytes = stat_bytes;
    *cached_blocks = (uint32_t)blocks.size();
}

} // extern "C"
