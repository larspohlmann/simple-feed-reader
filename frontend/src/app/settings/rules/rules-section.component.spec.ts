import { Dialog } from '@angular/cdk/dialog';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Subject } from 'rxjs';
import { aLabelTally } from '../../../testing/label-testing';
import { aRule, onlyFeeds } from '../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';
import { API_BASE_URL } from '../../core/api';
import { LanguageService } from '../../core/i18n/language.service';
import { Problem } from '../../core/problem';
import { LabelTally } from '../../reader/labels/labels.models';
import { LabelsStore } from '../../reader/labels/labels.store';
import { SubscriptionDto } from '../../reader/models';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { makeSubscription } from '../../reader/testing/subscription.factory';
import { RuleDialogComponent, RuleDialogResult } from './rule-dialog/rule-dialog.component';
import { RuleDto } from './rules-api';
import { MATCHING_POLL_MS, RulesSectionComponent } from './rules-section.component';

const URL = '/api/me/rules';

const FEEDS = ['Heise', 'Golem', 'Verge', 'Wired', 'Zeit'].map((title, index) =>
  makeSubscription({ id: index + 1, title }),
);

const ENERGY = aLabelTally({
  id: 2,
  name: 'Energy',
  icon: 'flag',
  color: '#c08a3e',
  articleCount: 23,
});

function aLabelRule(over: Partial<RuleDto> = {}): RuleDto {
  return aRule({
    id: 2,
    term: 'climate*',
    action: { type: 'label', labelId: ENERGY.id },
    matchCount: 23,
    ...over,
  });
}

describe('RulesSectionComponent', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<RulesSectionComponent>;
  let dialogClosed: Subject<RuleDialogResult | undefined>;
  const entries = { reload: jest.fn() };
  const readingCounts = { reloadWithLabels: jest.fn() };
  const badge = stubTrendingCount();
  const labels = {
    labels: signal<LabelTally[]>([]),
    reload: jest.fn(),
    reloadIfStale: jest.fn(),
  };
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    error: signal<Problem | null>(null),
    loadIfStale: jest.fn(),
    load: jest.fn(),
  };
  const dialog = { open: jest.fn() };

  function create(): void {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: '' },
        { provide: EntriesStore, useValue: entries },
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: LabelsStore, useValue: labels },
        { provide: SubscriptionsStore, useValue: subscriptions },
        { provide: Dialog, useValue: dialog },
        provideTrendingCountStub(badge),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(RulesSectionComponent);
    fixture.detectChanges();
  }

  function mount(rules: RuleDto[]): void {
    create();
    http.expectOne(URL).flush({ rules });
    fixture.detectChanges();
  }

  const root = (): HTMLElement => fixture.nativeElement;
  const find = <T extends HTMLElement>(testId: string, within = root()): T | null =>
    within.querySelector<T>(`[data-testid="${testId}"]`);
  const rows = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-row"]'));
  const terms = (): string[] => rows().map((row) => textOf(row.querySelector('.row-title')));

  function textWithout(element: Element | null, selector: string): string {
    const clone = element?.cloneNode(true) as HTMLElement | undefined;
    clone?.querySelectorAll(selector).forEach((part) => part.remove());
    return (clone?.textContent ?? '').replace(/\s+/g, ' ').replace(/\s+,/g, ',').trim();
  }
  const textOf = (element: Element | null): string => textWithout(element, '.sr-only');
  const spokenText = (element: Element | null): string =>
    textWithout(element, '[aria-hidden="true"]');
  const lineOf = (row: HTMLElement): string => textOf(row.querySelector('.row-desc'));

  const chip = (testId: string): HTMLButtonElement => find<HTMLButtonElement>(testId)!;
  function pick(testId: string): void {
    chip(testId).click();
    fixture.detectChanges();
  }

  const editButton = (row: HTMLElement): HTMLButtonElement =>
    row.querySelector<HTMLButtonElement>('[data-testid="rule-edit"] button')!;

  function openNewRule(): void {
    root().querySelector<HTMLButtonElement>('[data-testid="rule-new"] button')!.click();
  }

  function closeDialog(result?: RuleDialogResult): void {
    dialogClosed.next(result);
    dialogClosed.complete();
    fixture.detectChanges();
  }

  const reloads = (): jest.Mock[] => [
    entries.reload,
    readingCounts.reloadWithLabels,
    badge.load as jest.Mock,
  ];

  beforeEach(() => {
    jest.clearAllMocks();
    dialogClosed = new Subject();
    dialog.open.mockReturnValue({ closed: dialogClosed });
    subscriptions.subscriptions.set(FEEDS);
    subscriptions.resolved.set(true);
    subscriptions.error.set(null);
    labels.labels.set([ENERGY]);
  });

  afterEach(() => {
    localStorage.clear();
    http.verify();
    jest.useRealTimers();
  });

  it('lists the rules of every kind and action together', () => {
    mount([
      aRule(),
      aLabelRule(),
      aRule({
        id: 3,
        kind: 'account',
        term: 'name@mastodon.social',
        ...onlyFeeds(1),
        matchCount: 8,
      }),
      aRule({ id: 4, kind: 'title', term: 'Weekly roundup', ...onlyFeeds(1, 2), matchCount: 54 }),
      aRule({ id: 5, kind: 'category', term: 'Sponsored', matchCount: 0 }),
    ]);

    expect(rows().map((row) => [textOf(row.querySelector('.row-title')), lineOf(row)])).toEqual([
      ['climate*', 'Words · All feeds · 23 labelled'],
      ['crypto', 'Words · All feeds · 3 hidden'],
      ['name@mastodon.social', 'Account · Heise · 8 hidden'],
      ['Sponsored', 'Category · All feeds · 0 hidden'],
      ['Weekly roundup', 'Title · Golem, Heise · 54 hidden'],
    ]);
  });

  it('says so when there are no rules, with no bar and no link to muted posts', () => {
    mount([]);

    expect(textOf(find('rules-empty'))).toBe('No rules yet.');
    expect(find('rules-bar')).toBeNull();
    expect(find('rules-show-all')).toBeNull();
  });

  it.each<[string, RuleDto, string]>([
    ['mute', aLabelRule(), 'No mute rules yet.'],
    ['label', aRule(), 'No label rules yet.'],
  ])('says which rules are missing under the %s filter', (filter, rule, text) => {
    mount([rule, { ...rule, id: 9, term: 'other' }]);
    pick(`rules-filter-${filter}`);

    expect(textOf(find('rules-empty'))).toBe(text);
  });

  it('shows the error and no empty line when the rules cannot be loaded', () => {
    create();
    http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner')).not.toBeNull();
    expect(find('rules-empty')).toBeNull();
  });

  it('explains each action, and what happens to a post that matches both', () => {
    mount([]);
    const texts = [...root().querySelectorAll('dl dt, dl dd')].map(textOf);

    expect(texts).toEqual([
      'Mute',
      'Hides the post from every list. Favorites, kept, liked and shared posts stay, and so does a post you labelled yourself.',
      'Add label',
      'Puts the label on the post. It is still cleaned up like any other post. To hold on to one, keep it or make it a favorite.',
      'When a post matches both',
      'It is hidden.',
    ]);
  });

  describe('the result pill', () => {
    const pill = (row: HTMLElement): HTMLElement | null => find('rule-result', row);

    it('says Mute, or the label with its glyph and colour', () => {
      mount([aRule(), aLabelRule()]);
      const [label, mute] = rows().map((row) => pill(row)!);

      expect(textOf(label.querySelector('.pill-label'))).toBe('Energy');
      expect(textOf(label.querySelector('app-label-glyph'))).toBe('flag');
      expect(label.querySelector('app-tag-glyph')).not.toBeNull();
      expect(textOf(mute.querySelector('.pill-label'))).toBe('Mute');
      expect(textOf(mute.querySelector('app-icon'))).toBe('visibility_off');
    });

    it('stays away until the label is known', () => {
      labels.labels.set([]);
      mount([aLabelRule()]);
      expect(pill(rows()[0])).toBeNull();
      expect(lineOf(rows()[0])).toBe('Words · All feeds · 23 labelled');

      labels.labels.set([ENERGY]);
      fixture.detectChanges();

      expect(textOf(pill(rows()[0])!.querySelector('.pill-label'))).toBe('Energy');
    });

    it('asks for the labels when the page opens', () => {
      mount([]);

      expect(labels.reloadIfStale).toHaveBeenCalledTimes(1);
      expect(labels.reload).not.toHaveBeenCalled();
    });
  });

  describe('the count', () => {
    const link = (row: HTMLElement): HTMLAnchorElement | null => find('rule-count', row);

    it("opens the posts a mute rule hides, and a label rule's folder", () => {
      mount([aRule({ id: 4 }), aLabelRule()]);

      expect(rows().map((row) => [textOf(link(row)), link(row)?.getAttribute('href')])).toEqual([
        ['23 labelled', '/?view=labeled&label=2'],
        ['3 hidden', '/settings/rules/muted/4'],
      ]);
    });

    it('is no link while the rule still matches, nor at zero', () => {
      mount([
        aRule({ id: 1, term: 'a', matching: true }),
        aRule({ id: 2, term: 'b', matchCount: 0 }),
        aLabelRule({ id: 3, term: 'c', matchCount: 0 }),
      ]);

      expect(rows().map((row) => row.querySelector('a'))).toEqual([null, null, null]);
      expect(rows().map(lineOf)).toEqual([
        'Words · All feeds · Matching',
        'Words · All feeds · 0 hidden',
        'Words · All feeds · 0 labelled',
      ]);
    });

    it('shows the moving dots only on a rule that is matching', () => {
      mount([aRule({ id: 1, term: 'a', matching: true }), aRule({ id: 2, term: 'b' })]);

      expect(rows().map((row) => row.querySelector('app-pending-dots') !== null)).toEqual([
        true,
        false,
      ]);
      fixture.destroy();
    });
  });

  describe('the link to every muted post', () => {
    it('stands under the list while there is a mute rule, whatever the filter shows', () => {
      mount([aRule(), aLabelRule()]);
      pick('rules-filter-label');
      const link = find('rules-show-all');

      expect(textOf(link)).toBe('Show all muted posts');
      expect(link?.getAttribute('href')).toBe('/settings/rules/muted');
    });

    it('is gone when every rule labels', () => {
      mount([aLabelRule()]);

      expect(find('rules-show-all')).toBeNull();
    });
  });

  describe('filtering', () => {
    const pressed = (): string[] =>
      ['all', 'mute', 'label'].filter(
        (filter) => chip(`rules-filter-${filter}`).getAttribute('aria-pressed') === 'true',
      );

    it('numbers each filter and starts with all rules', () => {
      mount([aRule(), aRule({ id: 3, term: 'ai' }), aLabelRule()]);

      expect(
        ['all', 'mute', 'label'].map((filter) => textOf(chip(`rules-filter-${filter}`))),
      ).toEqual(['All 3', 'Mute 2', 'Label 1']);
      expect(pressed()).toEqual(['all']);
    });

    it('narrows the list to one action', () => {
      mount([aRule(), aLabelRule()]);

      pick('rules-filter-label');
      expect(terms()).toEqual(['climate*']);
      expect(pressed()).toEqual(['label']);

      pick('rules-filter-mute');
      expect(terms()).toEqual(['crypto']);

      pick('rules-filter-all');
      expect(terms()).toEqual(['climate*', 'crypto']);
    });

    it('names both groups of the bar', () => {
      mount([aRule(), aLabelRule()]);

      expect(find('rules-filter')?.getAttribute('role')).toBe('group');
      expect(find('rules-filter')?.getAttribute('aria-label')).toBe('Filter rules');
      expect(find('rules-sort')?.getAttribute('role')).toBe('group');
      const labelledBy = find('rules-sort')?.getAttribute('aria-labelledby');
      expect(textOf(root().querySelector(`[id="${labelledBy}"]`))).toBe('Sort');
    });

    it('lists the last rule even when the filter left without its bar would hide it', () => {
      mount([aRule(), aLabelRule()]);
      pick('rules-filter-label');
      editButton(rows()[0]).click();
      closeDialog({ type: 'removed', ruleId: 2 });

      expect(find('rules-bar')).toBeNull();
      expect(terms()).toEqual(['crypto']);
    });
  });

  describe('sorting', () => {
    const counts = (): string[] =>
      rows().map((row) => /\d+ hidden/.exec(row.textContent ?? '')?.[0] ?? '');

    it('opens sorted by name, A to Z', () => {
      mount([
        aRule({ id: 1, term: 'crypto' }),
        aRule({ id: 2, term: 'Ai' }),
        aRule({ id: 3, term: 'bitcoin' }),
      ]);

      expect(terms()).toEqual(['Ai', 'bitcoin', 'crypto']);
      expect(chip('rules-sort-name').getAttribute('aria-pressed')).toBe('true');
      expect(chip('rules-sort-matches').getAttribute('aria-pressed')).toBe('false');
      expect(textOf(chip('rules-sort-name'))).toBe('Name A–Z');
      expect(spokenText(chip('rules-sort-name'))).toBe('Name, A to Z');
      expect(chip('rules-sort-matches').textContent?.trim()).toBe('Matches');
    });

    it('sorts by matches, most first', () => {
      mount([
        aRule({ id: 1, term: 'a', matchCount: 3 }),
        aRule({ id: 2, term: 'b', matchCount: 9 }),
        aRule({ id: 3, term: 'c', matchCount: 5 }),
      ]);
      pick('rules-sort-matches');

      expect(counts()).toEqual(['9 hidden', '5 hidden', '3 hidden']);
      expect(chip('rules-sort-matches').getAttribute('aria-pressed')).toBe('true');
      expect(chip('rules-sort-name').getAttribute('aria-pressed')).toBe('false');
    });

    it('reverses the names on a second tap, and says so', () => {
      mount([aRule({ id: 1, term: 'a' }), aRule({ id: 2, term: 'b' })]);
      pick('rules-sort-name');

      expect(terms()).toEqual(['b', 'a']);
      expect(chip('rules-sort-name').getAttribute('aria-pressed')).toBe('true');
      expect(textOf(chip('rules-sort-name'))).toBe('Name Z–A');
      expect(spokenText(chip('rules-sort-name'))).toBe('Name, Z to A');
    });

    it('reverses the matches on a second tap, and says so', () => {
      mount([
        aRule({ id: 1, term: 'a', matchCount: 9 }),
        aRule({ id: 2, term: 'b', matchCount: 3 }),
      ]);
      pick('rules-sort-matches');
      expect(textOf(chip('rules-sort-matches'))).toBe('Matches ↓');
      expect(spokenText(chip('rules-sort-matches'))).toBe('Matches, most first');
      pick('rules-sort-matches');

      expect(terms()).toEqual(['b', 'a']);
      expect(textOf(chip('rules-sort-matches'))).toBe('Matches ↑');
      expect(spokenText(chip('rules-sort-matches'))).toBe('Matches, fewest first');
    });

    it('keeps the sort when the filter changes', () => {
      mount([
        aRule({ id: 1, term: 'a', matchCount: 3 }),
        aRule({ id: 3, term: 'b', matchCount: 9 }),
        aLabelRule({ id: 2, term: 'c' }),
      ]);
      pick('rules-sort-matches');
      pick('rules-filter-mute');

      expect(terms()).toEqual(['b', 'a']);
    });

    it('shows no bar for a single rule', () => {
      mount([aRule()]);

      expect(find('rules-bar')).toBeNull();
    });

    it('orders names by the active language', () => {
      mount([aRule({ id: 1, term: 'Ñu' }), aRule({ id: 2, term: 'Nz' })]);
      expect(terms()).toEqual(['Ñu', 'Nz']);
      TestBed.inject(LanguageService).set('es');
      fixture.detectChanges();

      expect(terms()).toEqual(['Nz', 'Ñu']);
    });
  });

  describe('the dialog', () => {
    it('opens empty for a new rule', () => {
      mount([]);
      openNewRule();

      expect(dialog.open).toHaveBeenCalledWith(RuleDialogComponent, {
        panelClass: 'app-dialog',
        data: { rule: null },
      });
    });

    it("opens with the row's rule from Edit", () => {
      const rule = aLabelRule();
      mount([aRule(), rule]);
      editButton(rows()[0]).click();

      expect(dialog.open).toHaveBeenCalledWith(RuleDialogComponent, {
        panelClass: 'app-dialog',
        data: { rule },
      });
    });

    it('says which rule each Edit button edits', () => {
      mount([aRule(), aLabelRule()]);
      const described = rows().map((row) =>
        editButton(row)
          .getAttribute('aria-describedby')!
          .split(' ')
          .map((id) => spokenText(root().querySelector(`[id="${id}"]`))),
      );

      expect(rows().map((row) => editButton(row).getAttribute('aria-label'))).toEqual([
        'Edit rule “climate*”',
        'Edit rule “crypto”',
      ]);
      expect(rows().map((row) => textOf(editButton(row)))).toEqual(['Edit', 'Edit']);
      expect(described).toEqual([
        ['Words All feeds 23 labelled', 'Energy'],
        ['Words All feeds 3 hidden', 'Mute'],
      ]);
    });

    it('describes an Edit button by the pill only once the label is known', () => {
      labels.labels.set([]);
      mount([aLabelRule()]);
      const describedBy = (): string | null =>
        editButton(rows()[0]).getAttribute('aria-describedby');
      expect(describedBy()).toBe('rule-line-2');

      labels.labels.set([ENERGY]);
      fixture.detectChanges();

      expect(describedBy()).toBe('rule-line-2 rule-result-2');
    });

    it('lists a rule it added and reloads what the rule changes', () => {
      mount([aRule()]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aLabelRule() });

      expect(terms()).toEqual(['climate*', 'crypto']);
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('replaces a rule it changed and reloads what the rule changes', () => {
      mount([aRule()]);
      editButton(rows()[0]).click();
      closeDialog({ type: 'saved', rule: aRule({ term: 'bitcoin', matchCount: 9 }) });

      expect(terms()).toEqual(['bitcoin']);
      expect(lineOf(rows()[0])).toBe('Words · All feeds · 9 hidden');
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('leaves the focus on the Edit button of a rule its new name moved', () => {
      mount([
        aRule({ id: 1, term: 'a' }),
        aRule({ id: 2, term: 'b' }),
        aRule({ id: 3, term: 'c' }),
      ]);
      const edit = editButton(rows()[0]);
      edit.focus();
      edit.click();
      closeDialog({ type: 'saved', rule: aRule({ id: 1, term: 'z' }) });

      expect(terms()).toEqual(['b', 'c', 'z']);
      expect(document.activeElement).toBe(editButton(rows()[2]));
    });

    it('moves the focus to New rule once the row of its button is gone', () => {
      mount([aRule(), aLabelRule()]);
      const edit = editButton(rows()[0]);
      edit.focus();
      edit.click();
      closeDialog({ type: 'removed', ruleId: 2 });

      expect(document.activeElement).toBe(find('rule-new')!.querySelector('button'));
    });

    it('drops a rule it removed and reloads what the rule changed', () => {
      mount([aRule(), aLabelRule()]);
      editButton(rows()[0]).click();
      closeDialog({ type: 'removed', ruleId: 2 });

      expect(terms()).toEqual(['crypto']);
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('leaves everything alone when it closes without a change', () => {
      mount([aRule()]);
      editButton(rows()[0]).click();
      closeDialog();

      expect(terms()).toEqual(['crypto']);
      reloads().forEach((reload) => expect(reload).not.toHaveBeenCalled());
    });
  });

  describe('the poll while a rule matches', () => {
    beforeEach(() => jest.useFakeTimers());

    it('re-lists every 5 s while a rule matches and stops when none does', () => {
      mount([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule({ matching: true })] });
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule({ matchCount: 9 })] });
      fixture.detectChanges();

      expect(lineOf(rows()[0])).toBe('Words · All feeds · 9 hidden');
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });

    it('keeps the filter and the sort', () => {
      mount([
        aLabelRule({ id: 1, term: 'a', matching: true }),
        aLabelRule({ id: 2, term: 'b', matchCount: 4 }),
        aRule({ id: 3 }),
      ]);
      pick('rules-filter-label');
      pick('rules-sort-matches');
      expect(terms()).toEqual(['b', 'a']);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({
        rules: [
          aLabelRule({ id: 1, term: 'a', matchCount: 8 }),
          aLabelRule({ id: 2, term: 'b', matchCount: 4 }),
          aRule({ id: 3 }),
        ],
      });
      fixture.detectChanges();

      expect(terms()).toEqual(['a', 'b']);
    });

    it('reloads the lists, counts and labels once matching has ended', () => {
      mount([aLabelRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aLabelRule({ matching: true })] });
      reloads().forEach((reload) => expect(reload).not.toHaveBeenCalled());
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aLabelRule()] });

      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('goes on after a failed poll', () => {
      mount([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
      fixture.detectChanges();
      expect(root().querySelector('app-error-banner')).not.toBeNull();
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule()] });
      fixture.detectChanges();

      expect(root().querySelector('app-error-banner')).toBeNull();
    });

    it('starts for a rule the dialog saved', () => {
      mount([]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ matching: true }) });
      jest.advanceTimersByTime(MATCHING_POLL_MS);

      http.expectOne(URL).flush({ rules: [aRule()] });
    });

    it.each<[string, RuleDialogResult, string[]]>([
      ['saved', { type: 'saved', rule: aRule({ id: 5, term: 'new' }) }, ['a', 'b', 'new']],
      ['removed', { type: 'removed', ruleId: 7 }, ['a']],
    ])('lets a %s rule win over a poll still in flight', (_change, result, listed) => {
      mount([aRule({ term: 'a', matching: true }), aRule({ id: 7, term: 'b' })]);
      openNewRule();
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      const poll = http.expectOne(URL);
      closeDialog(result);

      expect(poll.cancelled).toBe(true);
      expect(terms()).toEqual(listed);
      fixture.destroy();
    });

    it('never starts for a page left before the first list arrived', () => {
      create();
      const firstLoad = http.expectOne(URL);
      fixture.destroy();

      expect(firstLoad.cancelled).toBe(true);
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });

    it('stops once the page is left', () => {
      mount([aRule({ matching: true })]);
      fixture.destroy();
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);

      http.expectNone(URL);
      expect(jest.getTimerCount()).toBe(0);
    });
  });

  describe('a change the held list cannot be trusted with', () => {
    beforeEach(() => jest.useFakeTimers());

    const saved: RuleDialogResult = { type: 'saved', rule: aRule({ id: 5, term: 'new' }) };
    const everyRule = [aRule({ id: 1, term: 'old' }), aRule({ id: 5, term: 'new' })];
    const banner = (): Element | null => root().querySelector('app-error-banner');

    function fail(): void {
      http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
      fixture.detectChanges();
    }

    function changeThroughDialog(result: RuleDialogResult): void {
      openNewRule();
      closeDialog(result);
    }

    it('drops the first load under way and lists again', () => {
      create();
      const firstLoad = http.expectOne(URL);
      changeThroughDialog(saved);

      expect(firstLoad.cancelled).toBe(true);
      expect(terms()).toEqual(['new']);
      http.expectOne(URL).flush({ rules: everyRule });
      fixture.detectChanges();

      expect(terms()).toEqual(['new', 'old']);
    });

    it('still ends as loaded when the list that replaces the first load is empty', () => {
      create();
      http.expectOne(URL);
      changeThroughDialog({ type: 'removed', ruleId: 5 });
      expect(find('rules-empty')).toBeNull();
      http.expectOne(URL).flush({ rules: [] });
      fixture.detectChanges();

      expect(textOf(find('rules-empty'))).toBe('No rules yet.');
    });

    it('lists again after the first load failed, and takes the error away', () => {
      create();
      fail();
      changeThroughDialog(saved);
      http.expectOne(URL).flush({ rules: everyRule });
      fixture.detectChanges();

      expect(banner()).toBeNull();
      expect(terms()).toEqual(['new', 'old']);
    });

    it('lists again after a poll failed, and takes the error away', () => {
      mount([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      fail();
      changeThroughDialog({ type: 'removed', ruleId: 1 });
      http.expectOne(URL).flush({ rules: [] });
      fixture.detectChanges();

      expect(banner()).toBeNull();
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });
  });

  describe('feeds', () => {
    const feeds = (row: HTMLElement): HTMLElement | null => find('rule-feeds', row);

    it('names two of them and counts the rest, as plain text', () => {
      mount([
        aRule({ id: 1, term: 'a' }),
        aRule({ id: 2, term: 'b', ...onlyFeeds(1, 2) }),
        aRule({ id: 3, term: 'c', ...onlyFeeds(5, 4, 3, 2, 1) }),
      ]);

      expect(rows().map((row) => textOf(feeds(row)))).toEqual([
        'All feeds',
        'Golem, Heise',
        'Golem, Heise +3',
      ]);
      expect(rows().map((row) => feeds(row)!.closest('a, button'))).toEqual([null, null, null]);
    });

    it('says in the warning colour when none is left, in place of the count', () => {
      mount([
        aRule({ id: 1, term: 'a', ...onlyFeeds() }),
        aRule({ id: 2, term: 'b', matching: true, ...onlyFeeds() }),
        aRule({ id: 3, term: 'c' }),
      ]);

      expect(rows().map(lineOf)).toEqual([
        'Words · None of its feeds are left',
        'Words · None of its feeds are left',
        'Words · All feeds · 3 hidden',
      ]);
      expect(rows().map((row) => feeds(row)!.classList.contains('gone'))).toEqual([
        true,
        true,
        false,
      ]);
      fixture.destroy();
    });

    it('shortens a long name on screen and keeps the full one for the tooltip and the reader', () => {
      const title = 'DER SPIEGEL – Schlagzeilen und ausführliche Nachrichten';
      subscriptions.subscriptions.set([...FEEDS, makeSubscription({ id: 99, title })]);
      mount([
        aRule({ id: 1, term: 'a', ...onlyFeeds(99, 2) }),
        aRule({ id: 2, term: 'b', ...onlyFeeds(2) }),
      ]);

      expect(lineOf(rows()[0])).toBe('Words · DER SPIEGEL…, Golem · 3 hidden');
      expect(feeds(rows()[0])!.title).toBe(`${title}, Golem`);
      expect(spokenText(feeds(rows()[0]))).toBe(`${title}, Golem`);
      expect(feeds(rows()[1])!.hasAttribute('title')).toBe(false);
      expect(spokenText(feeds(rows()[1]))).toBe('Golem');
    });

    it('leaves them out until they have loaded', () => {
      subscriptions.subscriptions.set([]);
      subscriptions.resolved.set(false);
      mount([aRule(onlyFeeds(1))]);

      expect(lineOf(rows()[0])).toBe('Words · 3 hidden');
    });

    it('leaves them out when they could not be loaded', () => {
      subscriptions.subscriptions.set([]);
      subscriptions.error.set({ type: 'about:blank', title: 'x', status: 0 });
      mount([aRule(onlyFeeds(1))]);

      expect(lineOf(rows()[0])).toBe('Words · 3 hidden');
    });

    it('keeps them while the subscriptions reload', () => {
      subscriptions.subscriptions.set([]);
      mount([aRule()]);
      subscriptions.resolved.set(false);
      fixture.detectChanges();

      expect(lineOf(rows()[0])).toBe('Words · All feeds · 3 hidden');
    });

    it('shows the held rows while they reload', () => {
      subscriptions.resolved.set(false);
      mount([aRule(onlyFeeds(2))]);

      expect(lineOf(rows()[0])).toBe('Words · Golem · 3 hidden');
    });

    it('asks for the subscriptions', () => {
      mount([aRule(onlyFeeds(1))]);

      expect(subscriptions.loadIfStale).toHaveBeenCalledTimes(1);
      expect(subscriptions.load).not.toHaveBeenCalled();
    });

    it('loads once for a chosen feed the rows lack, and counts it as more', () => {
      jest.useFakeTimers();
      mount([aRule({ matching: true, ...onlyFeeds(2, 99) })]);
      expect(subscriptions.load).toHaveBeenCalledTimes(1);

      subscriptions.resolved.set(false);
      fixture.detectChanges();
      subscriptions.resolved.set(true);
      subscriptions.subscriptions.set([...FEEDS]);
      fixture.detectChanges();
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule(onlyFeeds(2, 99))] });
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
      expect(lineOf(rows()[0])).toBe('Words · Golem +1 · 3 hidden');
    });

    it('waits for the subscriptions before it loads for a missing feed', () => {
      subscriptions.resolved.set(false);
      mount([aRule(onlyFeeds(99))]);
      expect(subscriptions.load).not.toHaveBeenCalled();

      subscriptions.resolved.set(true);
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
    });

    it('leaves out feeds it does not know yet, then names them', () => {
      mount([
        aRule(onlyFeeds(98, 99)),
        aRule({ id: 2, term: 'x', matching: true, ...onlyFeeds(99) }),
      ]);
      expect(rows().map(lineOf)).toEqual(['Words · 3 hidden', 'Words · Matching']);

      subscriptions.subscriptions.set([...FEEDS, makeSubscription({ id: 99, title: 'Ars' })]);
      fixture.detectChanges();

      expect(rows().map(lineOf)).toEqual(['Words · Ars +1 · 3 hidden', 'Words · Ars · Matching']);
      fixture.destroy();
    });
  });
});
