import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router } from '@angular/router';
import { A_READER_TOKEN, aLinkCard } from '../../../testing/entry-testing';
import { LinkReaderNavigation, RoutedLinkReaderNavigation } from './link-reader-navigation.service';

describe('RoutedLinkReaderNavigation', () => {
  const navigate = jest.fn().mockResolvedValue(true);
  const route = {} as ActivatedRoute;
  let navigation: LinkReaderNavigation;

  beforeEach(() => {
    navigate.mockClear();
    TestBed.configureTestingModule({
      providers: [
        { provide: LinkReaderNavigation, useClass: RoutedLinkReaderNavigation },
        { provide: Router, useValue: { navigate } },
        { provide: ActivatedRoute, useValue: route },
      ],
    });
    navigation = TestBed.inject(LinkReaderNavigation);
  });

  const card = aLinkCard({ url: 'https://news.test/a' });
  const param = `${A_READER_TOKEN}~https://news.test/a`;

  it('layers the card over the open post', () => {
    navigation.layer(card);

    expect(navigate).toHaveBeenCalledWith([], {
      relativeTo: route,
      queryParams: { link: param },
      queryParamsHandling: 'merge',
    });
  });

  it('opens the card alone, dropping the post', () => {
    navigation.openAlone(card);

    expect(navigate).toHaveBeenCalledWith([], {
      relativeTo: route,
      queryParams: { link: param, entry: null },
      queryParamsHandling: 'merge',
    });
  });

  it('remembers each opened card by its URL', () => {
    const other = aLinkCard({ url: 'https://news.test/b' });

    navigation.layer(card);
    navigation.openAlone(other);

    expect(navigation.openedCard(card.url)).toBe(card);
    expect(navigation.openedCard(other.url)).toBe(other);
    expect(navigation.openedCard('https://news.test/unopened')).toBeNull();
  });

  it('closes the card', () => {
    navigation.close();

    expect(navigate).toHaveBeenCalledWith([], {
      relativeTo: route,
      queryParams: { link: null },
      queryParamsHandling: 'merge',
    });
  });
});
