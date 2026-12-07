import { TestBed } from '@angular/core/testing';
import { Dialog } from '@angular/cdk/dialog';
import { of } from 'rxjs';
import { ConfirmDialogComponent, ConfirmOutcome } from './confirm-dialog.component';
import { ConfirmService } from './confirm.service';

describe('ConfirmService', () => {
  const data = { title: 'Delete?', message: 'Gone for good.', confirmLabel: 'Delete' };

  function serviceClosingWith(result: ConfirmOutcome | undefined): {
    service: ConfirmService;
    open: jest.Mock;
  } {
    const open = jest.fn(() => ({ closed: of(result) }));
    TestBed.configureTestingModule({ providers: [{ provide: Dialog, useValue: { open } }] });
    return { service: TestBed.inject(ConfirmService), open };
  }

  it('opens the confirm dialog as an alert dialog', () => {
    const { service, open } = serviceClosingWith('confirmed');
    service.confirmThen(data, () => undefined);
    expect(open).toHaveBeenCalledWith(ConfirmDialogComponent, {
      data,
      role: 'alertdialog',
      panelClass: 'app-dialog',
    });
  });

  it('runs the action only on confirm', () => {
    const action = jest.fn();
    serviceClosingWith('confirmed').service.confirmThen(data, action);
    expect(action).toHaveBeenCalledTimes(1);
  });

  it.each(['cancelled', undefined] as const)(
    'skips the action when the dialog closes with %s',
    (result) => {
      const action = jest.fn();
      serviceClosingWith(result).service.confirmThen(data, action);
      expect(action).not.toHaveBeenCalled();
    },
  );

  it('ask() maps a dismissed dialog to false', (done) => {
    serviceClosingWith(undefined)
      .service.ask(data)
      .subscribe((confirmed) => {
        expect(confirmed).toBe(false);
        done();
      });
  });

  it.each([
    ['confirmed', true],
    ['confirmedForGood', true],
    ['cancelled', false],
    [undefined, false],
  ] as const)('ask() maps %s to %s', (outcome, expected) => {
    const emitted: boolean[] = [];
    serviceClosingWith(outcome)
      .service.ask(data)
      .subscribe((confirmed) => emitted.push(confirmed));
    expect(emitted).toEqual([expected]);
  });

  it('askOrStopAsking() opens the dialog offering the checkbox', () => {
    const { service, open } = serviceClosingWith('confirmed');
    service.askOrStopAsking(data).subscribe();
    expect(open).toHaveBeenCalledWith(ConfirmDialogComponent, {
      data: { ...data, offerDontAskAgain: true },
      role: 'alertdialog',
      panelClass: 'app-dialog',
    });
  });

  it.each(['confirmed', 'confirmedForGood', 'cancelled'] as const)(
    'askOrStopAsking() passes %s through',
    (outcome) => {
      const emitted: ConfirmOutcome[] = [];
      serviceClosingWith(outcome)
        .service.askOrStopAsking(data)
        .subscribe((value) => emitted.push(value));
      expect(emitted).toEqual([outcome]);
    },
  );

  it('askOrStopAsking() maps a dismissed dialog to cancelled', () => {
    const emitted: ConfirmOutcome[] = [];
    serviceClosingWith(undefined)
      .service.askOrStopAsking(data)
      .subscribe((value) => emitted.push(value));
    expect(emitted).toEqual(['cancelled']);
  });
});
