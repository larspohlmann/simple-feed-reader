import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import {
  DigestAvailability,
  DigestAvailabilityService,
} from '../../core/preferences/digest-availability.service';
import { SavedSearchDto } from '../../reader/models';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { SavedSearchesSectionComponent } from './saved-searches-section.component';
import en from '../../../../public/i18n/en.json';

interface SavedSearchesStoreStub {
  savedSearches: WritableSignal<readonly SavedSearchDto[]>;
  hasLoaded: WritableSignal<boolean>;
  load: jest.Mock;
  setIncludeInDigest: jest.Mock;
}

function search(overrides: Partial<SavedSearchDto> = {}): SavedSearchDto {
  return {
    id: 1,
    slug: '1-kubernetes',
    term: 'kubernetes',
    wholeWord: false,
    phrase: false,
    position: 0,
    unreadCount: 0,
    memberCount: 0,
    includeInDigest: false,
    ...overrides,
  };
}

describe('SavedSearchesSectionComponent', () => {
  let searchesStub: SavedSearchesStoreStub;

  function mount(
    searches: readonly SavedSearchDto[] = [],
    availability: DigestAvailability = 'ready',
    hasLoaded = true,
  ) {
    TestBed.resetTestingModule();
    searchesStub = {
      savedSearches: signal(searches),
      hasLoaded: signal(hasLoaded),
      load: jest.fn(),
      setIncludeInDigest: jest.fn(),
    };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideRouter([]),
        { provide: SavedSearchesStore, useValue: searchesStub },
        { provide: DigestAvailabilityService, useValue: { state: signal(availability) } },
      ],
    });
    const fixture = TestBed.createComponent(SavedSearchesSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('shows the empty state when the user has no saved searches', () => {
    const element = mount([]).nativeElement as HTMLElement;

    expect(element.textContent).toContain(en.settings.savedSearches.empty);
  });

  it('shows no empty state before the first load has answered', () => {
    const element = mount([], 'ready', false).nativeElement as HTMLElement;

    expect(element.textContent).not.toContain(en.settings.savedSearches.empty);
  });

  it('lists each saved search with a toggle bound to includeInDigest', () => {
    const element = mount([
      search({ id: 1, term: 'kubernetes', includeInDigest: true }),
      search({ id: 2, term: 'rust', includeInDigest: false }),
    ]).nativeElement as HTMLElement;

    expect(element.textContent).toContain('kubernetes');
    expect(element.textContent).toContain('rust');
    const toggles = Array.from(
      element.querySelectorAll('app-toggle input[type="checkbox"]'),
    ) as HTMLInputElement[];
    expect(toggles.length).toBe(2);
    expect(toggles[0].checked).toBe(true);
    expect(toggles[1].checked).toBe(false);
    expect(element.querySelector('#digest-search-2')).not.toBeNull();
  });

  it('writes a toggle through setIncludeInDigest', () => {
    const fixture = mount([search({ id: 7, term: 'rust', includeInDigest: false })]);
    const toggle = (fixture.nativeElement as HTMLElement).querySelector(
      'app-toggle input[type="checkbox"]',
    ) as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(searchesStub.setIncludeInDigest).toHaveBeenCalledWith(7, true);
  });

  it('loads the store on mount', () => {
    mount([]);

    expect(searchesStub.load).toHaveBeenCalledTimes(1);
  });

  it('explains that mail is off and offers no toggle or link', () => {
    const element = mount([search()], 'mailDisabled').nativeElement as HTMLElement;

    expect(element.textContent).toContain(en.settings.email.mailDisabled);
    expect(element.querySelector('app-toggle')).toBeNull();
    expect(element.querySelector('a')).toBeNull();
  });

  it('explains an unverified address and links to the Email page', () => {
    const element = mount([search()], 'unverified').nativeElement as HTMLElement;

    expect(element.textContent).toContain(en.settings.email.unverified);
    expect(element.querySelector('app-toggle')).toBeNull();
    expect(element.querySelector('a')?.getAttribute('href')).toBe('/settings/email');
  });
});
