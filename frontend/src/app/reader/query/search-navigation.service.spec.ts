import { TestBed } from '@angular/core/testing';
import { Router, convertToParamMap } from '@angular/router';
import { SearchNavigation } from './search-navigation.service';

describe('SearchNavigation', () => {
  let navigate: jest.Mock;

  function serviceOn(params: Record<string, string>): SearchNavigation {
    navigate = jest.fn().mockResolvedValue(true);
    TestBed.configureTestingModule({
      providers: [
        {
          provide: Router,
          useValue: {
            navigate,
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

  it('remembers the open entry when a search starts from an article', () => {
    serviceOn({ subscription: '5', entry: '12-title' }).searchFromArticle('only ');

    expect(navigatedQueryParams()).toEqual({
      q: 'only ',
      entry: null,
      link: null,
      fromEntry: '12-title',
      fromLink: null,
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
    });
  });

  it('keeps the way back while the search term changes', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title' }).search('other ');

    expect(navigatedQueryParams()).toEqual({ q: 'other ', entry: null, link: null });
  });

  it('reopens the article the search started from when the search closes', () => {
    serviceOn({ q: 'only ', fromEntry: '12-title' }).search('');

    expect(navigatedQueryParams()).toEqual({
      q: null,
      entry: '12-title',
      link: null,
      fromEntry: null,
      fromLink: null,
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
    });
  });

  it('returns to the bare list when a search typed into the box closes', () => {
    serviceOn({ q: 'only ', subscription: '5' }).search('');

    expect(navigatedQueryParams()).toEqual({ q: null, entry: null, link: null });
  });
});
