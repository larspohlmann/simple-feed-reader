import { Dialog } from '@angular/cdk/dialog';
import { OverlayContainer } from '@angular/cdk/overlay';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { Subject } from 'rxjs';
import { toggleByHand } from '../../../testing/disclosure-testing';
import { spokenText, textWithout } from '../../../testing/dom-text-testing';
import { aLabelTally, heldLabels } from '../../../testing/label-testing';
import { aLabelRule, aRule, ENERGY, FEEDS, onlyFeeds } from '../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';
import { API_BASE_URL } from '../../core/api';
import { LanguageService } from '../../core/i18n/language.service';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { LabelTally } from '../../reader/labels/labels.models';
import { LabelsStore } from '../../reader/labels/labels.store';
import { SubscriptionDto } from '../../reader/models';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { MenuSelectComponent } from '../../shared/menu-select/menu-select.component';
import { RuleCardKey } from './rule-cards';
import { RuleDialogComponent } from './rule-dialog/rule-dialog.component';
import { RuleChange, RuleDto } from './rules-api';
import { RulesOrder } from './rules-order';
import { RulesSectionComponent } from './rules-section.component';
import { WATCH_POLL_MS } from '../watched-list';

const URL = '/api/me/rules';
const SIX = [1, 2, 3, 4, 5, 6].map((id) => aRule({ id, term: `term ${id}` }));
const BIKES = aLabelTally({ id: 7, name: 'Bikes' });
const TAGESSCHAU = aRule({ id: 7, kind: 'title', term: 'Tagesschau', matchCount: 71 });

describe('RulesSectionComponent', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<RulesSectionComponent>;
  let dialogClosed: Subject<RuleChange | undefined>;
  const entries = { reload: jest.fn() };
  const readingCounts = { reloadWithLabels: jest.fn() };
  const badge = stubTrendingCount();
  const labels = {
    ...heldLabels(signal<LabelTally[]>([])),
    reload: jest.fn(),
    reloadIfStale: jest.fn(),
  };
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    loadIfStale: jest.fn(),
    load: jest.fn(),
  };
  const dialog = { open: jest.fn() };
  const digest = { digestOn: signal(true) };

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
        { provide: DigestAvailabilityService, useValue: digest },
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
  const cards = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-card"]'));
  const cardKeys = (): (string | undefined)[] => cards().map((card) => card.dataset['card']);
  const cardOf = (key: RuleCardKey): HTMLElement =>
    root().querySelector<HTMLElement>(`[data-card="${key}"]`)!;
  const detailsOf = (key: RuleCardKey): HTMLDetailsElement => cardOf(key).querySelector('details')!;
  const isOpen = (key: RuleCardKey): boolean => detailsOf(key).open;
  const openKeys = (): (string | undefined)[] =>
    cards()
      .filter((card) => card.querySelector('details')!.open)
      .map((card) => card.dataset['card']);
  const rows = (within = root()): HTMLElement[] =>
    Array.from(within.querySelectorAll<HTMLElement>('[data-testid="rule-row"]'));
  const terms = (within = root()): string[] =>
    rows(within).map((row) => textOf(find('rule-term', row)));

  const textOf = (element: Element | null): string => textWithout(element, '.sr-only');

  async function toggleDetails(details: HTMLDetailsElement): Promise<void> {
    await toggleByHand(details);
    fixture.detectChanges();
  }
  const toggle = (key: RuleCardKey): Promise<void> => toggleDetails(detailsOf(key));

  const groups = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-group"]'));
  const labelOf = (group: HTMLElement): string =>
    textWithout(find('rule-group-label', group), 'app-label-glyph');
  const groupOf = (label: string): HTMLDetailsElement =>
    groups()
      .find((group) => labelOf(group) === label)!
      .querySelector('details')!;
  const openGroups = (): string[] =>
    groups()
      .filter((group) => group.querySelector('details')!.open)
      .map(labelOf);

  /** Lets the toggles the page itself has written be reported too. */
  async function settleToggles(): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  const searchField = (): HTMLInputElement => find<HTMLInputElement>('rules-search')!;
  async function search(text: string): Promise<void> {
    searchField().value = text;
    searchField().dispatchEvent(new Event('input'));
    fixture.detectChanges();
    await settleToggles();
  }

  const overlays = (): HTMLElement => TestBed.inject(OverlayContainer).getContainerElement();
  const sortMenu = (): HTMLButtonElement => find('rules-sort')!.querySelector('[role="combobox"]')!;
  const sortedBy = (): string => spokenText(sortMenu());
  const sortOptions = (): HTMLElement[] =>
    Array.from(overlays().querySelectorAll<HTMLElement>('[role="option"]'));
  function openSortMenu(): void {
    sortMenu().click();
    fixture.detectChanges();
  }
  function sortLabels(): string[] {
    openSortMenu();
    return sortOptions().map(textOf);
  }
  function pickSort(label: string): void {
    openSortMenu();
    sortOptions()
      .find((option) => textOf(option) === label)!
      .click();
    fixture.detectChanges();
  }

  const editButton = (row: HTMLElement): HTMLButtonElement =>
    row.querySelector<HTMLButtonElement>('[data-testid="rule-edit"] button')!;

  const editButtonOf = (term: string): HTMLButtonElement =>
    editButton(rows().find((row) => textOf(find('rule-term', row)) === term)!);
  const newRuleButton = (): HTMLButtonElement => find('rule-new')!.querySelector('button')!;
  const startButtons = (): HTMLButtonElement[] =>
    Array.from(root().querySelectorAll('[data-testid="rules-start-add"] button'));

  function openNewRule(): void {
    newRuleButton().click();
  }

  const openedWith = (): unknown => dialog.open.mock.lastCall[1].data;

  function closeDialog(result?: RuleChange): void {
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
    dialog.open.mockImplementation(() => ({ closed: (dialogClosed = new Subject()) }));
    subscriptions.subscriptions.set(FEEDS);
    subscriptions.resolved.set(true);
    labels.labels.set([ENERGY]);
    digest.digestOn.set(true);
  });

  afterEach(() => {
    localStorage.clear();
    http.verify();
    jest.useRealTimers();
    TestBed.inject(OverlayContainer).ngOnDestroy();
  });

  it('shows a card per kind that has rules, in the fixed order, all closed', () => {
    mount([aLabelRule(), aRule({ id: 3, kind: 'category' }), aRule({ id: 4 })]);

    expect(cardKeys()).toEqual(['words', 'category', 'label']);
    expect(openKeys()).toEqual([]);
  });

  it('lists the newest rule first', () => {
    mount([aRule({ id: 1, term: 'a' }), aRule({ id: 3, term: 'c' }), aRule({ id: 2, term: 'b' })]);

    expect(terms()).toEqual(['c', 'b', 'a']);
    expect(textOf(find('rule-card-terms'))).toBe('c, b, a');
  });

  it('has no bar for five rules and has it for six', () => {
    mount(SIX.slice(0, 5));
    expect(find('rules-bar')).toBeNull();

    openNewRule();
    closeDialog({ type: 'saved', rule: SIX[5] });
    expect(find('rules-bar')).not.toBeNull();
  });

  it('shows the rules of the last visit until the fresh ones arrive', () => {
    mount([aRule()]);
    fixture.destroy();

    fixture = TestBed.createComponent(RulesSectionComponent);
    fixture.detectChanges();
    expect(terms()).toEqual(['crypto']);
    expect(find('rules-start')).toBeNull();

    http.expectOne(URL).flush({ rules: [aRule(), aLabelRule()] });
    fixture.detectChanges();
    expect(terms()).toEqual(['crypto', 'climate*']);
  });

  it('shows the error and offers no start when the rules cannot be loaded', () => {
    create();
    http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner')).not.toBeNull();
    expect(find('rules-start')).toBeNull();
  });

  it('switches the digest for the rule of the row', () => {
    mount([aLabelRule({ id: 1 }), aLabelRule({ id: 2 })]);

    find<HTMLButtonElement>('rule-digest-switch', rows()[1])!.click();
    fixture.detectChanges();

    expect(
      rows().map((row) => find('rule-digest-switch', row)!.getAttribute('aria-pressed')),
    ).toEqual(['false', 'true']);
    const save = http.expectOne({ method: 'PATCH', url: `${URL}/1` });
    expect(save.request.body).toEqual({ includeInDigest: true });
  });

  it('asks for the labels when the page opens', () => {
    mount([]);

    expect(labels.reloadIfStale).toHaveBeenCalledTimes(1);
    expect(labels.reload).not.toHaveBeenCalled();
  });

  describe('the empty page', () => {
    it('waits for the rules, then stands in for bar, cards and link', () => {
      create();
      expect(find('rules-start')).toBeNull();

      http.expectOne(URL).flush({ rules: [] });
      fixture.detectChanges();

      expect(textOf(find('rules-start'))).toContain('Start with one of these:');
      expect(find('rules-bar')).toBeNull();
      expect(cards()).toEqual([]);
      expect(find('rules-no-match')).toBeNull();
      expect(find('rules-show-all')).toBeNull();
    });

    it('offers five ways to start, each with its icon and an example', () => {
      mount([]);

      expect(
        Array.from(find('rules-start')!.querySelectorAll('li')).map((row) => [
          textOf(row.querySelector('app-icon')),
          textOf(row.querySelector('.start-title')),
          textOf(row.querySelector('.start-example')),
        ]),
      ).toEqual([
        ['notes', 'Mute words', 'e.g. crypto'],
        ['person_off', 'Mute an account', 'e.g. name@mastodon.social'],
        ['title', 'Mute a title', 'e.g. Weekly roundup'],
        ['category', 'Mute a category', 'e.g. Sponsored'],
        ['label', 'Label posts', 'e.g. everything about Harry Potter'],
      ]);
    });

    it('says in the name of each Add button what it adds, and describes it by its example', () => {
      mount([]);

      expect(startButtons().map(textOf)).toEqual(['Add', 'Add', 'Add', 'Add', 'Add']);
      expect(startButtons().map((button) => button.getAttribute('aria-label'))).toEqual([
        'Add, Mute words',
        'Add, Mute an account',
        'Add, Mute a title',
        'Add, Mute a category',
        'Add, Label posts',
      ]);
      expect(
        textOf(root().querySelector(`#${startButtons()[1].getAttribute('aria-describedby')}`)),
      ).toBe('e.g. name@mastodon.social');
    });

    it.each([
      [0, { kind: 'words', actionType: 'mute' }],
      [1, { kind: 'account', actionType: 'mute' }],
      [2, { kind: 'title', actionType: 'mute' }],
      [3, { kind: 'category', actionType: 'mute' }],
      [4, { kind: 'words', actionType: 'label' }],
    ])('opens the dialog with the preset of row %i', (index, preset) => {
      mount([]);
      startButtons()[index].click();

      expect(openedWith()).toEqual({ rule: null, preset });
    });

    it('gives way to the open card of the first rule, with the focus on New rule', () => {
      mount([]);
      startButtons()[0].focus();
      startButtons()[0].click();
      closeDialog({ type: 'saved', rule: aRule() });

      expect(find('rules-start')).toBeNull();
      expect(openKeys()).toEqual(['words']);
      expect(document.activeElement).toBe(newRuleButton());
    });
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

  describe('the link to every muted post', () => {
    it('stands under the last card while there is a mute rule', () => {
      mount([aRule(), aLabelRule()]);
      const link = find('rules-show-all');

      expect(textOf(link)).toBe('Show all muted posts');
      expect(link?.getAttribute('href')).toBe('/settings/rules/muted');
      expect(link?.previousElementSibling).toBe(cardOf('label'));
    });

    it('is gone when every rule labels', () => {
      mount([aLabelRule()]);

      expect(find('rules-show-all')).toBeNull();
    });
  });

  describe('open cards', () => {
    it('opens the card a new rule lands in, and no other', () => {
      mount([aRule(), aLabelRule()]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ id: 9, term: 'new' }) });

      expect(openKeys()).toEqual(['words']);
    });

    it('opens a card again that was closed by hand before a rule was saved into it', async () => {
      mount(SIX);
      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ id: 8, term: 'opens the card' }) });
      await settleToggles();
      expect(isOpen('words')).toBe(true);
      await toggle('words');
      expect(isOpen('words')).toBe(false);

      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ id: 9, term: 'opens it again' }) });

      expect(isOpen('words')).toBe(true);
    });

    it('moves a rule that changed its kind to its new card, opens that and drops the emptied one', async () => {
      const account = aRule({ id: 1, kind: 'account', term: 'name@mastodon.social' });
      mount([account, aRule({ id: 2 })]);
      await toggle('account');
      editButtonOf(account.term).focus();
      editButtonOf(account.term).click();
      closeDialog({ type: 'saved', rule: { ...account, kind: 'title' } });

      expect(cardKeys()).toEqual(['words', 'title']);
      expect(terms(cardOf('title'))).toEqual([account.term]);
      expect(openKeys()).toEqual(['title']);
      expect(document.activeElement).toBe(newRuleButton());
    });
  });

  describe('open label groups', () => {
    const forBikes = (over: Partial<RuleDto> = {}): RuleDto =>
      aLabelRule({ id: 11, term: 'gravel', action: { type: 'label', labelId: BIKES.id }, ...over });

    beforeEach(() => labels.labels.set([ENERGY, BIKES]));

    it('are closed when their card opens, and open one by one', async () => {
      mount([aLabelRule(), forBikes()]);
      await toggle('label');
      expect(openGroups()).toEqual([]);

      await toggleDetails(groupOf('Energy'));
      expect(openGroups()).toEqual(['Energy']);
      await toggleDetails(groupOf('Bikes'));
      expect(openGroups()).toEqual(['Bikes', 'Energy']);
      await toggleDetails(groupOf('Energy'));
      expect(openGroups()).toEqual(['Bikes']);
    });

    it('open with their card for a new rule, and no other does', () => {
      mount([aLabelRule(), forBikes()]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aLabelRule({ id: 12, term: 'wind' }) });

      expect(openKeys()).toEqual(['label']);
      expect(openGroups()).toEqual(['Energy']);
    });

    it('open for a rule that moved to another label, with the focus on New rule', async () => {
      mount([aLabelRule(), aLabelRule({ id: 3, term: 'e-bike' }), forBikes()]);
      await toggle('label');
      await toggleDetails(groupOf('Energy'));
      editButtonOf('e-bike').focus();
      editButtonOf('e-bike').click();
      closeDialog({ type: 'saved', rule: forBikes({ id: 3, term: 'e-bike' }) });

      expect(openGroups()).toEqual(['Bikes', 'Energy']);
      expect(terms(groupOf('Bikes'))).toEqual(['gravel', 'e-bike']);
      expect(document.activeElement).toBe(newRuleButton());
    });

    it('open again for a saved rule after they were closed by hand', async () => {
      mount([aLabelRule()]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aLabelRule({ id: 12, term: 'wind' }) });
      await settleToggles();
      await toggleDetails(groupOf('Energy'));
      expect(openGroups()).toEqual([]);

      openNewRule();
      closeDialog({ type: 'saved', rule: aLabelRule({ id: 13, term: 'solar' }) });

      expect(openGroups()).toEqual(['Energy']);
    });

    it('get their state back after a search, one closed by hand during it too', async () => {
      mount([...SIX, aLabelRule({ id: 8, term: 'solar panel' }), forBikes({ term: 'solar bike' })]);
      await toggle('label');
      await toggleDetails(groupOf('Energy'));
      await search('solar');
      expect(openGroups()).toEqual(['Bikes', 'Energy']);

      await toggleDetails(groupOf('Energy'));
      expect(openGroups()).toEqual(['Bikes']);

      await search('');
      expect(openGroups()).toEqual(['Energy']);
    });
  });

  describe('searching', () => {
    it('names the field, by label and by placeholder', () => {
      mount(SIX);

      expect(searchField().type).toBe('search');
      expect(searchField().getAttribute('aria-label')).toBe('Search rules');
      expect(searchField().placeholder).toBe('Search rules');
    });

    it('opens the cards with a match, lists only the matches and hides the rest', async () => {
      mount([...SIX, TAGESSCHAU, aRule({ id: 8, kind: 'title', term: 'deals:*' })]);
      await search(' tages ');

      expect(cardKeys()).toEqual(['title']);
      expect(isOpen('title')).toBe(true);
      expect(terms()).toEqual(['Tagesschau']);
      expect(rows()[0].querySelector('mark')!.textContent).toBe('Tages');
      expect(textOf(find('rule-card-count'))).toBe('1');
      expect(textOf(find('rule-card-total'))).toBe('71 hidden');
      expect(find('rules-show-all')).toBeNull();
      expect(find('rule-card-add')).toBeNull();
    });

    it('takes a blank text for no search', async () => {
      mount([...SIX, TAGESSCHAU]);
      await search('   ');

      expect(cardKeys()).toEqual(['words', 'title']);
      expect(openKeys()).toEqual([]);
      expect(find('rules-show-all')).not.toBeNull();
    });

    it('finds a rule by the name of one of its feeds and by its label', async () => {
      mount([...SIX, aRule({ id: 7, term: 'ai', ...onlyFeeds(2) }), aLabelRule({ id: 8 })]);

      await search('golem');
      expect(terms()).toEqual(['ai']);

      await search('ENERGY');
      expect(terms()).toEqual(['climate*']);
    });

    it('keeps only the labels with a match, open, and counts the matches of each', async () => {
      labels.labels.set([ENERGY, BIKES]);
      mount([
        ...SIX,
        aLabelRule({ id: 8, term: 'solar panel' }),
        aLabelRule({ id: 9, term: 'wind' }),
        aLabelRule({ id: 10, term: 'solar park' }),
        aLabelRule({ id: 11, term: 'gravel', action: { type: 'label', labelId: BIKES.id } }),
      ]);
      const shownHeads = (): string[] =>
        groups().map((group) => textWithout(group.querySelector('h4'), 'app-label-glyph'));
      expect(shownHeads()).toEqual(['Bikes 1 rule', 'Energy 3 rules']);
      expect(find('rule-group-total')).not.toBeNull();

      await search('solar');
      expect(shownHeads()).toEqual(['Energy 2 rules']);
      expect(openGroups()).toEqual(['Energy']);
      expect(find('rule-group-total')).toBeNull();
      expect(terms(cardOf('label'))).toEqual(['solar park', 'solar panel']);
    });

    it('says so when no rule matches', async () => {
      mount(SIX);
      expect(find('rules-no-match')).toBeNull();
      await search('nothing like it');

      expect(cards()).toEqual([]);
      expect(textOf(find('rules-no-match'))).toBe('No rule matches.');
      expect(find('rules-start')).toBeNull();
    });

    it('gives every card its state back when the search is cleared', async () => {
      mount([...SIX, TAGESSCHAU]);
      await toggle('words');
      await search('t');
      expect(openKeys()).toEqual(['words', 'title']);

      await search('');
      expect(cardKeys()).toEqual(['words', 'title']);
      expect(openKeys()).toEqual(['words']);
    });

    it('opens a card again after the search that was closed by hand during it', async () => {
      mount([...SIX, TAGESSCHAU]);
      await toggle('words');
      await search('t');
      await toggle('words');
      expect(openKeys()).toEqual(['title']);

      await search('');
      expect(openKeys()).toEqual(['words']);
    });

    it('keeps the cards while the text only grows', async () => {
      mount([...SIX, TAGESSCHAU]);
      await search('t');
      const card = cardOf('title');
      await search('ta');

      expect(cardOf('title')).toBe(card);
    });

    it('stops filtering when the rules drop to five, and starts afresh with a sixth', async () => {
      mount(SIX);
      await search('term 1');
      expect(terms()).toEqual(['term 1']);
      editButtonOf('term 1').focus();
      editButtonOf('term 1').click();
      closeDialog({ type: 'removed', ruleId: 1 });

      expect(find('rules-bar')).toBeNull();
      expect(rows()).toHaveLength(5);
      expect(openKeys()).toEqual([]);
      expect(document.activeElement).toBe(newRuleButton());

      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ id: 10, term: 'sixth' }) });

      expect(searchField().value).toBe('');
      expect(terms()).toEqual(['sixth', 'term 6', 'term 5', 'term 4', 'term 3', 'term 2']);
      expect(openKeys()).toEqual(['words']);
    });

    it('is cleared by a new rule, which shows in its opened card', async () => {
      mount(SIX);
      await search('term 1');
      openNewRule();
      closeDialog({ type: 'saved', rule: aRule({ id: 9, kind: 'title', term: 'Tagesschau' }) });

      expect(searchField().value).toBe('');
      expect(openKeys()).toEqual(['title']);
      expect(terms(cardOf('title'))).toEqual(['Tagesschau']);
    });

    it('stays while a rule is edited', async () => {
      mount(SIX);
      await search('term 1');
      editButtonOf('term 1').click();
      closeDialog({ type: 'saved', rule: aRule({ id: 1, term: 'term 1b' }) });

      expect(searchField().value).toBe('term 1');
      expect(terms()).toEqual(['term 1b']);
    });

    it('stays while a rule is removed', async () => {
      mount([...SIX, TAGESSCHAU]);
      await search('t');
      editButtonOf('term 1').click();
      closeDialog({ type: 'removed', ruleId: 1 });

      expect(searchField().value).toBe('t');
      expect(terms()).not.toContain('term 1');
      expect(openKeys()).toEqual(['words', 'title']);
    });
  });

  describe('sorting', () => {
    it('offers five orders and starts with the newest first', () => {
      mount(SIX);

      expect(sortMenu().getAttribute('aria-label')).toBe('Sort');
      expect(sortedBy()).toBe('Newest first');
      expect(sortLabels()).toEqual([
        'Newest first',
        'Name A–Z',
        'Name Z–A',
        'Most matches',
        'Fewest matches',
      ]);
    });

    it('opens the menu flush with the end edge of its field', () => {
      mount(SIX);

      const menu = fixture.debugElement.query(By.directive(MenuSelectComponent));
      expect((menu.componentInstance as MenuSelectComponent<RulesOrder>).align()).toBe('end');
    });

    it.each([
      ['Name A–Z', 'a, b, c and 3 more'],
      ['Name Z–A', 'f, e, d and 3 more'],
      ['Most matches', 'b, c, a and 3 more'],
      ['Fewest matches', 'd, e, f and 3 more'],
    ])('sorts the rows and the terms a closed card names by %s', (label, named) => {
      mount(
        ['a', 'b', 'c', 'd', 'e', 'f'].map((term, index) =>
          aRule({ id: index + 1, term, matchCount: [3, 9, 5, 0, 1, 2][index] }),
        ),
      );
      pickSort(label);

      expect(textOf(find('rule-card-terms'))).toBe(named);
      expect(terms().slice(0, 3).join(', ')).toBe(named.split(' and ')[0]);
      expect(sortedBy()).toBe(label);
    });

    it('keeps the order when the current one is picked again', () => {
      mount(SIX);
      pickSort('Name A–Z');
      pickSort('Name A–Z');

      expect(terms()[0]).toBe('term 1');
      expect(sortMenu().getAttribute('aria-expanded')).toBe('false');
    });

    it('names the orders in the language the account brings', () => {
      mount(SIX);
      pickSort('Most matches');
      TestBed.inject(LanguageService).adopt('de');
      fixture.detectChanges();

      expect(sortedBy()).toBe('Meiste Treffer');
    });

    it('keeps the sort while a search is on', async () => {
      mount(SIX);
      pickSort('Name A–Z');
      await search('term');

      expect(terms()).toEqual(SIX.map((rule) => rule.term));
    });

    it('orders names by the active language', () => {
      mount([...SIX.slice(0, 4), aRule({ id: 7, term: 'Ñu' }), aRule({ id: 8, term: 'Nz' })]);
      pickSort('Name A–Z');
      expect(terms().slice(0, 2)).toEqual(['Ñu', 'Nz']);
      TestBed.inject(LanguageService).set('es');
      fixture.detectChanges();

      expect(terms().slice(0, 2)).toEqual(['Nz', 'Ñu']);
    });
  });

  describe('the dialog', () => {
    it('opens without a preset from New rule', () => {
      mount([aRule()]);
      openNewRule();

      expect(dialog.open).toHaveBeenCalledWith(RuleDialogComponent, {
        panelClass: 'app-dialog',
        data: { rule: null },
      });
    });

    it("opens with the card's preset from its add button", () => {
      mount([aRule({ kind: 'title' }), aLabelRule()]);

      find('rule-card-add', cardOf('title'))!.querySelector('button')!.click();
      expect(openedWith()).toEqual({ rule: null, preset: { kind: 'title', actionType: 'mute' } });

      find('rule-card-add', cardOf('label'))!.querySelector('button')!.click();
      expect(openedWith()).toEqual({ rule: null, preset: { kind: 'words', actionType: 'label' } });
    });

    it("opens with the row's rule from Edit", () => {
      const rule = aLabelRule();
      mount([aRule(), rule]);
      editButtonOf(rule.term).click();

      expect(openedWith()).toEqual({ rule });
    });

    it('lists a rule it added and reloads what the rule changes', () => {
      mount([aRule()]);
      openNewRule();
      closeDialog({ type: 'saved', rule: aLabelRule() });

      expect(terms()).toEqual(['crypto', 'climate*']);
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('replaces a rule it changed and reloads what the rule changes', () => {
      mount([aRule()]);
      editButtonOf('crypto').click();
      closeDialog({ type: 'saved', rule: aRule({ term: 'bitcoin', matchCount: 9 }) });

      expect(terms()).toEqual(['bitcoin']);
      expect(textOf(find('rule-count', rows()[0]))).toBe('9 hidden');
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('leaves the focus on the Edit button of a rule its new name moved', async () => {
      mount(SIX);
      pickSort('Name A–Z');
      await toggle('words');
      const edit = editButtonOf('term 1');
      edit.focus();
      edit.click();
      closeDialog({ type: 'saved', rule: aRule({ id: 1, term: 'z' }) });

      expect(terms().at(-1)).toBe('z');
      expect(document.activeElement).toBe(editButtonOf('z'));
    });

    it('drops a rule it removed, moves the focus to New rule and reloads what the rule changed', async () => {
      mount([aRule(), aRule({ id: 3, term: 'other' })]);
      await toggle('words');
      const edit = editButtonOf('crypto');
      edit.focus();
      edit.click();
      closeDialog({ type: 'removed', ruleId: 1 });

      expect(terms()).toEqual(['other']);
      expect(isOpen('words')).toBe(true);
      expect(document.activeElement).toBe(newRuleButton());
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('leaves everything alone when it closes without a change', () => {
      mount([aRule()]);
      editButtonOf('crypto').click();
      closeDialog();

      expect(terms()).toEqual(['crypto']);
      expect(openKeys()).toEqual([]);
      reloads().forEach((reload) => expect(reload).not.toHaveBeenCalled());
    });
  });

  describe('the poll while a rule matches', () => {
    beforeEach(() => jest.useFakeTimers());

    it('keeps the search and the sort', () => {
      const matching = aRule({ id: 7, term: 'term 7', matching: true });
      mount([...SIX, matching, TAGESSCHAU]);
      pickSort('Most matches');
      searchField().value = 'term';
      searchField().dispatchEvent(new Event('input'));
      fixture.detectChanges();
      expect(terms().at(-1)).toBe('term 7');
      jest.advanceTimersByTime(WATCH_POLL_MS);
      http
        .expectOne(URL)
        .flush({ rules: [...SIX, { ...matching, matching: false, matchCount: 8 }, TAGESSCHAU] });
      fixture.detectChanges();

      expect(terms()[0]).toBe('term 7');
      expect(cardKeys()).toEqual(['words']);
    });

    it('goes on after a failed poll', () => {
      mount([aRule({ matching: true })]);
      jest.advanceTimersByTime(WATCH_POLL_MS);
      http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
      fixture.detectChanges();
      expect(root().querySelector('app-error-banner')).not.toBeNull();
      jest.advanceTimersByTime(WATCH_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule()] });
      fixture.detectChanges();

      expect(root().querySelector('app-error-banner')).toBeNull();
    });

    it('stops once the page is left', () => {
      mount([aRule({ matching: true })]);
      fixture.destroy();
      jest.advanceTimersByTime(WATCH_POLL_MS * 3);

      http.expectNone(URL);
      expect(jest.getTimerCount()).toBe(0);
    });
  });

  describe('feeds', () => {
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
      jest.advanceTimersByTime(WATCH_POLL_MS);
      http.expectOne(URL).flush({ rules: [aRule(onlyFeeds(2, 99))] });
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
      expect(spokenText(find('rule-feeds', rows()[0]))).toBe('Only in Golem and 1 more');
    });

    it('waits for the subscriptions before it loads for a missing feed', () => {
      subscriptions.resolved.set(false);
      mount([aRule(onlyFeeds(99))]);
      expect(subscriptions.load).not.toHaveBeenCalled();

      subscriptions.resolved.set(true);
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
    });
  });
});
