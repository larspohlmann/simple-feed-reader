import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse, HttpEventType, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { ArticleSummaryApi } from './article-summary-api';
import { parseProblem } from '../../../core/problem';
import { SummaryStreamEvent } from './summary.models';

const SAVED = { text: 'AB', source: 'reader', model: 'm', createdAt: '2026-12-12T10:00:00Z' };

describe('ArticleSummaryApi', () => {
  let api: ArticleSummaryApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(ArticleSummaryApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('streams deltas then done from download progress and posts the entry body', () => {
    const seen: SummaryStreamEvent[] = [];
    api
      .generate({ kind: 'entry', entryId: 7, source: 'reader' }, 'body')
      .subscribe((event) => seen.push(event));

    const request = ctrl.expectOne('https://api.test/api/entries/7/summary');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ text: 'body', source: 'reader' });

    const first = 'event: delta\ndata: {"text":"A"}\n\n';
    const second =
      first + 'event: delta\ndata: {"text":"AB"}\n\nevent: symfony:debug:x\ndata: 1\n\n';
    const third = second + `event: done\ndata: ${JSON.stringify(SAVED)}\n\n`;
    request.event({
      type: HttpEventType.DownloadProgress,
      loaded: first.length,
      partialText: first,
    });
    request.event({
      type: HttpEventType.DownloadProgress,
      loaded: second.length,
      partialText: second,
    });
    request.event({
      type: HttpEventType.DownloadProgress,
      loaded: third.length,
      partialText: third,
    });
    request.flush(third);

    expect(seen).toEqual([
      { type: 'delta', text: 'A' },
      { type: 'delta', text: 'AB' },
      { type: 'done', summary: SAVED },
    ]);
  });

  it('emits an error event carrying the problem', () => {
    const seen: SummaryStreamEvent[] = [];
    api
      .generate({ kind: 'entry', entryId: 7, source: 'reader' }, 'b')
      .subscribe((event) => seen.push(event));
    const problem = { type: 't', title: 'Boom', status: 502 };
    const text = `event: error\ndata: ${JSON.stringify(problem)}\n\n`;

    const request = ctrl.expectOne('https://api.test/api/entries/7/summary');
    request.event({ type: HttpEventType.DownloadProgress, loaded: text.length, partialText: text });
    request.flush(text);

    expect(seen).toEqual([{ type: 'error', problem }]);
  });

  it('posts a link target to the reader endpoint', () => {
    api.generate({ kind: 'link', url: 'https://x.test/a', token: 'tok' }, 'body').subscribe();

    const request = ctrl.expectOne('https://api.test/api/reader/summary');
    expect(request.request.body).toEqual({ url: 'https://x.test/a', token: 'tok', text: 'body' });
    request.flush('');
  });

  it('keeps the problem body of a refusal readable by parseProblem', () => {
    let failure: HttpErrorResponse | undefined;
    api
      .generate({ kind: 'entry', entryId: 7, source: 'reader' }, 'b')
      .subscribe({ error: (error) => (failure = error) });

    ctrl
      .expectOne('https://api.test/api/entries/7/summary')
      .flush(
        '{"type":"/problems/summaries_unavailable","title":"Summaries are off","status":409}',
        {
          status: 409,
          statusText: 'Conflict',
        },
      );

    expect(failure?.status).toBe(409);
    expect(parseProblem(failure as HttpErrorResponse)).toMatchObject({
      type: '/problems/summaries_unavailable',
      title: 'Summaries are off',
    });
  });

  it('turns a malformed data line into an error event', () => {
    const seen: SummaryStreamEvent[] = [];
    api
      .generate({ kind: 'entry', entryId: 7, source: 'reader' }, 'b')
      .subscribe((event) => seen.push(event));
    const text = 'event: delta\ndata: {oops\n\n';

    const request = ctrl.expectOne('https://api.test/api/entries/7/summary');
    request.event({ type: HttpEventType.DownloadProgress, loaded: text.length, partialText: text });
    request.flush(text);

    expect(seen).toHaveLength(1);
    expect(seen[0].type).toBe('error');
  });

  it('keeps non-ASCII text in a delta', () => {
    const seen: SummaryStreamEvent[] = [];
    api
      .generate({ kind: 'entry', entryId: 7, source: 'reader' }, 'b')
      .subscribe((event) => seen.push(event));
    const text = 'event: delta\ndata: {"text":"Größe ö 🎉"}\n\n';

    const request = ctrl.expectOne('https://api.test/api/entries/7/summary');
    request.event({ type: HttpEventType.DownloadProgress, loaded: text.length, partialText: text });
    request.flush(text);

    expect(seen).toEqual([{ type: 'delta', text: 'Größe ö 🎉' }]);
  });
});
