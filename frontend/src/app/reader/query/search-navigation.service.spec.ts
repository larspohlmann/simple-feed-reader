import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  Event,
  Navigation,
  NavigationExtras,
  NavigationStart,
  Router,
  convertToParamMap,
} from '@angular/router';
import { Subject } from 'rxjs';
import { EntriesStore } from '../state/entries.store';
import { SearchNavigation } from './search-navigation.service';

describe('SearchNavigation', () => {
  let navigate: jest.Mock;
  const currentNavigation = signal<Navigation | null>(null);
  const events = new Subject<Event>();
  const loading = signal(false);

  beforeEach(() => loading.set(false));

  function serviceOn(params: Record<string, string>): SearchNavigation {
    navigate = jest.fn().mockResolvedValue(true);
    TestBed.configureTestingModule({
      providers: [
        { provide: EntriesStore, useValue: { loading } },
        {
          provide: Router,
          useValue: {
            navigate,
            currentNavigation,
            events,
            routerState: { snapshot: { root: { queryParamMap: convertToParamMap(params) } } },
          },
        },
      ],
    });
    return TestBed.inject(SearchNavigation);
  }

  function navigatedQueryParams(): unknown {
    expect(navigate).toHaveBeenCalledWith(
      ['/'],
      expect.objectContaining({ queryParamsHandling: 'merge' }),
    );
    return navigate.mock.calls[0][1].queryParams;
  }

  /** Runs the navigation the service last asked for, with its extras, to its end. */
  function runNavigation(extras: NavigationExtras = navigate.mock.lastCall[1]): void {
    currentNavigation.set({ extras } as Navigation);
    events.next(new NavigationStart(1, '/'));
    currentNavigation.set(null);
  }

  describe('whether a search is being edited', () => {
    it('is, after the term of the search shown changes, until another navigation', () => {
      const searchNavigation = serviceOn({ q: 'only ' });
      searchNavigation.search('other ');
      runNavigation();

      expect(searchNavigation.editingSearch()).toBe(true);

      runNavigation({});
      expect(searchNavigation.editingSearch()).toBe(false);
    });

    it('is not when the term changes before the first result of a new search is in', () => {
      const searchNavigation = serviceOn({ q: 'ber' });
      loading.set(true);
      searchNavigation.search('berlin');
      runNavigation();

      expect(searchNavigation.editingSearch()).toBe(false);
    });

    it('still is when the term changes again before the edited search has loaded', () => {
      const searchNavigation = serviceOn({ q: 'only ' });
      searchNavigation.search('other ');
      runNavigation();
      loading.set(true);
      searchNavigation.search('another ');
      runNavigation();

      expect(searchNavigation.editingSearch()).toBe(true);
    });

    it('is not when the search field starts a search over another list', () => {
      const searchNavigation = serviceOn({ subscription: '5' });
      searchNavigation.search('other ');
      runNavigation();

      expect(searchNavigation.editingSearch()).toBe(false);
    });

    it('is not when a search starts from an article', () => {
      const searchNavigation = serviceOn({ q: 'only ', entry: '12-title' });
      searchNavigation.searchFromArticle('"a b"');
      runNavigation();

      expect(searchNavigation.editingSearch()).toBe(false);
    });
  });

  it('remembers the open entry when a search starts from an article', () => {
    serviceOn({ subscription: '5', entry: '12-title' }).searchFromArticle('only ');

    expect(navigatedQueryParams()).toEqual({
      q: 'only ',
      entry: null,
      link: null,
      fromEntry: '12-title',
      fromLink: null,
      savedSearch: null,
    });
  });

  it('remembers the open link page when a search starts from it', () => {
    serviceOn({ link: 'https://ex.test/a' }).searchFromArticle('"a b"');

    expect(navigatedQueryParams()).toEqual({
      q: '"a b"',
      entry: null,
      link: null,
      fromEntry: null,
      fromLink: 'https://ex.test/a',
      savedSearch: null,
    });
  });

  it('keeps the way back while the search term changes', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title' }).search('other ');

    expect(navigatedQueryParams()).toEqual({
      q: 'other ',
      entry: null,
      link: null,
      savedSearch: null,
    });
  });

  it('reopens the article the search started from when the search closes', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title' }).search('');

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: '12-title',
      link: null,
      fromEntry: null,
      fromLink: null,
      savedSearch: null,
    });
  });

  it('reopens the original article, not the open result, when the search closes', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title', entry: '99-result' }).search('');

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: '12-title',
      link: null,
      fromEntry: null,
      fromLink: null,
      savedSearch: null,
    });
  });

  it('closes the search to the article it started from, whichever result is open', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title', entry: '99-result' }).close();

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: '12-title',
      link: null,
      fromEntry: null,
      fromLink: null,
      savedSearch: null,
    });
  });

  it('reopens the link page the search started from when the search closes', () => {
    serviceOn({ q: 'only ', fromLink: 'https://ex.test/a' }).search('');

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: null,
      link: 'https://ex.test/a',
      fromEntry: null,
      fromLink: null,
      savedSearch: null,
    });
  });

  it('returns to the bare list when a search typed into the box closes', () => {
    serviceOn({ q: 'only ', subscription: '5' }).search('');

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: null,
      link: null,
      fromEntry: null,
      fromLink: null,
      savedSearch: null,
    });
  });
});
