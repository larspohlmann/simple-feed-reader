import { NgZone } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { ContentChangeMarker, LIST_CACHE_CATCH_UP_MS } from './content-change-marker';

describe('ContentChangeMarker', () => {
  let fetchMock: jest.Mock;
  let marker: ContentChangeMarker;

  const realFetch = globalThis.fetch;

  function serve(body: string): void {
    fetchMock.mockResolvedValue({ ok: true, text: async () => body } as unknown as Response);
  }

  beforeEach(() => {
    jest.useFakeTimers({ now: new Date('2026-12-27T16:00:00Z') });
    fetchMock = jest.fn();
    globalThis.fetch = fetchMock as unknown as typeof fetch;
    TestBed.configureTestingModule({
      providers: [ContentChangeMarker, { provide: API_BASE_URL, useValue: 'https://api.test' }],
    });
    marker = TestBed.inject(ContentChangeMarker);
  });

  afterEach(() => {
    jest.useRealTimers();
    globalThis.fetch = realFetch;
  });

  it('reads the marker off disk, not through HttpClient', async () => {
    serve('A\n');

    await expect(marker.read()).resolves.toBe('A');

    expect(fetchMock).toHaveBeenCalledWith('https://api.test/shared/change-marker.json', {
      cache: 'no-cache',
    });
    expect(marker.listsVersion()).toBe('A');
  });

  it('keeps the last version when a read fails', async () => {
    serve('A');
    await marker.read();
    fetchMock.mockRejectedValue(new Error('network down'));

    await expect(marker.read()).resolves.toBeNull();

    expect(marker.listsVersion()).toBe('A');
  });

  it('reads a missing marker as null', async () => {
    fetchMock.mockResolvedValue({ ok: false, text: async () => '' } as Response);

    await expect(marker.read()).resolves.toBeNull();

    expect(marker.listsVersion()).toBeNull();
  });

  it('moves again once the list cache has caught up', async () => {
    serve('A');
    await marker.read();

    jest.advanceTimersByTime(LIST_CACHE_CATCH_UP_MS - 1);
    await expect(marker.read()).resolves.toBe('A');
    expect(marker.listsVersion()).toBe('A');

    jest.advanceTimersByTime(1);
    await expect(marker.read()).resolves.toBe('A');
    const caughtUp = marker.listsVersion();
    expect(caughtUp).not.toBeNull();
    expect(caughtUp).not.toBe('A');

    jest.advanceTimersByTime(LIST_CACHE_CATCH_UP_MS);
    await expect(marker.read()).resolves.toBe('A');
    expect(marker.listsVersion()).toBe(caughtUp);
  });

  it('starts over with a new marker', async () => {
    serve('A');
    await marker.read();
    jest.advanceTimersByTime(LIST_CACHE_CATCH_UP_MS);

    serve('B');
    await marker.read();
    expect(marker.listsVersion()).toBe('B');

    jest.advanceTimersByTime(LIST_CACHE_CATCH_UP_MS - 1);
    await marker.read();
    expect(marker.listsVersion()).toBe('B');

    jest.advanceTimersByTime(1);
    await marker.read();
    expect(marker.listsVersion()).not.toBe('B');
  });

  it('enters the zone only when the version changes', async () => {
    const enterZone = jest.spyOn(TestBed.inject(NgZone), 'run');
    serve('A');
    await marker.read();
    expect(enterZone).toHaveBeenCalled();

    enterZone.mockClear();
    await marker.read();
    expect(enterZone).not.toHaveBeenCalled();

    jest.advanceTimersByTime(LIST_CACHE_CATCH_UP_MS);
    await marker.read();
    expect(enterZone).toHaveBeenCalled();

    enterZone.mockClear();
    await marker.read();
    expect(enterZone).not.toHaveBeenCalled();
  });
});
