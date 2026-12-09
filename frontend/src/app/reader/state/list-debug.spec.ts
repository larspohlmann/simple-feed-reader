import { HttpHeaders } from '@angular/common/http';
import { LIST_SOURCE_KEYS, parseListDebug } from './list-debug';

describe('parseListDebug', () => {
  it('reads the source, both times and the server duration', () => {
    const headers = new HttpHeaders({
      'X-List-Source': 'cache',
      'X-List-Built-At': '2026-12-08T08:41:00Z',
      'X-List-Written-At': '2026-12-08T08:42:00Z',
      'Server-Timing': 'app;dur=6',
    });

    expect(parseListDebug(headers, 31)).toEqual({
      source: 'cache',
      builtAt: '2026-12-08T08:41:00Z',
      writtenAt: '2026-12-08T08:42:00Z',
      serverMs: 6,
      totalMs: 31,
    });
  });

  it('reads a patched cache page', () => {
    const headers = new HttpHeaders({ 'X-List-Source': 'cache-patched' });

    expect(parseListDebug(headers, 20)?.source).toBe('cache-patched');
  });

  it('labels a patched cache page with its own key', () => {
    expect(LIST_SOURCE_KEYS['cache-patched']).toBe('reader.listSource.cachePatched');
  });

  it('finds the app duration among other server timings', () => {
    const headers = new HttpHeaders({
      'X-List-Source': 'database-cached',
      'Server-Timing': 'db;dur=3, app;desc="list";dur=12',
    });

    expect(parseListDebug(headers, 20)).toMatchObject({ serverMs: 12, builtAt: null });
  });

  it('reads a fractional app duration ahead of other timings', () => {
    const headers = new HttpHeaders({
      'X-List-Source': 'cache',
      'Server-Timing': 'app;dur=12.4, db;dur=3',
    });

    expect(parseListDebug(headers, 20)?.serverMs).toBe(12.4);
  });

  it('has no server duration without an app timing', () => {
    const headers = new HttpHeaders({ 'X-List-Source': 'database-cache-off' });

    expect(parseListDebug(headers, 20)?.serverMs).toBeNull();
  });

  it.each([[new HttpHeaders()], [new HttpHeaders({ 'X-List-Source': 'somewhere' })]])(
    'is null without a known source',
    (headers) => {
      expect(parseListDebug(headers, 20)).toBeNull();
    },
  );
});
