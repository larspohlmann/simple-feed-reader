import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { RuleDto } from '../rules-api';
import { RuleDialogComponent } from './rule-dialog.component';

const RULE: RuleDto = {
  id: 1,
  kind: 'words',
  term: 'crypto',
  action: { type: 'mute' },
  matchCount: 3,
  matching: false,
  allFeeds: true,
  subscriptionIds: [],
};

describe('RuleDialogComponent', () => {
  const ref = { close: jest.fn() };

  function open(rule: RuleDto | null): HTMLElement {
    ref.close.mockReset();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: DIALOG_DATA, useValue: { rule } },
        { provide: DialogRef, useValue: ref },
      ],
    });
    const fixture = TestBed.createComponent(RuleDialogComponent);
    fixture.detectChanges();
    return fixture.nativeElement;
  }

  it.each<[string, RuleDto | null]>([
    ['New rule', null],
    ['Edit rule', RULE],
  ])('is headed "%s"', (heading, rule) => {
    expect(open(rule).querySelector('h2')?.textContent).toBe(heading);
  });

  it('closes without a result on Cancel', () => {
    open(RULE)
      .querySelector<HTMLButtonElement>('[data-testid="rule-dialog-cancel"] button')!
      .click();

    expect(ref.close).toHaveBeenCalledWith();
  });
});
