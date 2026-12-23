import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { Problem } from '../../../core/problem';
import { SubscriptionDto } from '../../../reader/models';
import { SubscriptionRows } from '../../../reader/state/subscription-rows';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { makeSubscription } from '../../../reader/testing/subscription.factory';
import { ALL_FEEDS, MutedTermFeeds } from '../muted-term-feeds';
import {
  MutedTermFeedsDialogComponent,
  MutedTermFeedsDialogData,
} from './muted-term-feeds-dialog.component';

const politicoEu = makeSubscription({
  id: 1,
  title: 'Politico',
  siteUrl: 'https://www.politico.eu',
});
const politicoCom = makeSubscription({
  id: 2,
  title: 'Politico',
  siteUrl: 'https://www.politico.com',
});
const mastodonHome = makeSubscription({
  id: 3,
  title: 'Home',
  social: { network: 'mastodon', accountId: 1, kind: 'home' },
});

const only = (...subscriptionIds: number[]): MutedTermFeeds => ({
  allFeeds: false,
  subscriptionIds,
});

describe('MutedTermFeedsDialogComponent', () => {
  let fixture: ComponentFixture<MutedTermFeedsDialogComponent>;
  const close = jest.fn();
  const ref = { close, disableClose: false };
  const save = jest.fn<Observable<unknown>, [MutedTermFeeds]>();
  const store = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    error: signal<Problem | null>(null),
    loadIfStale: jest.fn(),
    load: jest.fn(),
  };

  const rows = {
    find: (id: number): SubscriptionDto | null =>
      store.subscriptions().find((subscription) => subscription.id === id) ?? null,
  };

  function mount(data: Partial<MutedTermFeedsDialogData> = {}): void {
    TestBed.configureTestingModule({
      imports: [MutedTermFeedsDialogComponent, provideTranslocoTesting()],
      providers: [
        { provide: SubscriptionsStore, useValue: store },
        { provide: SubscriptionRows, useValue: rows },
        { provide: DialogRef, useValue: ref },
        {
          provide: DIALOG_DATA,
          useValue: { term: 'crypto', kind: 'words', feeds: ALL_FEEDS, save, ...data },
        },
      ],
    });
    fixture = TestBed.createComponent(MutedTermFeedsDialogComponent);
    fixture.detectChanges();
  }

  beforeEach(() => {
    close.mockReset();
    ref.disableClose = false;
    save.mockReset().mockReturnValue(of(undefined));
    store.subscriptions.set([politicoEu, politicoCom, mastodonHome]);
    store.resolved.set(true);
    store.error.set(null);
    store.loadIfStale.mockReset();
    store.load.mockReset();
  });

  const host = (): HTMLElement => fixture.nativeElement as HTMLElement;
  const all = <E extends HTMLElement>(selector: string): E[] =>
    Array.from(host().querySelectorAll<E>(selector));
  const text = (selector: string): string[] =>
    all(selector).map((element) => element.textContent!.trim());
  const boxes = (): HTMLInputElement[] => all<HTMLInputElement>('input[type="checkbox"]');
  const checked = (): boolean[] => boxes().map((box) => box.checked);
  const saveButton = (): HTMLButtonElement =>
    host().querySelector<HTMLButtonElement>('[data-testid="muted-term-feeds-save"] button')!;

  function click(element: HTMLElement): void {
    element.click();
    fixture.detectChanges();
  }

  function pickScope(label: 'All feeds' | 'Only these feeds'): void {
    click(
      all('app-segmented-choice button').find((button) => button.textContent?.trim() === label)!,
    );
  }

  function filterBy(needle: string): void {
    const input = host().querySelector<HTMLInputElement>('input[type="search"]')!;
    input.value = needle;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  it('heads the panel with the term, or as the new one', () => {
    mount();
    expect(text('h2')).toEqual(['Feeds for “crypto”']);
    TestBed.resetTestingModule();

    mount({ term: null });
    expect(text('h2')).toEqual(['Feeds for the new term']);
  });

  it('asks for the subscriptions when it opens', () => {
    mount({ feeds: only(1) });

    expect(store.loadIfStale).toHaveBeenCalledTimes(1);
    expect(store.load).not.toHaveBeenCalled();
  });

  it('loads afresh when a chosen feed is missing from the rows', () => {
    mount({ feeds: only(1, 99) });

    expect(store.load).toHaveBeenCalledTimes(1);
    expect(store.loadIfStale).not.toHaveBeenCalled();
  });

  it('keeps the picks, and the missing feed, until the load brings it', () => {
    store.subscriptions.set([politicoEu, politicoCom]);
    store.load.mockImplementation(() => store.resolved.set(false));
    mount({ feeds: only(1, 3) });
    expect(saveButton().disabled).toBe(true);

    store.subscriptions.set([politicoEu, politicoCom, mastodonHome]);
    store.resolved.set(true);
    fixture.detectChanges();
    click(saveButton());

    expect(save).toHaveBeenCalledWith(only(1, 3));
  });

  it('keeps the picks while the subscriptions are unresolved', () => {
    mount({ feeds: only(2) });
    click(boxes()[1]);
    const before = checked();

    store.resolved.set(false);
    fixture.detectChanges();
    store.resolved.set(true);
    fixture.detectChanges();

    expect(checked()).toEqual(before);
    expect(before).toEqual([false, true, true]);
  });

  it('keeps the picks through a load error, a retry and the rows', () => {
    store.load.mockImplementation(() => {
      store.error.set(null);
      store.resolved.set(false);
    });
    mount({ feeds: only(1) });
    click(boxes()[0]);
    store.error.set({ type: 'about:blank', title: 'Could not reach the server', status: 0 });
    fixture.detectChanges();

    click(host().querySelector<HTMLButtonElement>('app-error-banner .action')!);
    expect(host().querySelector('app-pending-dots')).not.toBeNull();
    store.subscriptions.set([{ ...politicoEu }, { ...politicoCom }, { ...mastodonHome }]);
    store.resolved.set(true);
    fixture.detectChanges();

    expect(checked()).toEqual([true, true, false]);
  });

  it('opens on All feeds without a list', () => {
    mount();

    expect(host().querySelector('app-checklist')).toBeNull();
    expect(saveButton().disabled).toBe(false);
    click(saveButton());

    expect(save).toHaveBeenCalledWith(ALL_FEEDS);
    expect(close).toHaveBeenCalledTimes(1);
  });

  it('needs a feed under Only these feeds', () => {
    mount();
    pickScope('Only these feeds');
    expect(saveButton().disabled).toBe(true);

    click(boxes()[1]);
    expect(saveButton().disabled).toBe(false);
    click(saveButton());

    expect(save).toHaveBeenCalledWith(only(1));
  });

  it('keeps the picks while switching to All feeds and back', () => {
    mount({ feeds: only(2) });
    click(boxes()[0]);
    const before = checked();

    pickScope('All feeds');
    pickScope('Only these feeds');

    expect(checked()).toEqual(before);
    expect(before).toEqual([true, false, true]);
  });

  it('keeps the picks when the subscriptions reload', () => {
    mount({ feeds: only(2) });
    click(boxes()[1]);

    store.subscriptions.set([{ ...politicoEu }, { ...politicoCom }, { ...mastodonHome }]);
    fixture.detectChanges();

    expect(checked()).toEqual([false, true, true]);
  });

  it('finds a feed by its host and by its network', () => {
    mount({ feeds: only() });

    filterBy('politico.eu');
    expect(text('.opt .detail')).toEqual(['politico.eu']);

    filterBy('mastodon');
    expect(text('.opt .name')).toEqual(['Home']);

    filterBy('nothing like it');
    expect(boxes()).toHaveLength(0);
    expect(host().textContent).toContain('No feed matches.');
  });

  it('opens a term with no feed left on Only these feeds, nothing checked', () => {
    mount({ feeds: only() });

    expect(checked()).toEqual([false, false, false]);
    expect(saveButton().disabled).toBe(true);
    expect(host().textContent).not.toContain('No feed matches.');
  });

  it('keeps a chosen feed that is not offered, as a chip', () => {
    mount({ kind: 'account', feeds: only(1) });

    expect(text('.chip-name')).toEqual(['Politico']);
    expect(boxes()).toHaveLength(1);
    click(saveButton());

    expect(save).toHaveBeenCalledWith(only(1));
  });

  it('forgets a feed that is no longer subscribed', () => {
    store.subscriptions.set([politicoEu]);
    mount({ feeds: only(1, 99) });

    expect(text('.chip-name')).toEqual(['Politico']);
    click(saveButton());

    expect(save).toHaveBeenCalledWith(only(1));
  });

  it('says why an Account list is empty', () => {
    store.subscriptions.set([politicoEu]);
    mount({ kind: 'account', feeds: only() });

    expect(host().textContent).toContain(
      'You follow no social feeds, and an account can only appear in those.',
    );
    expect(host().querySelector('app-checklist')).toBeNull();
  });

  it('says why a Words list is empty for someone who follows no feed', () => {
    store.subscriptions.set([]);
    mount({ kind: 'words', feeds: only() });

    expect(text('.note')).toEqual(['No feeds yet — add one from the reader.']);
    expect(host().querySelector('app-checklist')).toBeNull();
  });

  it('still shows the chips when no social feed is left to offer', () => {
    store.subscriptions.set([politicoEu]);
    mount({ kind: 'account', feeds: only(1) });

    expect(host().textContent).toContain('You follow no social feeds');
    expect(text('.chip-name')).toEqual(['Politico']);
    expect(host().textContent).not.toContain('No feed matches.');
  });

  it('stays open with the message when saving fails', () => {
    save.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 422,
            error: { type: 'validation_error', title: 'Invalid', detail: 'Choose a feed.' },
          }),
      ),
    );
    mount({ feeds: only(1) });

    click(saveButton());

    expect(text('app-error-banner .text')).toEqual(['Choose a feed.']);
    expect(host().querySelector('.body app-error-banner')).toBeNull();
    expect(close).not.toHaveBeenCalled();
    expect(saveButton().disabled).toBe(false);
  });

  const refused = (status: number, type = 'muted_term_unknown_feed'): Observable<never> =>
    throwError(
      () =>
        new HttpErrorResponse({
          status,
          error: { type, title: 'Invalid', detail: 'No such feed.' },
        }),
    );

  const UNKNOWN_FEED =
    'One of these feeds is no longer in your list. Check your choice and try again.';

  it('drops a dead feed after that refusal and saves the rest', () => {
    store.load.mockImplementation(() => store.resolved.set(false));
    save.mockReturnValueOnce(refused(422));
    mount({ feeds: only(1, 2) });

    click(saveButton());
    expect(store.load).toHaveBeenCalledTimes(1);
    expect(text('app-error-banner .text')).toEqual([UNKNOWN_FEED]);

    store.subscriptions.set([politicoEu, mastodonHome]);
    store.resolved.set(true);
    fixture.detectChanges();

    expect(text('app-error-banner .text')).toEqual([UNKNOWN_FEED]);
    expect(text('.chip-name')).toEqual(['Politico']);
    click(saveButton());
    expect(save).toHaveBeenLastCalledWith(only(1));
  });

  it.each([
    [500, 'about:blank'],
    [422, 'validation_error'],
  ])('does not reload for another refusal (%s %s)', (status, type) => {
    save.mockReturnValue(refused(status, type));
    mount({ feeds: only(1) });

    click(saveButton());

    expect(store.load).not.toHaveBeenCalled();
  });

  it('sends one request for a double click', () => {
    const answer = new Subject<void>();
    save.mockReturnValue(answer);
    mount({ feeds: only(1) });

    saveButton().click();
    saveButton().click();

    expect(save).toHaveBeenCalledTimes(1);
    expect(close).not.toHaveBeenCalled();
    answer.complete();
    expect(close).toHaveBeenCalledTimes(1);
  });

  it('cannot be closed while it saves, and can again once the save failed', () => {
    const answer = new Subject<void>();
    save.mockReturnValue(answer);
    mount({ feeds: only(1) });
    const cancelButton = (): HTMLButtonElement =>
      host().querySelector<HTMLButtonElement>('[data-testid="muted-term-feeds-cancel"] button')!;

    click(saveButton());

    expect(ref.disableClose).toBe(true);
    expect(cancelButton().disabled).toBe(true);

    answer.error(new HttpErrorResponse({ status: 500 }));
    fixture.detectChanges();

    expect(ref.disableClose).toBe(false);
    expect(cancelButton().disabled).toBe(false);
  });

  it('sends nothing on Cancel', () => {
    mount({ feeds: only(1) });

    click(
      host().querySelector<HTMLButtonElement>('[data-testid="muted-term-feeds-cancel"] button')!,
    );

    expect(save).not.toHaveBeenCalled();
    expect(close).toHaveBeenCalledTimes(1);
  });

  it('says when the feeds cannot be loaded', () => {
    store.error.set({ type: 'about:blank', title: 'Could not reach the server', status: 0 });
    mount({ feeds: only(1) });

    expect(text('app-error-banner .text')).toEqual(['Could not reach the server']);
    expect(host().querySelector('app-checklist')).toBeNull();
    expect(saveButton().disabled).toBe(true);

    click(host().querySelector<HTMLButtonElement>('app-error-banner .action')!);
    expect(store.load).toHaveBeenCalledTimes(1);

    pickScope('All feeds');
    expect(saveButton().disabled).toBe(false);
  });

  it('waits for the feeds', () => {
    store.resolved.set(false);
    mount({ feeds: only(1) });

    expect(host().querySelector('app-pending-dots')).not.toBeNull();
    expect(host().querySelector('app-checklist')).toBeNull();
    expect(saveButton().disabled).toBe(true);
  });
});
