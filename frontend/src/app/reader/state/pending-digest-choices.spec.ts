import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { PendingDigestChoices } from './pending-digest-choices';

describe('PendingDigestChoices (#3200)', () => {
  const row = { id: 3, includeInDigest: false };
  const setup = () => TestBed.runInInjectionContext(() => new PendingDigestChoices());

  it('hands back the row itself while nothing is pending for it', () => {
    const choices = setup();
    choices.send({ id: 5, includeInDigest: true }, new Subject<void>(), jest.fn());

    expect(choices.overlay(row)).toBe(row);
  });

  it('shows the pending value over the row until the request fails', () => {
    const choices = setup();
    const request = new Subject<void>();
    const adopt = jest.fn();

    choices.send({ id: 3, includeInDigest: true }, request, adopt);
    expect(choices.overlay(row)).toEqual({ id: 3, includeInDigest: true });

    request.error(new Error('down'));
    expect(choices.overlay(row)).toBe(row);
    expect(adopt).not.toHaveBeenCalled();
  });

  it('keeps a newer choice when an older request settles, even one of the same value', () => {
    const choices = setup();
    const older = new Subject<void>();
    const failing = new Subject<void>();
    choices.send({ id: 3, includeInDigest: true }, older, jest.fn());
    choices.send({ id: 3, includeInDigest: false }, failing, jest.fn());
    choices.send({ id: 3, includeInDigest: true }, new Subject<void>(), jest.fn());

    older.next();
    failing.error(new Error('down'));

    expect(choices.overlay(row).includeInDigest).toBe(true);
  });

  it('adopts a success before the choice goes', () => {
    const choices = setup();
    const request = new Subject<void>();
    let shownWhileAdopting: boolean | undefined;
    choices.send({ id: 3, includeInDigest: true }, request, () => {
      shownWhileAdopting = choices.overlay(row).includeInDigest;
    });

    request.next();

    expect(shownWhileAdopting).toBe(true);
    expect(choices.overlay(row)).toBe(row);
  });
});
