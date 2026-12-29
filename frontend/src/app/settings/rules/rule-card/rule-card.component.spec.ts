import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { toggleByHand } from '../../../../testing/disclosure-testing';
import { spokenText, textWithout } from '../../../../testing/dom-text-testing';
import { aLabelTally, heldLabels } from '../../../../testing/label-testing';
import { aLabelRule, aRule, ENERGY, FEEDS, onlyFeeds } from '../../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { LabelTally } from '../../../reader/labels/labels.models';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { SubscriptionDto } from '../../../reader/models';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { RuleCardKey } from '../rule-cards';
import { RuleFeedLines } from '../rule-feed-lines';
import { RuleDto } from '../rules-api';
import { RuleCardComponent } from './rule-card.component';

describe('RuleCardComponent', () => {
  let fixture: ComponentFixture<RuleCardComponent>;
  const toggled = jest.fn();
  const edited = jest.fn();
  const added = jest.fn();
  const digestToggled = jest.fn();
  const groupToggled = jest.fn();
  const labels = heldLabels(signal<LabelTally[]>([]));
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>(FEEDS),
    resolved: signal(true),
  };

  function mount(
    key: RuleCardKey,
    rules: readonly RuleDto[],
    { open = false, openLabels = [] as number[], marked = '' } = {},
  ): void {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: '' },
        RuleFeedLines,
        { provide: LabelsStore, useValue: labels },
        { provide: SubscriptionsStore, useValue: subscriptions },
        { provide: DigestAvailabilityService, useValue: { digestOn: signal(true) } },
      ],
    });
    fixture = TestBed.createComponent(RuleCardComponent);
    fixture.componentRef.setInput('key', key);
    fixture.componentRef.setInput('rules', rules);
    fixture.componentRef.setInput('open', open);
    fixture.componentRef.setInput('openParts', new Set(openLabels));
    fixture.componentRef.setInput('marked', marked);
    fixture.componentInstance.toggled.subscribe(toggled);
    fixture.componentInstance.groupToggled.subscribe(groupToggled);
    fixture.componentInstance.edit.subscribe(edited);
    fixture.componentInstance.add.subscribe(added);
    fixture.componentInstance.digestToggled.subscribe(digestToggled);
    fixture.detectChanges();
  }

  const root = (): HTMLElement => fixture.nativeElement;
  const find = (testId: string): HTMLElement | null =>
    root().querySelector<HTMLElement>(`[data-testid="${testId}"]`);
  const rows = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-row"]'));
  const pills = (): (string | undefined)[] =>
    Array.from(find('rule-card-labels')!.querySelectorAll('.pill-label')).map((pill) =>
      pill.textContent?.trim(),
    );

  function text(testId: string): string {
    return (find(testId)?.textContent ?? '').replace(/\s+/g, ' ').trim();
  }

  const spokenInfo = (): string => spokenText(root().querySelector('summary .info'));

  beforeEach(() => {
    jest.clearAllMocks();
    labels.labels.set([ENERGY]);
  });

  afterEach(() => localStorage.clear());

  it('names itself, counts its rules and explains its kind', () => {
    mount('title', [aRule({ kind: 'title' }), aRule({ id: 2, kind: 'title' })]);

    expect(root().dataset['testid']).toBe('rule-card');
    expect(root().dataset['card']).toBe('title');
    expect(root().querySelector('h3')!.textContent).toMatch(/Muted titles\u00a02/);
    expect(text('rule-card-title')).toBe('Muted titles');
    expect(text('rule-card-count')).toBe('2');
    expect(root().querySelector('summary app-icon')!.textContent!.trim()).toBe('title');
    expect(root().textContent).toContain('Posts with one of these titles are hidden.');
  });

  it('holds nothing clickable in its head', () => {
    mount('label', [aLabelRule({ matching: true }), aLabelRule({ id: 3, ...onlyFeeds() })]);

    expect(root().querySelector('summary')!.querySelector('a, button')).toBeNull();
  });

  describe('closed, a mute card', () => {
    it('adds up what its rules hide and names the first three, the rest counted', () => {
      mount(
        'words',
        ['a', 'b', 'c', 'd', 'e'].map((term, index) =>
          aRule({ id: index + 1, term, matchCount: 10 }),
        ),
      );

      expect(text('rule-card-total')).toBe('50 hidden');
      expect(text('rule-card-terms')).toBe('a, b, c and 2 more');
      expect(find('rule-card-labels')).toBeNull();
    });

    it('names every rule when there are three or fewer', () => {
      mount('words', [aRule({ term: 'a' }), aRule({ id: 2, term: 'b' })]);

      expect(text('rule-card-terms')).toBe('a, b');
    });

    it('groups the digits of its total', () => {
      mount('words', [aRule({ matchCount: 1900 }), aRule({ id: 2, matchCount: 9 })]);

      expect(text('rule-card-total')).toBe('1,909 hidden');
    });

    it('says "Nothing hidden yet" when its rules have hidden nothing', () => {
      mount('words', [aRule({ matchCount: 0 })]);

      expect(text('rule-card-total')).toBe('Nothing hidden yet');
    });

    it('ties each dot to the part after it, so that none ends a line', () => {
      mount('words', [aRule({ term: 'crypto', matching: true })]);

      const info = root().querySelector('summary .info')!.textContent;
      expect(info).toContain('·\u00a0crypto');
      expect(info).toContain('·\u00a0Matching');
    });

    it('speaks its info line without the dots between the parts', () => {
      mount('account', [aRule({ kind: 'account', term: '@a@b.example', matching: true })]);

      expect(spokenInfo()).toBe('Nothing hidden yet @a@b.example Matching');
    });
  });

  describe('while a rule is matching', () => {
    it('leaves that rule out of the total and says "Matching" with the ring', () => {
      mount('words', [
        aRule({ matchCount: 10 }),
        aRule({ id: 2, matchCount: 5, matching: true, progress: 0.4 }),
      ]);

      expect(text('rule-card-total')).toBe('10 hidden');
      expect(text('rule-card-matching')).toBe('Matching');
      expect(ringValue()).toBe('40');
    });

    it('draws the ring for the rule that is least far', () => {
      mount('words', [
        aRule({ matching: true, progress: 0.7 }),
        aRule({ id: 2, matching: true, progress: 0.2 }),
        aRule({ id: 3, progress: 0 }),
      ]);

      expect(ringValue()).toBe('20');
    });

    it('draws an empty ring for a rule whose progress is not known yet', () => {
      mount('words', [
        aRule({ matching: true, progress: 0.7 }),
        aRule({ id: 2, matching: true, progress: null }),
      ]);

      expect(ringValue()).toBe('0');
    });

    it('says so on a closed label card too', () => {
      mount('label', [aLabelRule({ matching: true })]);

      expect(text('rule-card-matching')).toBe('Matching');
    });

    it('says nothing in the head of an open card, whose row says it', () => {
      mount('words', [aRule({ matching: true })], { open: true });

      expect(find('rule-card-matching')).toBeNull();
    });

    it('says nothing when every rule is done', () => {
      mount('words', [aRule()]);

      expect(find('rule-card-matching')).toBeNull();
    });

    const ringValue = () =>
      find('rule-card-matching')!.querySelector('app-progress-ring')!.getAttribute('aria-valuenow');
  });

  describe('the warning', () => {
    it('stands on a closed card with a rule that has no feed left', () => {
      mount('words', [aRule(onlyFeeds()), aRule({ id: 2 })]);

      expect(text('rule-card-warning')).toBe('1 rule has no feed left');
    });

    it('counts the rules it is about', () => {
      mount('label', [aLabelRule(onlyFeeds()), aLabelRule({ id: 3, ...onlyFeeds() })]);

      expect(text('rule-card-warning')).toBe('2 rules have no feed left');
    });

    it('is gone when every rule has a feed, and on an open card, whose row says it', () => {
      mount('words', [aRule(onlyFeeds(1))]);
      expect(find('rule-card-warning')).toBeNull();

      fixture.componentRef.setInput('rules', [aRule(onlyFeeds())]);
      fixture.componentRef.setInput('open', true);
      fixture.detectChanges();
      expect(find('rule-card-warning')).toBeNull();
    });
  });

  describe('closed, the label card', () => {
    const fiveLabels = [1, 2, 3, 4, 5].map((id) => aLabelTally({ id, name: `Label ${id}` }));
    const ruleFor = ({ id }: LabelTally) =>
      aLabelRule({ id, action: { type: 'label', labelId: id } });

    it('shows its labels as plain pills, each once, and no total or terms', () => {
      mount('label', [aLabelRule(), aLabelRule({ id: 3 })]);

      expect(find('rule-card-labels')!.querySelectorAll('.app-pill')).toHaveLength(1);
      expect(pills()).toEqual(['Energy']);
      expect(find('rule-card-labels')!.querySelector('a')).toBeNull();
      expect(find('rule-card-total')).toBeNull();
      expect(find('rule-card-terms')).toBeNull();
    });

    it('leaves a label it does not know out of the pills', () => {
      labels.labels.set([]);
      mount('label', [aLabelRule()]);

      expect(root().querySelector('.app-pill')).toBeNull();
      expect(text('rule-card-labels')).toBe('');
    });

    it('counts the labels past the third', () => {
      labels.labels.set(fiveLabels);
      mount('label', fiveLabels.map(ruleFor));

      expect(pills()).toEqual(['Label 1', 'Label 2', 'Label 3']);
      expect(text('rule-card-labels')).toContain('and 2 more');
    });

    it('counts none past the third when there are three', () => {
      labels.labels.set(fiveLabels);
      mount('label', fiveLabels.slice(0, 3).map(ruleFor));

      expect(pills()).toHaveLength(3);
      expect(text('rule-card-labels')).not.toContain('more');
    });
  });

  describe('open', () => {
    it('keeps the total, drops the terms, lists a row per rule and ends in its add button', () => {
      mount('category', [aRule({ kind: 'category' })], { open: true });

      expect(root().querySelector('details')!.open).toBe(true);
      expect(text('rule-card-total')).toBe('3 hidden');
      expect(find('rule-card-terms')).toBeNull();
      expect(rows()).toHaveLength(1);
      expect(find('rule-card-add')!.textContent!.trim()).toBe('Mute a category');

      find('rule-card-add')!.querySelector('button')!.click();
      expect(added).toHaveBeenCalledTimes(1);
    });

    it('has no info line on the label card', () => {
      mount('label', [aLabelRule({ matching: true })], { open: true });

      expect(root().querySelector('summary')!.querySelector('.info')).toBeNull();
      expect(find('rule-card-labels')).toBeNull();
      expect(rows()).toHaveLength(1);
      expect(find('rule-card-add')!.textContent!.trim()).toBe('Label posts');
    });

    it('has no add button while a search marks its rows', () => {
      mount('words', [aRule({ term: 'crypto' })], { open: true, marked: 'ryp' });

      expect(find('rule-card-add')).toBeNull();
      expect(rows()[0].querySelector('mark')!.textContent).toBe('ryp');
    });
  });

  describe('open, the label card', () => {
    const BIKES = aLabelTally({ id: 7, name: 'bikes', articleCount: 1408 });
    const forLabel = (labelId: number, over: Partial<RuleDto> = {}): RuleDto =>
      aLabelRule({ action: { type: 'label', labelId }, ...over });
    const forBikes = (over: Partial<RuleDto> = {}): RuleDto => forLabel(BIKES.id, over);

    const groups = (): HTMLElement[] =>
      Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-group"]'));
    const detailsOf = (group: HTMLElement): HTMLDetailsElement => group.querySelector('details')!;
    const partIn = (group: HTMLElement, testId: string): string | null => {
      const part = group.querySelector(`[data-testid="${testId}"]`);
      return part === null ? null : textWithout(part, 'app-label-glyph, app-progress-ring');
    };
    const termsIn = (element: Element): string[] =>
      Array.from(element.querySelectorAll('[data-testid="rule-term"]')).map((term) =>
        textWithout(term, '.sr-only'),
      );
    /** Each group as its label, the number of its rules, and the terms of its rows. */
    const shownGroups = () =>
      groups().map((group) => [
        partIn(group, 'rule-group-label'),
        partIn(group, 'rule-group-count'),
        termsIn(group),
      ]);
    const ungroupedTerms = (): string[] =>
      termsIn(root()).filter((term) => !groups().some((group) => termsIn(group).includes(term)));

    beforeEach(() => labels.labels.set([ENERGY, BIKES]));

    it('lists its rules under their labels, in name order, each with the number of its rules', () => {
      mount(
        'label',
        [
          aLabelRule({ id: 5, term: 'solar' }),
          forBikes({ id: 4, term: 'gravel' }),
          aLabelRule({ id: 3, term: 'climate' }),
        ],
        { open: true },
      );

      expect(shownGroups()).toEqual([
        ['bikes', '1 rule', ['gravel']],
        ['Energy', '2 rules', ['solar', 'climate']],
      ]);
      expect(rows()[0].querySelector('.app-pill')).toBeNull();
    });

    it('opens only the groups it is told to, and reports a toggle of one by hand', async () => {
      mount('label', [aLabelRule(), forBikes({ id: 3 })], { open: true, openLabels: [ENERGY.id] });
      expect(groups().map((group) => detailsOf(group).open)).toEqual([false, true]);

      await toggleByHand(detailsOf(groups()[0]));
      expect(groupToggled.mock.lastCall).toEqual([{ labelId: BIKES.id, open: true }]);
      expect(detailsOf(groups()[1]).open).toBe(true);

      await toggleByHand(detailsOf(groups()[0]));
      expect(groupToggled.mock.lastCall).toEqual([{ labelId: BIKES.id, open: false }]);
      expect(toggled).not.toHaveBeenCalledWith(false);
    });

    it('sums a closed group up: the posts of its label, three terms and the rest counted', () => {
      const rules = ['a', 'b', 'c', 'd', 'e'].map((term, index) =>
        forBikes({ id: index + 1, term, matchCount: 1000 }),
      );
      mount('label', rules, { open: true });

      const [group] = groups();
      expect(partIn(group, 'rule-group-count')).toBe('5 rules');
      expect(partIn(group, 'rule-group-total')).toBe('1,408 labelled');
      expect(partIn(group, 'rule-group-terms')).toBe('a, b, c and 2 more');
      expect(partIn(group, 'rule-group-matching')).toBeNull();
      expect(partIn(group, 'rule-group-warning')).toBeNull();
      expect(spokenText(group.querySelector('h4'))).toBe('bikes 5 rules');
    });

    it('says so when no post carries the label', () => {
      labels.labels.set([{ ...BIKES, articleCount: 0 }]);
      mount('label', [forBikes()], { open: true });

      expect(partIn(groups()[0], 'rule-group-total')).toBe('Nothing labelled yet');
    });

    it('says on a closed group that a rule is matching or has no feed left', () => {
      mount('label', [forBikes({ matching: true }), forBikes({ id: 3, ...onlyFeeds() })], {
        open: true,
      });

      expect(partIn(groups()[0], 'rule-group-matching')).toBe('Matching');
      expect(partIn(groups()[0], 'rule-group-warning')).toBe('1 rule has no feed left');
    });

    it('leaves to the rows of an open group what they say', () => {
      mount('label', [forBikes({ matching: true }), forBikes({ id: 3, ...onlyFeeds() })], {
        open: true,
        openLabels: [BIKES.id],
      });

      const [group] = groups();
      expect(partIn(group, 'rule-group-label')).toBe('bikes');
      expect(partIn(group, 'rule-group-count')).toBe('2 rules');
      expect(partIn(group, 'rule-group-total')).toBe('1,408 labelled');
      expect(partIn(group, 'rule-group-terms')).toBeNull();
      expect(partIn(group, 'rule-group-matching')).toBeNull();
      expect(partIn(group, 'rule-group-warning')).toBeNull();
    });

    it('opens every group while a search marks its rows, and leaves the total out', () => {
      mount('label', [aLabelRule(), forBikes({ id: 3 })], { open: true, marked: 'cli' });

      expect(groups().map((group) => detailsOf(group).open)).toEqual([true, true]);
      expect(partIn(groups()[0], 'rule-group-count')).toBe('1 rule');
      expect(partIn(groups()[0], 'rule-group-total')).toBeNull();
    });

    it('holds nothing clickable in the head of a group', () => {
      mount('label', [forBikes({ matching: true })], { open: true });
      const head = groups()[0].querySelector('summary')!;

      expect(head.querySelector('.app-pill app-label-glyph')).not.toBeNull();
      expect(head.querySelector('a, button')).toBeNull();
    });

    it('lists the rules of a label it does not know last, outside any group', () => {
      mount('label', [forLabel(99, { id: 9, term: 'lost' }), aLabelRule()], { open: true });

      expect(shownGroups()).toEqual([['Energy', '1 rule', ['climate*']]]);
      expect(ungroupedTerms()).toEqual(['lost']);
      expect(termsIn(root())).toEqual(['climate*', 'lost']);
    });

    it('is a plain list until the labels arrive', () => {
      labels.labels.set([]);
      mount('label', [aLabelRule(), forBikes({ id: 3, term: 'gravel' })], { open: true });
      expect(groups()).toEqual([]);
      expect(ungroupedTerms()).toEqual(['climate*', 'gravel']);

      labels.labels.set([ENERGY, BIKES]);
      fixture.detectChanges();
      expect(shownGroups()).toEqual([
        ['bikes', '1 rule', ['gravel']],
        ['Energy', '1 rule', ['climate*']],
      ]);
    });

    it('leaves the pills of the closed head in the order of the rules', () => {
      mount('label', [aLabelRule(), forBikes({ id: 3 })]);

      expect(pills()).toEqual(['Energy', 'bikes']);
    });

    it('has no groups on a mute card', () => {
      mount('words', [aRule(), aRule({ id: 2, term: 'ai' })], { open: true });

      expect(groups()).toEqual([]);
      expect(ungroupedTerms()).toEqual(['crypto', 'ai']);
      expect(root().querySelector('h4')).toBeNull();
    });
  });

  it('reports a toggle by hand', async () => {
    mount('words', [aRule()]);

    await toggleByHand(root().querySelector('details')!);
    expect(toggled.mock.calls).toEqual([[true]]);

    await toggleByHand(root().querySelector('details')!);
    expect(toggled.mock.calls).toEqual([[true], [false]]);
  });

  it('passes Edit and the digest switch on with their rule', () => {
    const [first, second] = [aLabelRule(), aLabelRule({ id: 3 })];
    mount('label', [first, second], { open: true });

    rows()[1].querySelector<HTMLElement>('[data-testid="rule-edit"] button')!.click();
    expect(edited.mock.calls).toEqual([[second]]);

    rows()[0].querySelector<HTMLElement>('[data-testid="rule-digest-switch"]')!.click();
    expect(digestToggled.mock.calls).toEqual([[first]]);
  });
});
