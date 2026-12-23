import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { PendingDigestChoices } from './pending-digest-choices';

describe('PendingDigestChoices (#3200)', () => {
  const row = { id: 3, includeInDigest: false };

  function setup() {
    const requests: Subject<void>[] = [];
    const save = jest.fn((_id: number, _includeInDigest: boolean) => {
      const request = new Subject<void>();
      requests.push(request);
      return request;
    });
    const adopt = jest.fn();
    const reload = jest.fn();
    const choices = TestBed.runInInjectionContext(
      () => new PendingDigestChoices({ save, adopt, reload }),
    );
    return { choices, requests, save, adopt, reload };
  }

  afterEach(() => localStorage.clear());

  it('hands back the row itself while nothing is pending for it', () => {
    const { choices } = setup();
    choices.choose(5, true);

    expect(choices.overlay(row)).toBe(row);
  });

  it('shows the pending value over the row until the request fails, then reloads', () => {
    const { choices, requests, adopt, reload } = setup();

    choices.choose(3, true);
    expect(choices.overlay(row)).toEqual({ id: 3, includeInDigest: true });
    expect(reload).not.toHaveBeenCalled();

    requests[0].error(new Error('down'));
    expect(choices.overlay(row)).toBe(row);
    expect(adopt).not.toHaveBeenCalled();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('keeps showing a newer choice when an older request settles, whichever way', () => {
    const { choices, requests, adopt, reload } = setup();
    choices.choose(3, true);
    choices.choose(3, false);

    requests[0].error(new Error('down'));
    choices.choose(3, true);
    requests[1].next();

    expect(choices.overlay(row).includeInDigest).toBe(true);
    expect(adopt.mock.calls).toEqual([[3, false]]);
    expect(reload).not.toHaveBeenCalled();
  });

  it('sends one request for on, off and on again within one round trip', () => {
    const { choices, requests, save } = setup();
    choices.choose(3, true);
    choices.choose(3, false);
    choices.choose(3, true);

    requests[0].next();

    expect(save.mock.calls).toEqual([[3, true]]);
    expect(choices.overlay(row)).toBe(row);
  });

  it.each([
    ['both fail', (first: Subject<void>) => first.error(new Error('down')), []],
    ['only the second fails', (first: Subject<void>) => first.next(), [[3, true]]],
  ])(
    'drops the choice and reloads once when of two quick flips %s',
    (_case, settleFirst, adopted) => {
      const { choices, requests, adopt, reload } = setup();
      choices.choose(3, true);
      choices.choose(3, false);

      settleFirst(requests[0]);
      requests[1].error(new Error('down'));

      expect(adopt.mock.calls).toEqual(adopted);
      expect(choices.overlay(row)).toBe(row);
      expect(reload).toHaveBeenCalledTimes(1);
    },
  );

  it('adopts a success before the choice goes', () => {
    const { choices, requests, adopt, reload } = setup();
    let shownWhileAdopting: boolean | undefined;
    adopt.mockImplementation(() => {
      shownWhileAdopting = choices.overlay(row).includeInDigest;
    });
    choices.choose(3, true);

    requests[0].next();

    expect(adopt).toHaveBeenCalledWith(3, true);
    expect(shownWhileAdopting).toBe(true);
    expect(choices.overlay(row)).toBe(row);
    expect(reload).not.toHaveBeenCalled();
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
    const { choices, requests, save, adopt, reload } = setup();
    choices.choose(3, true);
    choices.choose(3, false);

    TestBed.inject(TokenStore).set('another-account.jwt');
    TestBed.tick();
    expect(choices.overlay(row)).toBe(row);
    choices.choose(3, true);
    settle(requests[0]);

    expect(choices.overlay(row).includeInDigest).toBe(true);
    expect(save.mock.calls).toEqual([
      [3, true],
      [3, true],
    ]);
    expect(adopt).not.toHaveBeenCalled();
    expect(reload).not.toHaveBeenCalled();
  });
});
