import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { savedSearch } from '../../../../testing/saved-search-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { LayoutService } from '../../layout.service';
import { SavedSearchDto } from '../../models';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { OrganiseFolders } from './organise-folders.service';
import { DigestRow, SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarSavedSearchesComponent } from './sidebar-saved-searches.component';

const search = (id: number, over: Partial<SavedSearchDto> = {}): SavedSearchDto =>
  savedSearch({ id, term: `Term ${id}`, slug: `${id}-term`, ...over });

const eightUnread = Array.from({ length: 8 }, (_, index) => search(index + 1, { unreadCount: 3 }));

describe('SidebarSavedSearchesComponent while organising (#3257)', () => {
  const setIncludeInDigest = jest.fn();
  const openDigestRowSheet = jest.fn<void, [DigestRow]>();

  function mount(savedSearches: SavedSearchDto[]): ComponentFixture<SidebarSavedSearchesComponent> {
    TestBed.configureTestingModule({
      imports: [SidebarSavedSearchesComponent, provideTranslocoTesting()],
      providers: [
        OrganiseFolders,
        provideRouter([{ path: '**', children: [] }]),
        { provide: SavedSearchesStore, useValue: { setIncludeInDigest } },
        {
          provide: SidebarRowActions,
          useValue: { menuFor: signal(null), openDigestRowSheet },
        },
        { provide: LayoutService, useValue: { isCoarse: signal(true) } },
      ],
    });
    const fixture = TestBed.createComponent(SidebarSavedSearchesComponent);
    fixture.componentRef.setInput('savedSearches', savedSearches);
    fixture.componentRef.setInput('digestOn', true);
    fixture.detectChanges();
    return fixture;
  }

  const organise = (fixture: ComponentFixture<unknown>, organising: boolean): void => {
    fixture.componentRef.setInput('organising', organising);
    fixture.detectChanges();
  };
  const mountOrganising = (
    savedSearches: SavedSearchDto[],
  ): ComponentFixture<SidebarSavedSearchesComponent> => {
    const fixture = mount(savedSearches);
    organise(fixture, true);
    return fixture;
  };
  const root = (fixture: ComponentFixture<unknown>): HTMLElement => fixture.nativeElement;
  const click = (fixture: ComponentFixture<unknown>, selector: string): void => {
    root(fixture).querySelector<HTMLElement>(selector)!.click();
    fixture.detectChanges();
  };
  const terms = (fixture: ComponentFixture<unknown>): string[] =>
    [...root(fixture).querySelectorAll('.savedsearch-item .name')].map(
      (name) => name.textContent?.trim() ?? '',
    );

  beforeEach(() => jest.clearAllMocks());

  it('starts collapsed under a button title while organising', () => {
    const fixture = mountOrganising([search(1)]);
    const title = root(fixture).querySelector('.section-link')!;

    expect(terms(fixture)).toEqual([]);
    expect(title.tagName).toBe('BUTTON');
    expect(title.textContent).toContain('Saved searches');
    expect(title.getAttribute('aria-expanded')).toBe('false');

    click(fixture, '.section-link');
    expect(terms(fixture)).toEqual(['Term 1']);

    click(fixture, '.chevzone');
    expect(terms(fixture)).toEqual([]);
  });

  it('lists every row, with no link, count, highlight or Show more while organising', () => {
    const fixture = mountOrganising(eightUnread);
    fixture.componentRef.setInput('activeSavedSearchId', 2);
    fixture.componentRef.setInput('combinedActive', true);
    click(fixture, '.chevzone');

    expect(terms(fixture)).toHaveLength(8);
    expect(
      root(fixture).querySelector(
        'a, .count, .section-count, .active, .current, app-sidebar-show-more, app-sidebar-row-menu',
      ),
    ).toBeNull();
  });

  it('keeps the whole-word and phrase pills while organising', () => {
    const fixture = mountOrganising([search(1, { wholeWord: true, phrase: true })]);
    click(fixture, '.chevzone');

    expect(root(fixture).querySelector('.whole-word-badge')).not.toBeNull();
    expect(root(fixture).querySelector('.phrase-badge')).not.toBeNull();
  });

  it('marks the included rows with the envelope while organising, and none with the digest off', () => {
    const fixture = mountOrganising([search(1), search(2, { includeInDigest: true })]);
    click(fixture, '.chevzone');

    const marked = [...root(fixture).querySelectorAll('.savedsearch-item')]
      .filter((row) => row.querySelector('app-digest-marker') !== null)
      .map((row) => row.querySelector('.name')?.textContent?.trim());
    expect(marked).toEqual(['Term 2']);

    fixture.componentRef.setInput('digestOn', false);
    fixture.detectChanges();
    expect(root(fixture).querySelector('app-digest-marker')).toBeNull();
  });

  it('opens the sheet of a row from its ⋯', () => {
    const fixture = mountOrganising([search(4, { unreadCount: 3 }), search(5)]);
    const removed: number[] = [];
    fixture.componentInstance.removeSavedSearch.subscribe((id) => removed.push(id));
    click(fixture, '.chevzone');

    const dots = root(fixture).querySelector('.savedsearch-item .dots')!;
    expect(dots.getAttribute('aria-label')).toBe('Manage Term 4');
    expect(dots.getAttribute('aria-haspopup')).toBe('dialog');
    click(fixture, '.savedsearch-item .dots');

    const [row] = openDigestRowSheet.mock.calls[0];
    expect(row).toMatchObject({
      title: 'Term 4',
      digestOn: true,
      removeLabel: 'Remove saved search',
    });
    expect(row.isIncluded()).toBe(false);
    fixture.componentRef.setInput('savedSearches', [
      search(4, { includeInDigest: true }),
      search(5, { unreadCount: 3 }),
    ]);
    expect(row.isIncluded()).toBe(true);

    row.setIncluded(true);
    expect(setIncludeInDigest).toHaveBeenCalledWith(4, true);

    expect(removed).toEqual([]);
    row.remove();
    expect(removed).toEqual([4]);
  });

  it('leaves the check of an open sheet as it is when its row goes', () => {
    const fixture = mountOrganising([search(4, { includeInDigest: true })]);
    click(fixture, '.chevzone');
    click(fixture, '.savedsearch-item .dots');

    fixture.componentRef.setInput('savedSearches', [search(5)]);

    expect(openDigestRowSheet.mock.calls[0][0].isIncluded()).toBe(true);
  });

  it('keeps the drawer folder as it was after organising', () => {
    const fixture = mount(eightUnread);
    click(fixture, '.chevzone');
    click(fixture, '.show-more');
    expect(terms(fixture)).toHaveLength(8);

    organise(fixture, true);
    expect(terms(fixture)).toEqual([]);
    click(fixture, '.chevzone');

    organise(fixture, false);
    expect(terms(fixture)).toHaveLength(8);

    click(fixture, '.chevzone');
    organise(fixture, true);
    expect(terms(fixture)).toHaveLength(8);
    organise(fixture, false);
    expect(terms(fixture)).toEqual([]);
  });
});
