/* host_net.h for the web build (docs/research/2026-11-08-web-gs-mvp.md, section "Network").
 *
 * A browser cannot listen for or accept TCP connections, and a WebSocket lives on the page's main thread, whose
 * event loop the game's worker never runs. So:
 *
 *   - Every socket is a slot of this file. A TCP socket has a receive ring and a send ring in the shared memory.
 *   - A connection between two sockets of this program (127.0.0.1, or this browser's own network address, see
 *     below) stays in memory: each side's send writes into the other side's receive ring.
 *   - Any other TCP connection is one WebSocket to the relay of the site (tools/web/relay/game-relay.js), opened
 *     by the page (tools/web/site/index.html, Module.webNet) on the game's request. The page writes what arrives
 *     into the slot's receive ring and sends what the game wrote into its send ring.
 *   - listen() on a non-loopback address registers the browser's network address and the port at the relay. A
 *     joiner's connect to that address and port reaches the relay, which tells the host's page ("in <id>"); the
 *     game's accept() then opens a WebSocket for that id, and the relay passes the bytes between the two.
 *   - The network address of a browser (its "code") is an IPv4 address in 10.66.0.0/16 that the page chooses and
 *     shows (Module.webNetAddr). It is the game's only adapter, so the host's game binds to it, and the joiner
 *     types it in the Join field of the game, as on a LAN.
 *   - UDP (the game list's broadcasts) stays inside the program: a datagram to 127.0.0.1 or to the own address
 *     reaches the sockets of this program bound to that port; any other datagram is dropped.
 *
 * Only the game's worker calls these functions (the pure build has no lobby thread). The page writes only the
 * words named so in the slot (state, err, rx bytes and rx_head, tx_tail, the accept ring). */
#include "../host_net.h"

#include <emscripten.h>
#include <emscripten/threading.h>
#include <arpa/inet.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#define NS_MAX 96
#define RX_CAP (512 * 1024)
#define TX_CAP (512 * 1024)
#define ACC_CAP 16
#define DGRAM_MAX 16
#define DGRAM_SIZE 2048

enum { ST_FREE, ST_NEW, ST_CONNECTING, ST_OPEN, ST_EOF, ST_FAILED, ST_LISTEN, ST_CLOSING };

typedef struct {
    uint32_t addr;
    uint16_t port, len;
    uint8_t data[DGRAM_SIZE];
} Dgram;

typedef struct {                    /* int32 words first: the page reads them by offset (index.html, NS_*) */
    _Atomic int32_t state;          /* 0 */
    _Atomic int32_t err;            /* 1  page: the WebSocket's close code when it failed */
    _Atomic uint32_t rx_head;       /* 2  producer (page or local peer) */
    _Atomic uint32_t rx_tail;       /* 3  this file */
    _Atomic uint32_t tx_head;       /* 4  this file */
    _Atomic uint32_t tx_tail;       /* 5  page */
    int32_t rx_buf, tx_buf;         /* 6, 7  addresses of the rings */
    int32_t rx_cap, tx_cap;         /* 8, 9 */
    _Atomic uint32_t acc_head;      /* 10 page: ids of joiners that the relay announced */
    _Atomic uint32_t acc_tail;      /* 11 */
    int32_t acc[ACC_CAP];           /* 12.. id, then the joiner's address in the next word: pairs */
    int32_t acc_addr[ACC_CAP];
    _Atomic int32_t released;       /* the page dropped its WebSocket: the slot may be used again */
    /* the rest only here */
    int stream, ws, local_peer;     /* local_peer: slot + 1 of the other end of an in-memory connection */
    int listening;
    int pending_local[ACC_CAP];     /* in-memory connections that wait for accept: slot + 1 */
    int npending_local;
    uint32_t baddr, paddr;
    uint16_t bport, pport;
    Dgram *dg;
    int dg_n;
} Slot;

static Slot slots[NS_MAX];
static _Thread_local int last_error;
static pthread_mutex_t lock = PTHREAD_MUTEX_INITIALIZER;
static uint32_t my_addr;            /* network order */
static uint16_t next_port = 49152;

static int fail(int code) { last_error = code; return -1; }

int hn_start(void)
{
    if (my_addr) return 0;
    char *a = (char *)MAIN_THREAD_EM_ASM_INT({ return stringToNewUTF8(Module.webNetAddr || '10.66.0.1'); });
    struct in_addr in;
    if (inet_pton(AF_INET, a, &in) != 1) inet_pton(AF_INET, "10.66.0.1", &in);
    my_addr = in.s_addr;
    fprintf(stderr, "web: network address %s (relay)\n", a);
    free(a);
    return 0;
}
int hn_error(void) { return last_error; }
uint64_t hn_ms(void) { return (uint64_t)emscripten_get_now(); }

static int is_local(uint32_t a)
{
    hn_start();
    return ((const uint8_t *)&a)[0] == 127 || a == my_addr;
}

static Slot *get(hn_sock s)
{
    if (s < 1 || s > NS_MAX) return NULL;
    Slot *k = &slots[s - 1];
    int st = atomic_load(&k->state);
    return st == ST_FREE || st == ST_CLOSING ? NULL : k;
}

static hn_sock new_slot(int stream)
{
    for (int i = 0; i < NS_MAX; i++) {
        Slot *k = &slots[i];
        int st = atomic_load(&k->state);
        if (st == ST_CLOSING && atomic_load(&k->released)) st = ST_FREE;
        if (st != ST_FREE) continue;
        if (stream && !k->rx_buf) {
            k->rx_buf = (int32_t)(intptr_t)malloc(RX_CAP);
            k->tx_buf = (int32_t)(intptr_t)malloc(TX_CAP);
            if (!k->rx_buf || !k->tx_buf) return HN_INVALID;
        }
        k->rx_cap = RX_CAP, k->tx_cap = TX_CAP;
        atomic_store(&k->err, 0);
        atomic_store(&k->rx_head, 0), atomic_store(&k->rx_tail, 0);
        atomic_store(&k->tx_head, 0), atomic_store(&k->tx_tail, 0);
        atomic_store(&k->acc_head, 0), atomic_store(&k->acc_tail, 0);
        atomic_store(&k->released, 0);
        k->stream = stream, k->ws = 0, k->local_peer = 0, k->listening = 0, k->npending_local = 0;
        k->baddr = k->paddr = 0, k->bport = k->pport = 0;
        k->dg_n = 0;
        if (!stream && !k->dg) k->dg = calloc(DGRAM_MAX, sizeof(Dgram));
        atomic_store(&k->state, ST_NEW);
        return i + 1;
    }
    return HN_INVALID;
}

hn_sock hn_socket(int stream)
{
    hn_start();
    hn_sock s = new_slot(stream);
    return s == HN_INVALID ? (fail(10024), HN_INVALID) : s;
}

static void ip_text(uint32_t a, char *out)
{
    const uint8_t *b = (const uint8_t *)&a;
    sprintf(out, "%u.%u.%u.%u", b[0], b[1], b[2], b[3]);
}

int hn_close(hn_sock s)
{
    Slot *k = get(s);
    if (!k) return fail(HN_NOTSOCK);
    if (k->local_peer) {
        Slot *p = &slots[k->local_peer - 1];
        if (p->local_peer == (int)s) {
            p->local_peer = 0;
            int st = atomic_load(&p->state);
            if (st == ST_OPEN) atomic_store(&p->state, ST_EOF);
        }
    }
    for (int i = 0; i < k->npending_local; i++) hn_close(k->pending_local[i]);
    if (k->ws) {
        atomic_store(&k->released, 0);
        atomic_store(&k->state, ST_CLOSING);
        MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.close($0); }, (int)s);
    } else {
        atomic_store(&k->released, 1);
        atomic_store(&k->state, ST_FREE);
    }
    return 0;
}

int hn_set_flag(hn_sock s, int flag, int on) { (void)flag; (void)on; return get(s) ? 0 : fail(HN_NOTSOCK); }
int hn_set_linger(hn_sock s, int on, int seconds) { (void)on; (void)seconds; return get(s) ? 0 : fail(HN_NOTSOCK); }
int hn_set_keepalive(hn_sock s, int i, int v, int c) { (void)i; (void)v; (void)c; return get(s) ? 0 : fail(HN_NOTSOCK); }

int hn_bind(hn_sock s, uint32_t addr, uint16_t port)
{
    Slot *k = get(s);
    if (!k) return fail(HN_NOTSOCK);
    if (addr && !is_local(addr)) return fail(10049);           /* WSAEADDRNOTAVAIL */
    if (k->stream && port)
        for (int i = 0; i < NS_MAX; i++) {
            Slot *o = &slots[i];
            if (o != k && get(i + 1) && o->stream && o->listening && o->bport == port &&
                (!o->baddr || !addr || o->baddr == addr))
                return fail(10048);                             /* WSAEADDRINUSE */
        }
    k->baddr = addr;
    k->bport = port ? port : next_port++;
    return 0;
}

int hn_listen(hn_sock s, int backlog)
{
    (void)backlog;
    Slot *k = get(s);
    if (!k || !k->stream) return fail(HN_NOTSOCK);
    if (!k->bport) k->bport = next_port++;
    k->listening = 1;
    atomic_store(&k->state, ST_LISTEN);
    /* Reachable from other browsers: register this address and port at the relay. */
    if (!k->baddr || k->baddr == my_addr) {
        k->ws = 1;
        /* An async call: no pointer to this stack; the address goes as its number (network order). */
        MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.listen($0, Module.webNet.ip($1), $2, $3); },
                                 (int)s, (int)my_addr, (int)k->bport, k);
    }
    return 0;
}

hn_sock hn_accept(hn_sock s, uint32_t *addr, uint16_t *port)
{
    Slot *k = get(s);
    if (!k || !k->listening) return fail(HN_INVAL), HN_INVALID;
    if (k->npending_local) {
        hn_sock c = k->pending_local[0];
        memmove(k->pending_local, k->pending_local + 1, (size_t)--k->npending_local * sizeof(int));
        Slot *ck = &slots[c - 1];
        if (addr) *addr = ck->paddr;
        if (port) *port = ck->pport;
        return c;
    }
    uint32_t t = atomic_load(&k->acc_tail);
    if (t == atomic_load(&k->acc_head)) return fail(HN_WOULDBLOCK), HN_INVALID;
    int id = k->acc[t % ACC_CAP];
    uint32_t from = (uint32_t)k->acc_addr[t % ACC_CAP];
    atomic_store(&k->acc_tail, t + 1);
    hn_sock c = new_slot(1);
    if (c == HN_INVALID) return fail(10024), HN_INVALID;
    Slot *ck = &slots[c - 1];
    ck->ws = 1;
    ck->paddr = from, ck->pport = (uint16_t)(50000 + (id & 0x3fff));
    ck->baddr = my_addr, ck->bport = k->bport;
    atomic_store(&ck->state, ST_OPEN);              /* the relay holds the joiner's bytes until this one opens */
    MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.accept($0, $1, $2); }, (int)c, id, ck);
    if (addr) *addr = ck->paddr;
    if (port) *port = ck->pport;
    fprintf(stderr, "web: net: accepted relay connection %d\n", id);
    return c;
}

static uint32_t rx_avail(Slot *k) { return atomic_load(&k->rx_head) - atomic_load(&k->rx_tail); }
static uint32_t tx_room(Slot *k) { return (uint32_t)k->tx_cap - (atomic_load(&k->tx_head) - atomic_load(&k->tx_tail)); }

int hn_connect(hn_sock s, uint32_t addr, uint16_t port, int timeout_ms)
{
    Slot *k = get(s);
    if (!k || !k->stream) return fail(HN_NOTSOCK);
    if (!k->bport) k->bport = next_port++;
    k->paddr = addr, k->pport = port;
    if (is_local(addr)) {           /* in memory: find the listen socket of this program */
        for (int i = 0; i < NS_MAX; i++) {
            Slot *l = &slots[i];
            if (!get(i + 1) || !l->listening || l->bport != port) continue;
            if (l->baddr && l->baddr != addr && !(((const uint8_t *)&addr)[0] == 127 && l->baddr == my_addr)) continue;
            if (l->npending_local >= ACC_CAP) return fail(10061);
            hn_sock c = new_slot(1);
            if (c == HN_INVALID) return fail(10024);
            Slot *ck = &slots[c - 1];
            ck->paddr = k->baddr ? k->baddr : addr, ck->pport = k->bport;
            ck->baddr = addr, ck->bport = port;
            ck->local_peer = (int)s, k->local_peer = (int)c;
            atomic_store(&ck->state, ST_OPEN);
            atomic_store(&k->state, ST_OPEN);
            l->pending_local[l->npending_local++] = (int)c;
            return 0;
        }
        return fail(10061);         /* WSAECONNREFUSED */
    }
    char a[16];
    ip_text(addr, a);
    k->ws = 1;
    atomic_store(&k->state, ST_CONNECTING);
    MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.connect($0, Module.webNet.ip($1), $2, Module.webNet.ip($3), $4); },
                             (int)s, (int)addr, (int)port, (int)my_addr, k);
    uint64_t until = hn_ms() + (uint64_t)(timeout_ms > 0 ? timeout_ms : 10000);
    while (atomic_load(&k->state) == ST_CONNECTING && hn_ms() < until) usleep(2000);
    int st = atomic_load(&k->state);
    if (st == ST_OPEN) {
        fprintf(stderr, "web: net: connected to %s:%d through the relay\n", a, port);
        return 0;
    }
    fprintf(stderr, "web: net: connect to %s:%d failed (state %d, code %d)\n", a, port, st, atomic_load(&k->err));
    /* The game closes this socket and may make a new one. */
    return fail(st == ST_CONNECTING ? HN_TIMEDOUT : 10061);
}

static long put_ring(uint8_t *ring, uint32_t cap, _Atomic uint32_t *head, uint32_t room, const void *buf, size_t n)
{
    if (n > room) n = room;
    uint32_t h = atomic_load(head);
    for (size_t i = 0; i < n;) {
        uint32_t at = (h + (uint32_t)i) % cap;
        size_t part = cap - at < n - i ? cap - at : n - i;
        memcpy(ring + at, (const uint8_t *)buf + i, part);
        i += part;
    }
    atomic_store(head, h + (uint32_t)n);
    return (long)n;
}

long hn_send(hn_sock s, const void *buf, size_t n)
{
    Slot *k = get(s);
    if (!k || !k->stream) return fail(HN_NOTSOCK);
    int st = atomic_load(&k->state);
    if (st == ST_FAILED || (k->ws == 0 && !k->local_peer)) return fail(st == ST_FAILED ? HN_CONNRESET : HN_NOTCONN);
    if (n == 0) return 0;
    long r;
    if (k->local_peer) {
        Slot *p = &slots[k->local_peer - 1];
        uint32_t room = (uint32_t)p->rx_cap - rx_avail(p);
        r = put_ring((uint8_t *)(intptr_t)p->rx_buf, (uint32_t)p->rx_cap, &p->rx_head, room, buf, n);
    } else {
        r = put_ring((uint8_t *)(intptr_t)k->tx_buf, (uint32_t)k->tx_cap, &k->tx_head, tx_room(k), buf, n);
        if (r > 0) MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.flush($0); }, (int)s);
    }
    return r > 0 ? r : fail(HN_WOULDBLOCK);
}

static long take(hn_sock s, void *buf, size_t n, int peek)
{
    Slot *k = get(s);
    if (!k || !k->stream) return fail(HN_NOTSOCK);
    uint32_t avail = rx_avail(k);
    if (avail) {
        if (n > avail) n = avail;
        uint32_t t = atomic_load(&k->rx_tail), cap = (uint32_t)k->rx_cap;
        const uint8_t *ring = (const uint8_t *)(intptr_t)k->rx_buf;
        for (size_t i = 0; i < n;) {
            uint32_t at = (t + (uint32_t)i) % cap;
            size_t part = cap - at < n - i ? cap - at : n - i;
            memcpy((uint8_t *)buf + i, ring + at, part);
            i += part;
        }
        if (!peek) atomic_store(&k->rx_tail, t + (uint32_t)n);
        return (long)n;
    }
    int st = atomic_load(&k->state);
    if (st == ST_EOF) return 0;
    if (st == ST_FAILED) return fail(HN_CONNRESET);
    if (st != ST_OPEN && st != ST_CONNECTING) return fail(HN_NOTCONN);
    return fail(HN_WOULDBLOCK);
}
long hn_recv(hn_sock s, void *buf, size_t n) { return take(s, buf, n, 0); }
long hn_peek(hn_sock s, void *buf, size_t n) { return take(s, buf, n, 1); }

int hn_shutdown_send(hn_sock s)
{
    Slot *k = get(s);
    if (!k) return fail(HN_NOTSOCK);
    if (k->local_peer) {
        Slot *p = &slots[k->local_peer - 1];
        if (atomic_load(&p->state) == ST_OPEN) atomic_store(&p->state, ST_EOF);
    } else if (k->ws) {
        MAIN_THREAD_ASYNC_EM_ASM({ Module.webNet && Module.webNet.shutdown($0); }, (int)s);
    }
    return 0;
}

long hn_sendto(hn_sock s, const void *buf, size_t n, uint32_t addr, uint16_t port)
{
    Slot *k = get(s);
    if (!k || k->stream) return fail(HN_NOTSOCK);
    if (!k->bport) k->bport = next_port++;
    const uint8_t *b = (const uint8_t *)&addr;
    int bcast = b[3] == 255 || addr == 0xffffffffu;
    if (n > DGRAM_SIZE) n = DGRAM_SIZE;
    if (bcast || is_local(addr))
        for (int i = 0; i < NS_MAX; i++) {
            Slot *o = &slots[i];
            if (o == k || !get(i + 1) || o->stream || o->bport != port || o->dg_n >= DGRAM_MAX) continue;
            Dgram *d = &o->dg[o->dg_n++];
            d->addr = k->baddr ? k->baddr : my_addr, d->port = k->bport, d->len = (uint16_t)n;
            memcpy(d->data, buf, n);
        }
    return (long)n;
}

long hn_recvfrom(hn_sock s, void *buf, size_t n, uint32_t *addr, uint16_t *port)
{
    Slot *k = get(s);
    if (!k || k->stream) return fail(HN_NOTSOCK);
    if (!k->dg_n) return fail(HN_WOULDBLOCK);
    Dgram d = k->dg[0];
    memmove(k->dg, k->dg + 1, (size_t)--k->dg_n * sizeof(Dgram));
    if (n > d.len) n = d.len;
    memcpy(buf, d.data, n);
    if (addr) *addr = d.addr;
    if (port) *port = d.port;
    return (long)n;
}

static int ready(Slot *k, int read)
{
    int st = atomic_load(&k->state);
    if (!k->stream) return read ? k->dg_n > 0 : 1;
    if (k->listening) return read && (k->npending_local || atomic_load(&k->acc_tail) != atomic_load(&k->acc_head));
    if (read) return rx_avail(k) || st == ST_EOF || st == ST_FAILED;
    if (st == ST_FAILED) return 1;
    if (st != ST_OPEN) return 0;
    if (k->local_peer) { Slot *p = &slots[k->local_peer - 1]; return rx_avail(p) < (uint32_t)p->rx_cap; }
    return tx_room(k) > 0;
}

int hn_wait(hn_sock s, int read, int ms)
{
    Slot *k = get(s);
    if (!k) return fail(HN_NOTSOCK);
    uint64_t until = hn_ms() + (uint64_t)(ms > 0 ? ms : 0);
    for (;;) {
        if (ready(k, read)) return 1;
        if (hn_ms() >= until) return 0;
        usleep(1000);
    }
}

int hn_readable_bytes(hn_sock s, uint32_t *n)
{
    Slot *k = get(s);
    if (!k) return fail(HN_NOTSOCK);
    *n = k->stream ? rx_avail(k) : (k->dg_n ? k->dg[0].len : 0);
    return 0;
}

int hn_hostname(char *out, size_t room)
{
    hn_start();
    const uint8_t *b = (const uint8_t *)&my_addr;
    snprintf(out, room, "browser-%u-%u", b[2], b[3]);
    return 0;
}

int hn_adapters(uint32_t *addr, uint32_t *mask, int max)
{
    hn_start();
    if (max < 1) return 0;
    addr[0] = my_addr;
    mask[0] = htonl(0xffff0000u);
    return 1;
}

typedef struct { void (*fn)(void *); void *arg; } Start;
static void *thread_main(void *p)
{
    Start st = *(Start *)p;
    free(p);
    st.fn(st.arg);
    return NULL;
}
int hn_thread(void (*fn)(void *), void *arg)
{
    Start *st = malloc(sizeof *st);
    if (!st) return -1;
    st->fn = fn, st->arg = arg;
    pthread_t t;
    if (pthread_create(&t, NULL, thread_main, st)) { free(st); return -1; }
    pthread_detach(t);
    return 0;
}
void hn_lock(void) { pthread_mutex_lock(&lock); }
void hn_unlock(void) { pthread_mutex_unlock(&lock); }
void hn_sleep(int ms) { usleep((useconds_t)ms * 1000u); }

int hn_resolve(const char *name, uint32_t *addr)
{
    struct in_addr in;
    if (inet_pton(AF_INET, name, &in) != 1) return fail(11001);  /* WSAHOST_NOT_FOUND */
    *addr = in.s_addr;
    return 0;
}
int hn_route_address(uint32_t *addr) { hn_start(); *addr = my_addr; return 0; }

int hn_pair(hn_sock *a, hn_sock *b)
{
    hn_sock x = new_slot(1), y = new_slot(1);
    if (x == HN_INVALID || y == HN_INVALID) return fail(10024);
    slots[x - 1].local_peer = (int)y, slots[y - 1].local_peer = (int)x;
    atomic_store(&slots[x - 1].state, ST_OPEN);
    atomic_store(&slots[y - 1].state, ST_OPEN);
    *a = x, *b = y;
    return 0;
}

int hn_trust_roots(void (*add)(void *ctx, const unsigned char *data, size_t n, int pem), void *ctx)
{
    (void)add; (void)ctx;
    return 0;
}
int hn_verify_server(const unsigned char *const *der, const size_t *len, int n, const char *host)
{
    (void)der; (void)len; (void)n; (void)host;
    return -1;
}
