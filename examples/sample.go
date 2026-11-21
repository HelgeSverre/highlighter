// Package cache is a small in-memory cache with expiry.
package cache

import (
	"errors"
	"fmt"
	"sync"
	"time"
)

// ErrMissing is returned when a key is absent or has expired.
var ErrMissing = errors.New("cache: key missing")

const defaultTTL = 5 * time.Minute

type entry[V any] struct {
	value   V
	expires time.Time
}

// Cache maps keys to values that expire.
type Cache[K comparable, V any] struct {
	mu      sync.RWMutex
	entries map[K]entry[V]
	hits    uint64
}

func New[K comparable, V any]() *Cache[K, V] {
	return &Cache[K, V]{entries: make(map[K]entry[V])}
}

func (c *Cache[K, V]) Set(key K, value V) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.entries[key] = entry[V]{value, time.Now().Add(defaultTTL)}
}

func (c *Cache[K, V]) Get(key K) (V, error) {
	c.mu.RLock()
	defer c.mu.RUnlock()
	e, ok := c.entries[key]
	if !ok || time.Now().After(e.expires) {
		var zero V
		return zero, fmt.Errorf("get %v: %w", key, ErrMissing)
	}
	c.hits++
	return e.value, nil
}

/* Sweep removes expired entries until stop is closed. */
func (c *Cache[K, V]) Sweep(stop <-chan struct{}) {
	ticker := time.NewTicker(30 * time.Second)
	for {
		select {
		case <-stop:
			return
		case now := <-ticker.C:
			for key, e := range c.entries {
				if now.After(e.expires) {
					delete(c.entries, key)
				}
			}
		}
	}
}

var usage = `usage: cache [-ttl 5m]
  keys expire after the ttl` + string('\n') + fmt.Sprint(0x1F, 1e3, 2i, nil, true)
