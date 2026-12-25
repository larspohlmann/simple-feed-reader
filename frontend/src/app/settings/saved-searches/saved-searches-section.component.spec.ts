import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import {
  DigestAvailability,
  DigestAvailabilityService,
} from '../../core/preferences/digest-availability.service';
import { savedSearch } from '../../../testing/saved-search-testing';
import { SavedSearchDto } from '../../reader/models';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { SavedSearchesSectionComponent } from './saved-searches-section.component';
import en from '../../../../public/i18n/en.json';

interface SavedSearchesStoreStub {
  savedSearches: WritableSignal<readonly SavedSearchDto[]>;
  hasLoaded: WritableSignal<boolean>;
  reloadIfStale: jest.Mock;
  setIncludeInDigest: jest.Mock;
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
      reloadIfStale: jest.fn(),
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
      savedSearch({ id: 1, term: 'kubernetes', includeInDigest: true }),
      savedSearch({ id: 2, term: 'rust', includeInDigest: false }),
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
    const fixture = mount([savedSearch({ id: 7, term: 'rust', includeInDigest: false })]);
    const toggle = (fixture.nativeElement as HTMLElement).querySelector(
      'app-toggle input[type="checkbox"]',
    ) as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(searchesStub.setIncludeInDigest).toHaveBeenCalledWith(7, true);
  });

  it('loads the store on mount', () => {
    mount([]);

    expect(searchesStub.reloadIfStale).toHaveBeenCalledTimes(1);
  });

  it('explains that mail is off and offers no toggle or link', () => {
    const element = mount([savedSearch()], 'mailDisabled').nativeElement as HTMLElement;

    expect(element.textContent).toContain(en.settings.emailDigest.mailDisabled);
    expect(element.querySelector('app-toggle')).toBeNull();
    expect(element.querySelector('a')).toBeNull();
  });

  it('explains an unverified address and links to the Email page', () => {
    const element = mount([savedSearch()], 'unverified').nativeElement as HTMLElement;

    expect(element.textContent).toContain(en.settings.emailDigest.unverified);
    expect(element.querySelector('app-toggle')).toBeNull();
    expect(element.querySelector('a')?.getAttribute('href')).toBe('/settings/email');
  });
});
