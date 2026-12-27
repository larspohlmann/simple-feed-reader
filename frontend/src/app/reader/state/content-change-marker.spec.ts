import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { ContentChangeMarker } from './content-change-marker';

describe('ContentChangeMarker', () => {
  let fetchMock: jest.Mock;
  let marker: ContentChangeMarker;

  const realFetch = globalThis.fetch;

  function serve(body: string): void {
    fetchMock.mockResolvedValue({ ok: true, text: async () => body } as unknown as Response);
  }

  beforeEach(() => {
    fetchMock = jest.fn();
    globalThis.fetch = fetchMock as unknown as typeof fetch;
    TestBed.configureTestingModule({
      providers: [ContentChangeMarker, { provide: API_BASE_URL, useValue: 'https://api.test' }],
    });
    marker = TestBed.inject(ContentChangeMarker);
  });

  afterEach(() => {
    globalThis.fetch = realFetch;
  });

  it('reads the marker off disk, not through HttpClient', async () => {
    serve('A\n');

    await expect(marker.read()).resolves.toBe('A');

    expect(fetchMock).toHaveBeenCalledWith('https://api.test/shared/change-marker.json', {
      cache: 'no-cache',
    });
    expect(marker.token()).toBe('A');
  });

  it('keeps the last token when a read fails', async () => {
    serve('A');
    await marker.read();
    fetchMock.mockRejectedValue(new Error('network down'));

    await expect(marker.read()).resolves.toBeNull();

    expect(marker.token()).toBe('A');
  });

  it('reads a missing marker as null', async () => {
    fetchMock.mockResolvedValue({ ok: false, text: async () => '' } as Response);

    await expect(marker.read()).resolves.toBeNull();

    expect(marker.token()).toBeNull();
  });
});
