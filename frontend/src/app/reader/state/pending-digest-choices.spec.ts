import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { PendingDigestChoices } from './pending-digest-choices';
import { StaleGatedLoad } from './stale-gated-load';

describe('PendingDigestChoices (#3200)', () => {
  const listed = [
    { id: 3, includeInDigest: false },
    { id: 5, includeInDigest: false },
  ];

  function setup() {
    const requests: Subject<void>[] = [];
    const save = jest.fn((_id: number, _includeInDigest: boolean) => {
      const request = new Subject<void>();
      requests.push(request);
      return request;
    });
    const rows = signal(listed);
    const loads = new StaleGatedLoad();
    const load = jest.fn(() => loads.run(new Subject(), () => undefined));
    const choices = TestBed.runInInjectionContext(
      () => new PendingDigestChoices({ rows, loads, save, load }),
    );
    const confirmed = () => rows().map((row) => row.includeInDigest);
    const shown = () => choices.rows().map((row) => row.includeInDigest);
    return { choices, requests, save, load, rows, confirmed, shown };
  }

  afterEach(() => localStorage.clear());

  it('hands back the row itself while nothing is pending for it', () => {
    const { choices } = setup();
    choices.choose(5, true);

    expect(choices.rows()[0]).toBe(listed[0]);
  });

  it('shows the pending value over the row until the request fails, then loads', () => {
    const { choices, requests, load, confirmed, shown } = setup();

    choices.choose(3, true);
    expect(shown()).toEqual([true, false]);
    expect(load).not.toHaveBeenCalled();

    requests[0].error(new Error('down'));
    expect(shown()).toEqual([false, false]);
    expect(confirmed()).toEqual([false, false]);
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('keeps showing a newer choice when an older request settles, whichever way', () => {
    const { choices, requests, load, rows, shown } = setup();
    rows.set([{ id: 3, includeInDigest: true }]);
    choices.choose(3, true);
    choices.choose(3, false);

    requests[0].error(new Error('down'));
    choices.choose(3, true);
    requests[1].next();

    expect(shown()).toEqual([true]);
    expect(rows()).toEqual([{ id: 3, includeInDigest: false }]);
    expect(load).not.toHaveBeenCalled();
  });

  it('sends one request for on, off and on again within one round trip', () => {
    const { choices, requests, save, confirmed, shown } = setup();
    choices.choose(3, true);
    choices.choose(3, false);
    choices.choose(3, true);

    requests[0].next();

    expect(save.mock.calls).toEqual([[3, true]]);
    expect([confirmed(), shown()]).toEqual([
      [true, false],
      [true, false],
    ]);
  });

  it.each([
    ['both fail', (first: Subject<void>) => first.error(new Error('down')), false],
    ['only the second fails', (first: Subject<void>) => first.next(), true],
  ])(
    'drops the choice and loads once when of two quick flips %s',
    (_case, settleFirst, included) => {
      const { choices, requests, load, confirmed, shown } = setup();
      choices.choose(3, true);
      choices.choose(3, false);

      settleFirst(requests[0]);
      requests[1].error(new Error('down'));

      expect(confirmed()).toEqual([included, false]);
      expect(shown()).toEqual([included, false]);
      expect(load).toHaveBeenCalledTimes(1);
    },
  );

  it('writes a success into the row, and loads nothing when no load is out', () => {
    const { choices, requests, load, confirmed, shown } = setup();
    choices.choose(3, true);

    requests[0].next();

    expect(confirmed()).toEqual([true, false]);
    expect(shown()).toEqual([true, false]);
    expect(load).not.toHaveBeenCalled();
  });

  it('loads again on a success while a load is out, before the choice goes', () => {
    const { choices, requests, load, rows, shown } = setup();
    load();
    choices.choose(3, true);
    let shownWhileLoading: boolean[] = [];
    load.mockImplementation(() => {
      rows.set(listed);
      shownWhileLoading = shown();
    });

    requests[0].next();

    expect(load).toHaveBeenCalledTimes(2);
    expect(shownWhileLoading).toEqual([true, false]);
  });

  it('loads once on a failure while a load is out', () => {
    const { choices, requests, load } = setup();
    load();
    choices.choose(3, true);

    requests[0].error(new Error('down'));

    expect(load).toHaveBeenCalledTimes(2);
  });

  it('sends nothing for a row that is not listed', () => {
    const { choices, save } = setup();

    choices.choose(99, true);

    expect(save).not.toHaveBeenCalled();
  });

  it('holds back no other row while one is on the wire', () => {
    const { choices, save } = setup();

    choices.choose(3, true);
    choices.choose(5, true);

    expect(save.mock.calls).toEqual([
      [3, true],
      [5, true],
    ]);
  });

  it.each([
    ['succeeds', (request: Subject<void>) => request.next()],
    ['fails', (request: Subject<void>) => request.error(new Error('down'))],
  ])('does nothing for the new account when a PATCH of the previous one %s', (_outcome, settle) => {
    const { choices, requests, save, load, confirmed, shown } = setup();
    choices.choose(3, true);
    choices.choose(3, false);

    TestBed.inject(TokenStore).set('another-account.jwt');
    TestBed.tick();
    expect(shown()).toEqual([false, false]);
    choices.choose(3, true);
    settle(requests[0]);

    expect(shown()).toEqual([true, false]);
    expect(save.mock.calls).toEqual([
      [3, true],
      [3, true],
    ]);
    expect(confirmed()).toEqual([false, false]);
    expect(load).not.toHaveBeenCalled();
  });
});
