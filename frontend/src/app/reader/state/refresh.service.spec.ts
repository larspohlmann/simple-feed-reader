import { effect } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { MAX_BUSY_RETRIES, RefreshService } from './refresh.service';
import { RefreshReport } from '../models';
import { refreshReport } from '../../../testing/refresh-report';

const report = (over: Partial<RefreshReport>) =>
  refreshReport({ status: 'partial', progress: { done: 5, total: 10 }, remaining: 5, ...over });

describe('RefreshService', () => {
  let service: RefreshService;
  let ctrl: HttpTestingController;
  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    service = TestBed.inject(RefreshService);
    ctrl = TestBed.inject(HttpTestingController);
  });

  it('loops partial then completes and calls onDone', () => {
    const done = jest.fn();
    service.run(done);
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 5 }));
    expect(service.running()).toBe(true);
    ctrl.expectOne('https://api.test/api/refresh').flush(
      report({
        status: 'completed',
        remaining: 0,
        fetched: 10,
        progress: { done: 10, total: 10 },
      }),
    );
    expect(service.running()).toBe(false);
    expect(service.fraction()).toBe(1);
    expect(done).toHaveBeenCalledTimes(1);
  });

  // A backend that reports the same `remaining` twice is making no progress.
  // Polling on regardless is what sent 89 requests to one rationed Reddit feed
  // in production, because a throttled feed writes no fetch time and so never
  // left the due set (#302). The loop must stop rather than hammer.
  it('stops when remaining does not decrease', () => {
    const done = jest.fn();
    service.run(done);

    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 1 }));
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 1 }));

    ctrl.verify();
    expect(service.running()).toBe(false);
    expect(service.failure()).toEqual({ kind: 'stalled' });
    expect(done).toHaveBeenCalledTimes(1);
  });

  it('keeps looping while remaining actually falls', () => {
    service.run();

    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 3 }));
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 2 }));
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'completed', remaining: 0 }));

    expect(service.running()).toBe(false);
    expect(service.failure()).toBeNull();
  });

  it('emits a slice tick for every partial report, not just at the end', () => {
    const ticks: number[] = [];
    TestBed.runInInjectionContext(() => {
      effect(() => ticks.push(service.slice()));
    });
    TestBed.tick(); // flush the effect's initial run — captures the starting 0

    service.run();

    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'partial', remaining: 2, fetched: 2 }));
    TestBed.tick();

    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'completed', remaining: 0, fetched: 4 }));
    TestBed.tick();

    // 0 on subscribe, then one increment per landed report.
    expect(ticks).toEqual([0, 1, 2]);
  });

  // #721: the server owns the progress figure; the client only renders it.
  describe('progress comes from the server, not from arithmetic here', () => {
    it('reports the run the server describes, not the slice', () => {
      service.run();
      ctrl.expectOne('https://api.test/api/refresh').flush(
        report({
          status: 'partial',
          remaining: 180,
          fetched: 20,
          progress: { done: 20, total: 200 },
        }),
      );

      expect(service.progress()).toEqual({ done: 20, total: 200 });
      expect(service.fraction()).toBeCloseTo(0.1);
    });

    it('is empty before the first slice lands', () => {
      service.run();

      expect(service.progress()).toEqual({ done: 0, total: 0 });
      expect(service.fraction()).toBe(0);
    });

    it('starts the next run from zero rather than from the last one', () => {
      service.run();
      ctrl.expectOne('https://api.test/api/refresh').flush(
        report({
          status: 'completed',
          remaining: 0,
          fetched: 4,
          progress: { done: 4, total: 4 },
        }),
      );
      expect(service.fraction()).toBe(1);

      service.run();

      expect(service.progress()).toEqual({ done: 0, total: 0 });
      expect(service.fraction()).toBe(0);
      ctrl.expectOne('https://api.test/api/refresh').flush(
        report({
          status: 'completed',
          remaining: 0,
          fetched: 4,
          progress: { done: 4, total: 4 },
        }),
      );
    });

    // A server that reports more done than total would be a bug, but the bar must
    // not render past its own track if one ever does.
    it('never renders past full', () => {
      service.run();
      ctrl.expectOne('https://api.test/api/refresh').flush(
        report({
          status: 'completed',
          remaining: 0,
          fetched: 12,
          progress: { done: 12, total: 10 },
        }),
      );

      expect(service.fraction()).toBe(1);
    });
  });

  it('scopes every request to the given feed id across the poll loop', () => {
    service.run(undefined, { kind: 'feed', feedId: 42 });
    const first = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(first.request.params.get('feedId')).toBe('42');
    first.flush(report({ status: 'partial', remaining: 1 }));
    // The scope must survive the re-poll, not just the first call.
    const second = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(second.request.params.get('feedId')).toBe('42');
    second.flush(report({ status: 'completed', remaining: 0 }));
    expect(service.running()).toBe(false);
  });

  it('scopes every request to the given tag id across the poll loop', () => {
    service.run(undefined, { kind: 'tag', tagId: 3 });
    const first = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(first.request.params.get('tag')).toBe('3');
    expect(first.request.params.get('feedId')).toBeNull();
    first.flush(report({ status: 'partial', remaining: 1 }));
    const second = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(second.request.params.get('tag')).toBe('3');
    second.flush(report({ status: 'completed', remaining: 0 }));
    expect(service.running()).toBe(false);
  });

  it('backs off on busy then retries', fakeAsync(() => {
    service.run();
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'busy', progress: { done: 0, total: 0 }, remaining: 0 }));
    expect(service.running()).toBe(true);
    tick(1500);
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'completed', remaining: 0 }));
    expect(service.running()).toBe(false);
    expect(service.failure()).toBeNull();
  }));

  // Retrying longer is not the fix: a CLI sweep holds the lock for its whole
  // budget. The user has to be told, or the spinner just stops (#119).
  it('records a busy failure once the retry budget is spent', fakeAsync(() => {
    const done = jest.fn();
    service.run(done);
    const busy = report({ status: 'busy', progress: { done: 0, total: 0 }, remaining: 0 });

    // The first call plus MAX_BUSY_RETRIES more, all answered busy.
    for (let attempt = 0; attempt <= MAX_BUSY_RETRIES; attempt++) {
      ctrl.expectOne('https://api.test/api/refresh').flush(busy);
      tick(1500);
    }

    ctrl.verify(); // the loop gave up rather than polling on
    expect(service.running()).toBe(false);
    expect(service.failure()).toEqual({ kind: 'busy' });
    expect(done).toHaveBeenCalledTimes(1);
  }));

  // An aborted sweep left feeds unfetched and still due. Sharing the
  // `completed` branch made it present as a clean run (#119).
  it('records an aborted sweep rather than reporting it as finished', () => {
    service.run();
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(
        report({ status: 'aborted', progress: { done: 3, total: 10 }, remaining: 7, fetched: 3 }),
      );
    expect(service.running()).toBe(false);
    expect(service.failure()).toEqual({ kind: 'aborted' });
  });

  it('reports a completed sweep as no failure at all', () => {
    service.run();
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'completed', remaining: 0, fetched: 10 }));
    expect(service.failure()).toBeNull();
  });

  it('stops and records the problem on error (e.g. 429)', () => {
    service.run();
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(
        { type: 'rate_limited', title: 't', status: 429 },
        { status: 429, statusText: 'Too Many Requests' },
      );
    expect(service.running()).toBe(false);
    const failure = service.failure();
    expect(failure?.kind).toBe('http');
    expect(failure).toMatchObject({ problem: { status: 429, type: 'rate_limited' } });
  });

  it('clears a previous failure when a new run starts', () => {
    service.run();
    ctrl
      .expectOne('https://api.test/api/refresh')
      .flush(report({ status: 'aborted', remaining: 4 }));
    expect(service.failure()).not.toBeNull();

    service.run();
    expect(service.failure()).toBeNull();
    ctrl.expectOne('https://api.test/api/refresh').flush(report({ status: 'completed' }));
  });
  describe('retrying a failed run', () => {
    const failWithServerError = () =>
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    it('retries the failed run with its scope', () => {
      service.run(undefined, { kind: 'feed', feedId: 7 });
      failWithServerError();
      expect(service.failure()).not.toBeNull();

      service.retry();

      const retried = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
      expect(retried.request.params.get('feedId')).toBe('7');
      retried.flush(report({ status: 'completed', remaining: 0 }));
      expect(service.failure()).toBeNull();
    });

    it("retries with the failed run's onDone", () => {
      const done = jest.fn();
      service.run(done, { kind: 'neverFetched' });
      failWithServerError();
      expect(done).toHaveBeenCalledTimes(1);

      service.retry();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(report({ status: 'completed', remaining: 0 }));

      expect(done).toHaveBeenCalledTimes(2);
    });

    it('does nothing before any run', () => {
      service.retry();

      ctrl.expectNone((request) => request.url === 'https://api.test/api/refresh');
    });

    it('does nothing while a run is in flight', () => {
      service.run();

      service.retry();

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(report({ status: 'completed', remaining: 0 }));
    });

    it('dismisses a failure without a request', () => {
      service.run();
      failWithServerError();

      service.dismissFailure();

      expect(service.failure()).toBeNull();
      ctrl.verify();
    });
  });
});
