import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { heldLabels } from '../../../../testing/label-testing';
import { aLabelRule, aRule, ENERGY, FEEDS, onlyFeeds } from '../../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { LanguageService } from '../../../core/i18n/language.service';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { Problem } from '../../../core/problem';
import { LabelTally } from '../../../reader/labels/labels.models';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { SubscriptionDto } from '../../../reader/models';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { makeSubscription } from '../../../reader/testing/subscription.factory';
import { RuleFeedLines } from '../rule-feed-lines';
import { RuleDto } from '../rules-api';
import { RuleRowComponent } from './rule-row.component';

describe('RuleRowComponent', () => {
  let fixture: ComponentFixture<RuleRowComponent>;
  const edited = jest.fn();
  const digestToggled = jest.fn();
  const labels = heldLabels(signal<LabelTally[]>([]));
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    error: signal<Problem | null>(null),
  };
  const digest = { digestOn: signal(true) };

  function mount(rule: RuleDto, marked = ''): void {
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
        { provide: DigestAvailabilityService, useValue: digest },
      ],
    });
    fixture = TestBed.createComponent(RuleRowComponent);
    fixture.componentRef.setInput('rule', rule);
    fixture.componentRef.setInput('marked', marked);
    fixture.componentInstance.edit.subscribe(edited);
    fixture.componentInstance.digestToggled.subscribe(digestToggled);
    fixture.detectChanges();
  }

  const root = (): HTMLElement => fixture.nativeElement;
  const find = <T extends HTMLElement>(testId: string): T | null =>
    root().querySelector<T>(`[data-testid="${testId}"]`);

  function textWithout(element: Element | null, selector: string): string {
    const clone = element?.cloneNode(true) as HTMLElement | undefined;
    clone?.querySelectorAll(selector).forEach((part) => part.remove());
    return (clone?.textContent ?? '').replace(/\s+/g, ' ').trim();
  }
  const textOf = (element: Element | null): string =>
    textWithout(element, '.sr-only, app-favicon, app-label-glyph');
  const spokenText = (element: Element | null): string =>
    textWithout(element, '[aria-hidden="true"]');
  const text = (testId: string): string => textOf(find(testId));

  const editButton = (): HTMLButtonElement => find('rule-edit')!.querySelector('button')!;
  const digestSwitch = (): HTMLButtonElement | null => find('rule-digest-switch');
  const describedBy = (button: HTMLElement): (string | null)[] =>
    button
      .getAttribute('aria-describedby')!
      .split(' ')
      .map((id) => {
        const part = root().querySelector(`[id="${id}"]`);
        return part === null ? null : spokenText(part);
      });

  beforeEach(() => {
    jest.clearAllMocks();
    subscriptions.subscriptions.set(FEEDS);
    subscriptions.resolved.set(true);
    subscriptions.error.set(null);
    labels.labels.set([ENERGY]);
    digest.digestOn.set(true);
  });

  afterEach(() => localStorage.clear());

  it('shows a mute rule on all feeds as its term and its count, with no pill, kind or feeds', () => {
    mount(aRule({ term: 'crypto', matchCount: 3 }));

    expect(root().dataset['testid']).toBe('rule-row');
    expect(text('rule-term')).toBe('crypto');
    expect(text('rule-count')).toBe('3 hidden');
    expect(find('rule-count')!.getAttribute('href')).toBe('/settings/rules/muted/1');
    expect(find('rule-result')).toBeNull();
    expect(find('rule-kind')).toBeNull();
    expect(find('rule-feeds')).toBeNull();
  });

  it('keeps a term it may have to cut in its tooltip', () => {
    mount(aRule({ term: 'crypto' }));

    expect(find('rule-term')!.title).toBe('crypto');
  });

  describe('the feeds', () => {
    it('says "Only in" with a favicon before each of two feeds, and counts the rest in words', () => {
      mount(aRule(onlyFeeds(1, 2, 3, 4)));

      expect(text('rule-feeds')).toBe('Only in Golem, Heise and 2 more');
      expect(find('rule-feeds')!.querySelectorAll('app-favicon')).toHaveLength(2);
    });

    it('draws the favicon of the feed it names', () => {
      const faviconUrl = 'https://ars.example/icon.png';
      subscriptions.subscriptions.set([makeSubscription({ id: 7, title: 'Ars', faviconUrl })]);
      mount(aRule(onlyFeeds(7)));

      expect(text('rule-feeds')).toBe('Only in Ars');
      expect(find('rule-feeds')!.querySelector('img')!.getAttribute('src')).toBe(faviconUrl);
    });

    it('keeps the full feed names for the tooltip and the screen reader', () => {
      const title = 'DER SPIEGEL – Schlagzeilen und ausführliche Nachrichten';
      subscriptions.subscriptions.set([...FEEDS, makeSubscription({ id: 99, title })]);
      mount(aRule(onlyFeeds(99, 2)));

      expect(text('rule-feeds')).toBe('Only in DER SPIEGEL…, Golem');
      expect(find('rule-feeds')!.title).toBe(`Only in ${title}, Golem`);
      expect(spokenText(find('rule-feeds'))).toBe(`Only in ${title}, Golem`);
    });

    it('has no tooltip when no name is shortened', () => {
      mount(aRule(onlyFeeds(2)));

      expect(find('rule-feeds')!.hasAttribute('title')).toBe(false);
      expect(spokenText(find('rule-feeds'))).toBe('Only in Golem');
    });

    it.each([aRule(onlyFeeds()), aRule({ matching: true, ...onlyFeeds() })])(
      'says in the warning colour when no feed is left, in place of the count',
      (rule) => {
        mount(rule);

        expect(textOf(root().querySelector('.gone'))).toBe('None of its feeds are left');
        expect(find('rule-count')).toBeNull();
        expect(find('rule-none')).toBeNull();
        expect(root().querySelector('app-progress-ring')).toBeNull();
        expect(describedBy(editButton())).toEqual(['None of its feeds are left']);
      },
    );

    it.each([onlyFeeds(1), onlyFeeds()])(
      'leaves them out until the subscriptions are known',
      (feeds) => {
        subscriptions.subscriptions.set([]);
        subscriptions.resolved.set(false);
        mount(aRule(feeds));

        expect(find('rule-feeds')).toBeNull();
        expect(root().querySelector('.gone')).toBeNull();
        expect(text('rule-count')).toBe('3 hidden');
        expect(describedBy(editButton())).toEqual(['3 hidden']);
      },
    );
  });

  describe('the count', () => {
    it('groups its thousands as the language does', () => {
      mount(aRule({ matchCount: 1513 }));
      expect(text('rule-count')).toBe('1,513 hidden');

      TestBed.inject(LanguageService).adopt('de');
      fixture.detectChanges();
      expect(text('rule-count')).toBe('Ausgeblendet: 1.513');
    });

    it.each<[RuleDto, string]>([
      [aRule({ matchCount: 0 }), 'Nothing hidden yet'],
      [aLabelRule({ matchCount: 0 }), 'Nothing labelled yet'],
    ])('says so at zero, as no link', (rule, none) => {
      mount(rule);

      expect(text('rule-none')).toBe(none);
      expect(find('rule-none')!.closest('a')).toBeNull();
      expect(find('rule-count')).toBeNull();
    });

    it.each([
      [0.4, '40'],
      [null, '0'],
    ])(
      'shows the ring with the progress %s while the rule is matching, and no count',
      (progress, shown) => {
        mount(aRule({ matching: true, progress }));
        const ring = root().querySelector('app-progress-ring')!;

        expect(ring.getAttribute('aria-valuenow')).toBe(shown);
        expect(ring.getAttribute('aria-label')).toBe('Matching');
        expect(textOf(ring.parentElement)).toBe('Matching');
        expect(find('rule-count')).toBeNull();
        expect(find('rule-none')).toBeNull();
      },
    );
  });

  describe('a label rule', () => {
    it('shows its kind, its label as a link to its posts, and its count as that link too', () => {
      mount(aLabelRule());

      expect(text('rule-kind')).toBe('Words');
      expect(text('rule-result')).toBe('Energy');
      expect(find('rule-result')!.querySelector('app-tag-glyph')).not.toBeNull();
      expect(find('rule-result')!.getAttribute('href')).toBe('/?view=labeled&label=2');
      expect(text('rule-count')).toBe('23 labelled');
      expect(find('rule-count')!.getAttribute('href')).toBe('/?view=labeled&label=2');
    });

    it('names its feeds after the label', () => {
      mount(aLabelRule(onlyFeeds(2)));
      const note = find('rule-kind')!.parentElement;

      expect(textOf(note)).toMatch(/^Words\s*Energy\s*Only in Golem$/);
    });

    it('shows no pill for a label that is not known, and still switches the digest', () => {
      labels.labels.set([]);
      mount(aLabelRule());
      expect(find('rule-result')).toBeNull();
      expect(text('rule-count')).toBe('23 labelled');

      digestSwitch()!.click();
      expect(digestToggled).toHaveBeenCalledTimes(1);

      labels.labels.set([ENERGY]);
      fixture.detectChanges();
      expect(text('rule-result')).toBe('Energy');
    });

    it.each([
      [true, 'In the digest'],
      [false, 'Include in digest'],
    ])('says on the digest switch whether it is included: %s', (includeInDigest, tooltip) => {
      mount(aLabelRule({ includeInDigest }));
      const button = digestSwitch()!;

      expect(button.getAttribute('aria-pressed')).toBe(String(includeInDigest));
      expect(button.getAttribute('aria-label')).toBe('Include in digest');
      expect(button.title).toBe(tooltip);
      expect(describedBy(button)).toEqual(['climate*']);
    });

    it('has the digest switch only while the digest is on', () => {
      digest.digestOn.set(false);
      mount(aLabelRule({ includeInDigest: true }));

      expect(digestSwitch()).toBeNull();
    });
  });

  it('has no digest switch on a mute rule', () => {
    mount(aRule({ includeInDigest: true }));

    expect(digestSwitch()).toBeNull();
  });

  it('names the Edit button after the rule and announces a click', () => {
    mount(aRule({ term: 'crypto' }));
    expect(editButton().getAttribute('aria-label')).toBe('Edit rule “crypto”');
    expect(textOf(editButton())).toBe('Edit');

    editButton().click();
    expect(edited).toHaveBeenCalledTimes(1);
  });

  it.each<[string, RuleDto, unknown[]]>([
    ['a mute rule on all feeds', aRule(), ['3 hidden']],
    ['a mute rule on some', aRule(onlyFeeds(2)), ['Only in Golem', '3 hidden']],
    ['a label rule', aLabelRule(), [expect.stringMatching(/^Words\s*Energy$/), '23 labelled']],
  ])('describes the Edit button of %s by the parts it shows', (_name, rule, parts) => {
    mount(rule);

    expect(describedBy(editButton())).toEqual(parts);
  });

  it('marks the searched text in the term, taken literally', () => {
    mount(aRule({ term: '*ball*' }), '*');
    const marks = Array.from(find('rule-term')!.querySelectorAll('mark'));

    expect(marks.map((mark) => mark.textContent)).toEqual(['*', '*']);
    expect(text('rule-term')).toBe('*ball*');
  });

  it.each([
    [' ball ', ['ball']],
    ['  ', []],
  ])('ignores the blanks round the searched text "%s", as the search does', (marked, expected) => {
    mount(aRule({ term: 'foot ball' }), marked);
    const marks = Array.from(find('rule-term')!.querySelectorAll('mark'));

    expect(marks.map((mark) => mark.textContent)).toEqual(expected);
  });
});
