import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { aLabelTally, heldLabels } from '../../../../testing/label-testing';
import { aLabelRule, aRule, ENERGY, FEEDS, onlyFeeds } from '../../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { Problem } from '../../../core/problem';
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
  const labels = heldLabels(signal<LabelTally[]>([]));
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>(FEEDS),
    resolved: signal(true),
    error: signal<Problem | null>(null),
  };

  function mount(
    key: RuleCardKey,
    rules: readonly RuleDto[],
    { open = false, marked = '' } = {},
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
    fixture.componentRef.setInput('marked', marked);
    fixture.componentInstance.toggled.subscribe(toggled);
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

  function spokenInfo(): string {
    const info = root().querySelector('summary .info')!.cloneNode(true) as HTMLElement;
    info.querySelectorAll('[aria-hidden="true"]').forEach((part) => part.remove());
    return (info.textContent ?? '').replace(/\s+/g, ' ').trim();
  }

  async function clickHeadAndAwaitToggle(): Promise<void> {
    const toggle = new Promise((resolve) =>
      root().querySelector('details')!.addEventListener('toggle', resolve, { once: true }),
    );
    root().querySelector<HTMLElement>('summary')!.click();
    await toggle;
  }

  beforeEach(() => {
    jest.clearAllMocks();
    labels.labels.set([ENERGY]);
  });

  afterEach(() => localStorage.clear());

  it('names itself, counts its rules and explains its kind', () => {
    mount('title', [aRule({ kind: 'title' }), aRule({ id: 2, kind: 'title' })]);

    expect(root().dataset['testid']).toBe('rule-card');
    expect(root().dataset['card']).toBe('title');
    expect(find('rule-card-title')!.tagName).toBe('H3');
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
      expect(rows()).toHaveLength(1);
      expect(find('rule-card-add')!.textContent!.trim()).toBe('Label posts');
    });

    it('has no add button while a search marks its rows', () => {
      mount('words', [aRule({ term: 'crypto' })], { open: true, marked: 'ryp' });

      expect(find('rule-card-add')).toBeNull();
      expect(rows()[0].querySelector('mark')!.textContent).toBe('ryp');
    });

    it('keeps its add button for a blank search', () => {
      mount('words', [aRule()], { open: true, marked: '  ' });

      expect(find('rule-card-add')).not.toBeNull();
    });
  });

  it('reports a toggle by hand', async () => {
    mount('words', [aRule()]);

    await clickHeadAndAwaitToggle();
    expect(toggled.mock.calls).toEqual([[true]]);

    await clickHeadAndAwaitToggle();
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
