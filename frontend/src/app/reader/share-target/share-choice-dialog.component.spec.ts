import { TestBed } from '@angular/core/testing';
import { Dialog } from '@angular/cdk/dialog';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ShareChoiceDialogComponent, ShareChoiceDialogData } from './share-choice-dialog.component';
import { ShareChoice } from '../shell/share-request.service';

const PAGE_URL = 'https://a.example/p';

describe('ShareChoiceDialogComponent', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
  });

  afterEach(() => TestBed.inject(Dialog).closeAll());

  async function mount() {
    const closed = jest.fn();
    const ref = TestBed.inject(Dialog).open<ShareChoice, ShareChoiceDialogData>(
      ShareChoiceDialogComponent,
      { data: { url: PAGE_URL } },
    );
    ref.closed.subscribe(closed);
    TestBed.tick();
    await new Promise((resolve) => setTimeout(resolve));
    TestBed.tick();
    const panel = document.querySelector<HTMLElement>('app-share-choice-dialog')!;
    return {
      closed,
      panel,
      press: (label: string) =>
        [...panel.querySelectorAll<HTMLButtonElement>('button')]
          .find((button) => button.textContent?.trim() === label)!
          .click(),
    };
  }

  it('shows the shared address under its heading', async () => {
    const { panel } = await mount();

    expect(panel.querySelector('h2')?.textContent?.trim()).toBe('Send to reader');
    expect(panel.querySelector('.address')?.textContent?.trim()).toBe(PAGE_URL);
    expect(panel.querySelector('.address')?.getAttribute('title')).toBe(PAGE_URL);
  });

  it.each<[string, ShareChoice]>([
    ['Read the page', 'open'],
    ['Find its feeds', 'subscribe'],
  ])('"%s" closes with %s', async (label, choice) => {
    const { closed, press } = await mount();

    press(label);

    expect(closed).toHaveBeenCalledWith(choice);
  });

  it('closes without a choice on cancel', async () => {
    const { closed, press } = await mount();

    press('Cancel');

    expect(closed).toHaveBeenCalledWith(undefined);
  });
});
