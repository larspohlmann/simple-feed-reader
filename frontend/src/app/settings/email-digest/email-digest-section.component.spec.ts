import { WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslocoService } from '@jsverse/transloco';
import { aFollowedStory } from '../../../testing/entry-testing';
import { aLabelTally, heldLabels } from '../../../testing/label-testing';
import { aRule } from '../../../testing/rule-testing';
import { savedSearch } from '../../../testing/saved-search-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import en from '../../../../public/i18n/en.json';
import { AuthService } from '../../core/auth/auth.service';
import {
  DigestAvailability,
  DigestAvailabilityService,
} from '../../core/preferences/digest-availability.service';
import { DigestService } from '../../core/preferences/digest.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { Problem } from '../../core/problem';
import { LabelTally } from '../../reader/labels/labels.models';
import { LabelsStore } from '../../reader/labels/labels.store';
import { SavedSearchDto } from '../../reader/models';
import { FollowedStoriesStore } from '../../reader/state/followed-stories.store';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { FollowedStoryDto } from '../../reader/trending/trending.models';
import { RuleDto } from '../rules/rules-api';
import { RulesStore } from '../rules/rules.store';
import { EmailDigestSectionComponent } from './email-digest-section.component';

type SourceKind = 'searches' | 'stories' | 'rules';

const CLIMATE = aLabelTally({ id: 2, name: 'Climate' });
const BAD_GATEWAY: Problem = { type: 'about:blank', title: 'Bad gateway', status: 502 };

function aLabelRule(over: Partial<RuleDto> = {}): RuleDto {
  return aRule({ action: { type: 'label', labelId: CLIMATE.id }, ...over });
}

function stubStores() {
  const rules = signal<RuleDto[]>([]);
  return {
    searches: {
      savedSearches: signal<SavedSearchDto[]>([]),
      hasLoaded: signal(true),
      reloadIfStale: jest.fn(),
      setIncludeInDigest: jest.fn(),
    },
    stories: {
      stories: signal<FollowedStoryDto[]>([]),
      hasLoaded: signal(true),
      reloadIfStale: jest.fn(),
      setIncludeInDigest: jest.fn(),
    },
    rules: {
      rules,
      labelRules: () => rules().filter((rule) => rule.action.type === 'label'),
      hasLoaded: signal(true),
      loadError: signal<Problem | null>(null),
      watch: jest.fn(),
      setIncludeInDigest: jest.fn(),
    },
    labels: { ...heldLabels(signal<LabelTally[]>([CLIMATE])), reloadIfStale: jest.fn() },
  };
}

describe('EmailDigestSectionComponent', () => {
  let fixture: ComponentFixture<EmailDigestSectionComponent>;
  let stores: ReturnType<typeof stubStores>;
  const availability = signal<DigestAvailability>('ready');
  const trendingEnabled = signal(true);

  beforeEach(() => {
    stores = stubStores();
    availability.set('ready');
    trendingEnabled.set(true);
  });

  function mount(): void {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: AuthService, useValue: {} },
        { provide: DigestAvailabilityService, useValue: { state: availability } },
        { provide: PreferencesService, useValue: { trendingEnabled } },
        { provide: SavedSearchesStore, useValue: stores.searches },
        { provide: FollowedStoriesStore, useValue: stores.stories },
        { provide: RulesStore, useValue: stores.rules },
        { provide: LabelsStore, useValue: stores.labels },
      ],
    });
    fixture = TestBed.createComponent(EmailDigestSectionComponent);
    fixture.detectChanges();
  }

  function failFirstRulesLoad(): void {
    stores.rules.hasLoaded.set(false);
    stores.rules.loadError.set(BAD_GATEWAY);
  }

  const root = (): HTMLElement => fixture.nativeElement;
  const textOf = (element: Element | null): string => element?.textContent?.trim() ?? '';
  const count = (kind: SourceKind): HTMLElement | null =>
    root().querySelector<HTMLElement>(`[data-testid="digest-${kind}-count"]`);
  const section = (kind: SourceKind): HTMLDetailsElement | null =>
    count(kind)?.closest('details') ?? null;
  const titles = (kind: SourceKind): string[] =>
    Array.from(section(kind)?.querySelectorAll('.row-label') ?? []).map(textOf);
  const description = (kind: SourceKind, id: number): string =>
    textOf(root().querySelector(`#digest-${kind}-${id}-description`));
  const checkbox = (kind: SourceKind, id: number): HTMLInputElement =>
    root().querySelector<HTMLInputElement>(`#digest-${kind}-${id}`)!;
  const note = (): HTMLElement | null =>
    root().querySelector<HTMLElement>('[data-testid="nothing-included"]');
  const sendButton = (): HTMLButtonElement =>
    root().querySelector<HTMLButtonElement>('[data-testid="test-mail-send"] button')!;

  describe('its parts', () => {
    it('shows schedule, sources and test mail in that order', () => {
      mount();

      const headings = Array.from(root().querySelectorAll('h2, .head-title')).map(textOf);
      expect(headings).toEqual([
        'Email digest',
        'Included in the digest',
        'Saved searches',
        'Followed stories',
        'Rules',
        'Send a test email',
      ]);
    });

    it('holds the three sources in one group', () => {
      mount();

      const groups = Array.from(root().querySelectorAll('app-digest-source')).map((source) =>
        source.closest('app-settings-group'),
      );
      expect(groups.length).toBe(3);
      expect(new Set(groups).size).toBe(1);
      expect(root().querySelectorAll('app-settings-group').length).toBe(4);
    });

    it('leads each source with the icon it has in the sidebar or the settings menu', () => {
      mount();

      const icons = Array.from(root().querySelectorAll('.head app-icon')).map(textOf);
      expect(icons).toEqual(['saved_search', 'notifications_active', 'rule']);
    });

    it('hides the followed stories while Trending is off', () => {
      stores.stories.stories.set([aFollowedStory()]);
      trendingEnabled.set(false);
      mount();

      expect(count('stories')).toBeNull();
      expect(count('searches')).not.toBeNull();
      expect(count('rules')).not.toBeNull();
    });

    it('shows the sources while the digest is off', () => {
      mount();

      expect(TestBed.inject(DigestService).enabled()).toBe(false);
      expect(root().querySelectorAll('app-digest-source').length).toBe(3);
      expect(root().querySelector('app-digest-test-mail')).not.toBeNull();
    });

    it('ends with the explanation of the image choices, in a group without a title', () => {
      mount();

      const last = root().querySelector('app-settings-stack')!.lastElementChild!;
      expect(last.tagName).toBe('APP-SETTINGS-GROUP');
      expect(last.querySelector('app-digest-image-explanation')).not.toBeNull();
      expect(last.querySelector('h2')).toBeNull();
    });

    it('explains the image choices only while they can be made', () => {
      mount();
      const explanation = () => root().querySelector('app-digest-image-explanation');

      TestBed.inject(DigestService).setFormat('text');
      fixture.detectChanges();
      expect(explanation()).toBeNull();

      TestBed.inject(DigestService).setFormat('html');
      availability.set('mailDisabled');
      fixture.detectChanges();
      expect(explanation()).toBeNull();

      availability.set('unverified');
      fixture.detectChanges();
      expect(explanation()).not.toBeNull();
    });

    it.each(['mailDisabled', 'unverified'] as const)(
      'shows no source and no test mail while mail is off or the address is unverified (%s)',
      (state) => {
        availability.set(state);
        mount();

        expect(root().querySelector('app-digest-source')).toBeNull();
        expect(root().querySelector('app-digest-test-mail')).toBeNull();
        expect(textOf(root())).toContain(en.settings.emailDigest[state]);
      },
    );
  });

  describe('the sources', () => {
    it('lists saved searches, followed stories and label rules, and no mute rule', () => {
      stores.searches.savedSearches.set([
        savedSearch({ id: 1, term: 'rust', includeInDigest: true }),
        savedSearch({ id: 2, term: 'kubernetes' }),
      ]);
      stores.stories.stories.set([aFollowedStory({ id: 3, headline: 'Rail strike' })]);
      stores.rules.rules.set([
        aRule({ id: 4, term: 'crypto' }),
        aLabelRule({ id: 5, term: 'solar' }),
      ]);
      mount();

      expect(titles('searches')).toEqual(['rust', 'kubernetes']);
      expect(titles('stories')).toEqual(['Rail strike']);
      expect(titles('rules')).toEqual(['solar']);
      expect(textOf(count('searches'))).toBe('1 of 2');
      expect(textOf(count('rules'))).toBe('0 of 1');
    });

    it('sorts the rules by term', () => {
      stores.rules.rules.set([
        aLabelRule({ id: 1, term: 'wind' }),
        aLabelRule({ id: 2, term: 'Écologie' }),
        aLabelRule({ id: 3, term: 'climate' }),
      ]);
      mount();

      expect(titles('rules')).toEqual(['climate', 'Écologie', 'wind']);
    });

    it('names a story without a headline as the sidebar does', () => {
      stores.stories.stories.set([aFollowedStory({ headline: null })]);
      mount();

      expect(titles('stories')).toEqual([en.reader.followedStoryFallback]);
    });

    it('describes a rule by its kind and label', () => {
      stores.rules.rules.set([aLabelRule({ id: 5 })]);
      stores.labels.labels.set([]);
      mount();
      expect(description('rules', 5)).toBe('Words');

      stores.labels.labels.set([CLIMATE]);
      fixture.detectChanges();

      expect(description('rules', 5)).toBe('Words · Climate');
    });

    it('describes a rule by its kind alone when its label is gone', () => {
      stores.rules.rules.set([
        aLabelRule({ id: 5, kind: 'account', action: { type: 'label', labelId: 99 } }),
      ]);
      mount();

      expect(description('rules', 5)).toBe('Account');
    });

    it('describes a rule in the language switched to', () => {
      stores.rules.rules.set([aLabelRule({ id: 5 })]);
      mount();

      TestBed.inject(TranslocoService).setActiveLang('de');
      fixture.detectChanges();

      expect(description('rules', 5)).toBe('Wörter · Climate');
    });

    it('sends each switch to its own store', () => {
      stores.searches.savedSearches.set([savedSearch({ id: 1 })]);
      stores.stories.stories.set([aFollowedStory({ id: 2, includeInDigest: true })]);
      stores.rules.rules.set([aLabelRule({ id: 3 })]);
      mount();

      checkbox('searches', 1).click();
      checkbox('stories', 2).click();
      checkbox('rules', 3).click();

      expect(stores.searches.setIncludeInDigest.mock.calls).toEqual([[1, true]]);
      expect(stores.stories.setIncludeInDigest.mock.calls).toEqual([[2, false]]);
      expect(stores.rules.setIncludeInDigest.mock.calls).toEqual([[3, true]]);
    });

    it('says in each source how to get something to include', () => {
      mount();

      expect(textOf(section('searches'))).toContain(en.settings.emailDigest.empty.searches);
      expect(textOf(section('stories'))).toContain(en.settings.emailDigest.empty.stories);
      expect(textOf(section('rules'))).toContain(en.settings.emailDigest.empty.rules);
    });

    it('still lists searches and stories when the rules cannot be loaded', () => {
      stores.searches.savedSearches.set([savedSearch({ term: 'rust' })]);
      stores.stories.stories.set([aFollowedStory({ headline: 'Rail strike' })]);
      failFirstRulesLoad();
      mount();

      expect(titles('searches')).toEqual(['rust']);
      expect(titles('stories')).toEqual(['Rail strike']);
      expect(textOf(count('rules'))).toBe('Not loaded');
      expect(textOf(section('rules'))).toContain('Bad gateway');
    });

    it('keeps an open source open while the lists arrive', () => {
      stores.rules.hasLoaded.set(false);
      stores.labels.labels.set([]);
      mount();
      const rules = root().querySelectorAll('details')[2];
      rules.open = true;

      stores.rules.rules.set([aLabelRule()]);
      stores.rules.hasLoaded.set(true);
      stores.labels.labels.set([CLIMATE]);
      fixture.detectChanges();

      expect(section('rules')).toBe(rules);
      expect(rules.open).toBe(true);
    });
  });

  describe('the test mail', () => {
    it.each<[SourceKind, () => WritableSignal<boolean>]>([
      ['searches', () => stores.searches.hasLoaded],
      ['stories', () => stores.stories.hasLoaded],
      ['rules', () => stores.rules.hasLoaded],
    ])(
      'says nothing is included only once all three have loaded (%s last)',
      (_kind, arrivedSignal) => {
        const arrived = arrivedSignal();
        arrived.set(false);
        mount();
        expect(note()).toBeNull();
        expect(sendButton().disabled).toBe(true);

        arrived.set(true);
        fixture.detectChanges();

        expect(textOf(note())).toContain(en.settings.emailDigest.nothingIncluded);
        expect(sendButton().disabled).toBe(true);
      },
    );

    it('does not say nothing is included when the rules cannot be loaded', () => {
      failFirstRulesLoad();
      mount();

      expect(note()).toBeNull();
    });

    it('goes on saying nothing is included when a later load of the rules fails', () => {
      stores.rules.rules.set([aLabelRule()]);
      mount();
      expect(note()).not.toBeNull();

      stores.rules.loadError.set(BAD_GATEWAY);
      fixture.detectChanges();

      expect(note()).not.toBeNull();
    });

    it('can be sent with an included search when the rules cannot be loaded', () => {
      stores.searches.savedSearches.set([savedSearch({ includeInDigest: true })]);
      failFirstRulesLoad();
      mount();

      expect(sendButton().disabled).toBe(false);
    });

    it.each<[SourceKind, () => void]>([
      [
        'searches',
        () => stores.searches.savedSearches.set([savedSearch({ includeInDigest: true })]),
      ],
      ['stories', () => stores.stories.stories.set([aFollowedStory({ includeInDigest: true })])],
      ['rules', () => stores.rules.rules.set([aLabelRule({ includeInDigest: true })])],
    ])('can be sent once one of the %s is included', (_kind, include) => {
      include();
      mount();

      expect(note()).toBeNull();
      expect(sendButton().disabled).toBe(false);
    });

    it('counts no followed story as included while Trending is off', () => {
      stores.stories.stories.set([aFollowedStory({ includeInDigest: true })]);
      trendingEnabled.set(false);
      mount();

      expect(note()).not.toBeNull();
      expect(sendButton().disabled).toBe(true);
    });

    it('counts no mute rule as included', () => {
      stores.rules.rules.set([aRule({ includeInDigest: true })]);
      mount();

      expect(note()).not.toBeNull();
    });
  });

  it('loads its stores on mount', () => {
    mount();

    expect(stores.searches.reloadIfStale).toHaveBeenCalledTimes(1);
    expect(stores.stories.reloadIfStale).toHaveBeenCalledTimes(1);
    expect(stores.labels.reloadIfStale).toHaveBeenCalledTimes(1);
    expect(stores.rules.watch).toHaveBeenCalledTimes(1);
  });
});
