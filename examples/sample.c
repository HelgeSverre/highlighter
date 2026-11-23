/* A fixed-size ring buffer of bytes. */
#include <stdio.h>
#include <stdint.h>
#include <string.h>

#define RING_SIZE 64
#define MIN(a, b) ((a) < (b) ? (a) : (b))

typedef struct ring {
    uint8_t data[RING_SIZE];
    size_t head;
    size_t count;
} ring_t;

typedef uint8_t cell;
typedef int (*ring_visitor)(cell value, void *context);

static int ring_push(struct ring *r, uint8_t byte)
{
    if (r->count == RING_SIZE) {
        return -1; // full
    }
    r->data[(r->head + r->count++) % RING_SIZE] = byte;
    return 0;
}

int ring_each(const ring_t *r, ring_visitor visit, void *context)
{
    int visited = 0;
    for (size_t i = 0; i < r->count; i++) {
        visited += visit(r->data[(r->head + i) % RING_SIZE], context);
    }
    return visited;
}

static size_t ring_read(ring_t *r, uint8_t *out, size_t max)
{
    size_t n = MIN(max, r->count);
    for (size_t i = 0; i < n; i++) {
        out[i] = r->data[r->head];
        r->head = (r->head + 1) % RING_SIZE;
    }
    r->count -= n;
    return n;
}

int main(void)
{
    ring_t ring = {0};
    const char *text = "hello\tring\n";
    for (const char *p = text; *p != '\0'; p++) {
        ring_push(&ring, (uint8_t) *p);
    }
    uint8_t buffer[16];
    size_t got = ring_read(&ring, buffer, sizeof buffer);
    printf("%zu bytes, first 0x%02X, %.1f%%\n", got, buffer[0], 100.0f * got / RING_SIZE);
    return ring.count == 0UL ? 0 : 1;
}
