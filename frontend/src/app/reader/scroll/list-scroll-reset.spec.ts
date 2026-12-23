import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Location } from '@angular/common';
import { provideLocationMocks } from '@angular/common/testing';
import { DefaultUrlSerializer, NavigationStart, Router, provideRouter } from '@angular/router';
import { Subject } from 'rxjs';
import { ReaderLocationService } from '../../core/auth/reader-location.service';
import { ListOrderService } from '../list/list-order.service';
import { ListScrollMemory } from './list-scroll-memory';
import { ListScrollReset, ReaderPlace, forgetsPosition } from './list-scroll-reset';
import { Selection, trendingStorySelection } from '../query/query';
import { UnreadFilterService } from '../list/unread-filter.service';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';

const ALL: Selection = { kind: 'all', unread: false };
const TAG: Selection = { kind: 'tag', id: 5, unread: false };
const UNREAD_ALL: Selection = { ...ALL, unread: true };
const UNREAD_TAG: Selection = { ...TAG, unread: true };
const SEARCH: Selection = { kind: 'search', unread: false, term: 'angular' };

/** A plain list: what is shown is the list itself. */
const at = (list: Selection): ReaderPlace => ({ list, shown: list });

/** A search layered over a list, the way the URL keeps both (#542). */
const searching = (list: Selection, shown: Selection = SEARCH): ReaderPlace => ({ list, shown });

describe('forgetsPosition', () => {
  it('keeps the position on the first navigation it sees, which is a boot or a resume-reload', () => {
    expect(forgetsPosition(null, at(TAG), 'imperative')).toBe(false);
  });

  it('keeps the position on back and on forward', () => {
    expect(forgetsPosition(at(TAG), at(ALL), 'popstate')).toBe(false);
    expect(forgetsPosition(at(TAG), at(ALL), 'hashchange')).toBe(false);
  });

  it('forgets the position when a click names a different list', () => {
    expect(forgetsPosition(at(TAG), at(ALL), 'imperative')).toBe(true);
  });

  it('keeps the position when a click names the list already open', () => {
    // Mark-all-read and opening or closing an article navigate imperatively
    // without changing the list. They must not move the user.
    expect(forgetsPosition(at(TAG), at({ ...TAG }), 'imperative')).toBe(false);
  });

  describe('a search layered over a list (#579)', () => {
    it('forgets the position when a search starts', () => {
      expect(forgetsPosition(at(TAG), searching(TAG), 'imperative')).toBe(true);
    });

    it('forgets the position when the term changes', () => {
      const refined = searching(TAG, { ...SEARCH, term: 'angular signals' });

      expect(forgetsPosition(searching(TAG), refined, 'imperative')).toBe(true);
    });

    it('keeps the position when the search clears, because the list underneath is returned to', () => {
      expect(forgetsPosition(searching(TAG), at(TAG), 'imperative')).toBe(false);
    });

    it('forgets the position when results are left for another list', () => {
      expect(forgetsPosition(searching(TAG), at(ALL), 'imperative')).toBe(true);
    });

    it('keeps the position when an article opens on top of the results', () => {
      expect(forgetsPosition(searching(TAG), searching(TAG), 'imperative')).toBe(false);
    });
  });

  describe('a story layered over a list (#3060)', () => {
    const story = (id: number): ReaderPlace => ({
      list: TAG,
      shown: trendingStorySelection(id),
    });

    it('forgets the position when a click opens a story over the list', () => {
      expect(forgetsPosition(at(TAG), story(42), 'imperative')).toBe(true);
    });

    it('forgets the position when a click opens another story', () => {
      expect(forgetsPosition(story(42), story(43), 'imperative')).toBe(true);
    });

    it('keeps the position when an article opens or closes over the story', () => {
      expect(forgetsPosition(story(42), story(42), 'imperative')).toBe(false);
    });

    it('keeps the position when back returns to a story', () => {
      expect(forgetsPosition(at(TAG), story(42), 'popstate')).toBe(false);
    });
  });
});

describe('ListScrollReset', () => {
  let events: Subject<unknown>;
  let memory: { forget: jest.Mock };
  const serializer = new DefaultUrlSerializer();

  let currentUrl = '/';

  const navigate = (url: string, trigger: 'imperative' | 'popstate' = 'imperative'): void => {
    events.next(new NavigationStart(1, url, trigger));
    currentUrl = url;
  };

  beforeEach(() => {
    localStorage.clear();
    currentUrl = '/';
    events = new Subject<unknown>();
    memory = { forget: jest.fn() };
    TestBed.configureTestingModule({
      providers: [
        {
          provide: Router,
          useValue: {
            events,
            parseUrl: (url: string) => serializer.parse(url),
            get url() {
              return currentUrl;
            },
          },
        },
        { provide: ListScrollMemory, useValue: memory },
        provideAccountIdentity(),
      ],
    });
    TestBed.inject(ListScrollReset);
  });

  it('leaves the first list it sees alone', () => {
    navigate('/?tag=5');

    expect(memory.forget).not.toHaveBeenCalled();
  });

  it('forgets the list a click opens', () => {
    navigate('/?tag=5');
    navigate('/');

    expect(memory.forget).toHaveBeenCalledWith(ALL);
  });

  it('leaves back and forward alone', () => {
    navigate('/?tag=5');
    navigate('/', 'popstate');

    expect(memory.forget).not.toHaveBeenCalled();
  });

  it('leaves an entry-only URL change alone', () => {
    navigate('/?tag=5');
    navigate('/?tag=5&entry=12-some-title');

    expect(memory.forget).not.toHaveBeenCalled();
  });

  it('ignores a URL outside the reader, and does not treat it as the list left behind', () => {
    navigate('/?tag=5');
    navigate('/settings');
    navigate('/?tag=5');

    expect(memory.forget).not.toHaveBeenCalled();
  });

  // Settings destroys the reader shell. Remembering the list left behind is why
  // this is root-provided rather than started by the shell: a listener that died
  // with the shell would come back knowing nothing and restore instead of reset.
  it('forgets the list a click opens after a trip outside the reader', () => {
    navigate('/?tag=5');
    navigate('/settings');
    navigate('/');

    expect(memory.forget).toHaveBeenCalledWith(ALL);
  });

  it('forgets the unread list a click opens while the unread filter is on (#1126)', () => {
    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();
    navigate('/?tag=5');
    navigate('/');

    expect(memory.forget).toHaveBeenCalledWith(UNREAD_ALL);
    expect(memory.forget).not.toHaveBeenCalledWith(ALL);
  });

  it('forgets the list a flip of the unread filter shows', () => {
    navigate('/?tag=5');
    TestBed.tick();

    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();

    expect(memory.forget).toHaveBeenCalledWith(UNREAD_TAG);
  });

  it('forgets the list a flip of its order shows', () => {
    navigate('/?tag=5');
    TestBed.tick();

    TestBed.inject(ListOrderService).set({ kind: 'tag', id: 5, unread: false }, 'oldest');
    TestBed.tick();

    expect(memory.forget).toHaveBeenCalledWith({
      kind: 'tag',
      id: 5,
      unread: false,
      order: 'oldest',
    });
  });

  it('reads a flip of the unread filter as one flip, not also as one of the order', () => {
    navigate('/?tag=5');
    TestBed.tick();

    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();

    expect(memory.forget).toHaveBeenCalledTimes(1);
  });

  it('forgets the flipped list even before it has seen a navigation, as the shell starts it late', () => {
    currentUrl = '/?tag=5';

    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();

    expect(memory.forget).toHaveBeenCalledWith(UNREAD_TAG);
  });

  it('ignores a flip outside the reader', () => {
    currentUrl = '/settings';

    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();

    expect(memory.forget).not.toHaveBeenCalled();
  });

  it('does not read the starting value of the unread filter as a flip', () => {
    navigate('/?tag=5');
    TestBed.tick();

    expect(memory.forget).not.toHaveBeenCalled();
  });

  it('leaves the list open when an article opens after a flip', () => {
    navigate('/?tag=5');
    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();
    memory.forget.mockClear();

    navigate('/?tag=5&entry=12-some-title');

    expect(memory.forget).not.toHaveBeenCalled();
  });

  describe('on a saved-search path', () => {
    const SAVED: Selection = { kind: 'saved-search', id: 7, unread: false };

    it('forgets the saved search a click opens', () => {
      navigate('/?tag=5');
      navigate('/searches/saved/7-climate');

      expect(memory.forget).toHaveBeenCalledWith(SAVED);
    });

    it('forgets the saved search a flip of its order shows', () => {
      navigate('/searches/saved/7-climate');
      TestBed.tick();

      TestBed.inject(ListOrderService).set(SAVED, 'oldest');
      TestBed.tick();

      expect(memory.forget).toHaveBeenCalledWith({ ...SAVED, order: 'oldest' });
    });

    it('still ignores a path the reader does not own', () => {
      currentUrl = '/searches/saved';

      TestBed.inject(UnreadFilterService).set(true);
      TestBed.tick();

      expect(memory.forget).not.toHaveBeenCalled();
    });

    it('forgets the place of the story a flip of its order shows, not of the list beneath', () => {
      navigate('/?view=trending&window=day');
      navigate('/trending/stories/42?view=trending&window=day');
      TestBed.tick();
      memory.forget.mockClear();

      TestBed.inject(ListOrderService).set(trendingStorySelection(42), 'oldest');
      TestBed.tick();

      expect(memory.forget).toHaveBeenCalledTimes(1);
      expect(memory.forget).toHaveBeenCalledWith({
        ...trendingStorySelection(42),
        order: 'oldest',
      });
    });
  });

  describe('on a story path (#2128, #2329)', () => {
    it('keeps the place of the list a story opens over, as an article does', () => {
      navigate('/?view=trending&window=day');
      navigate('/trending/stories/42?view=trending&window=day');
      navigate('/?view=trending&window=day');

      expect(memory.forget).not.toHaveBeenCalledWith(expect.objectContaining({ kind: 'trending' }));
    });

    it('keeps the place of the saved search a story opens over (#3205)', () => {
      navigate('/searches/saved/7-climate');
      memory.forget.mockClear();

      navigate('/trending/stories/42?savedSearch=7-climate');
      navigate('/searches/saved/7-climate');

      expect(memory.forget).not.toHaveBeenCalledWith(
        expect.objectContaining({ kind: 'saved-search' }),
      );
    });

    it('forgets the place of a story the sidebar opens, so it starts at the top (#3060)', () => {
      navigate('/?tag=5');
      navigate('/trending/stories/42?tag=5');

      expect(memory.forget).toHaveBeenCalledWith(trendingStorySelection(42));
    });
  });

  it('stops listening once the injector is destroyed', () => {
    navigate('/?tag=5');
    TestBed.resetTestingModule();
    navigate('/');

    expect(memory.forget).not.toHaveBeenCalled();
  });
});

// The fake event stream above cannot prove that the real router labels a real
// back gesture 'popstate' and a real click 'imperative'. These drive the router
// itself, against the real sessionStorage-backed memory.
describe('ListScrollReset, driven by the real router', () => {
  let router: Router;
  let location: Location;
  let memory: ListScrollMemory;

  beforeEach(() => {
    sessionStorage.clear();
    localStorage.clear();
    TestBed.configureTestingModule({
      providers: [
        provideRouter([
          { path: '', children: [] },
          { path: 'settings', children: [{ path: 'preferences', children: [] }] },
        ]),
        provideLocationMocks(),
        provideAccountIdentity(),
      ],
    });
    router = TestBed.inject(Router);
    location = TestBed.inject(Location);
    memory = TestBed.inject(ListScrollMemory);
    TestBed.inject(ListScrollReset);
  });

  it('drops the offset of a list the user clicks', fakeAsync(() => {
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(ALL, 300);

    router.navigateByUrl('/');
    tick();

    expect(memory.read(ALL)).toBe(0);
  }));

  it('keeps the offset of a list the user goes back to', fakeAsync(() => {
    router.navigateByUrl('/');
    tick();
    memory.save(ALL, 300);
    router.navigateByUrl('/?tag=5');
    tick();

    location.back();
    tick();

    expect(memory.read(ALL)).toBe(300);
  }));

  it('keeps the offset when a click opens an article in the same list', fakeAsync(() => {
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(TAG, 300);

    router.navigateByUrl('/?tag=5&entry=12-some-title');
    tick();

    expect(memory.read(TAG)).toBe(300);
  }));

  it('keeps the offset of the list a search was started from (#579)', fakeAsync(() => {
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(TAG, 300);
    router.navigateByUrl('/?tag=5&q=angular');
    tick();

    router.navigateByUrl('/?tag=5');
    tick();

    expect(memory.read(TAG)).toBe(300);
  }));

  it('keeps the offset when settings returns through the saved reader URL', fakeAsync(() => {
    const readerLocation = TestBed.inject(ReaderLocationService);
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(TAG, 300);
    expect(readerLocation.savedReaderUrl()).toBe('/?tag=5');
    router.navigateByUrl('/settings/preferences');
    tick();

    router.navigateByUrl(readerLocation.savedReaderUrl());
    tick();

    expect(memory.read(TAG)).toBe(300);
  }));

  it('drops the offset of the unread list the user clicks while the filter is on (#1126)', fakeAsync(() => {
    TestBed.inject(UnreadFilterService).set(true);
    router.navigateByUrl('/');
    tick();
    memory.save(UNREAD_ALL, 3000);
    router.navigateByUrl('/?tag=5');
    tick();

    router.navigateByUrl('/');
    tick();

    expect(memory.read(UNREAD_ALL)).toBe(0);
  }));

  it('starts the list at the top when the unread filter flips', fakeAsync(() => {
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(TAG, 300);
    memory.save(UNREAD_TAG, 300);

    TestBed.inject(UnreadFilterService).set(true);
    TestBed.tick();

    expect(memory.read(UNREAD_TAG)).toBe(0);
    expect(memory.read(TAG)).toBe(300);
  }));

  it('drops the offset of a list clicked from inside search results (#579)', fakeAsync(() => {
    router.navigateByUrl('/?tag=5');
    tick();
    memory.save(ALL, 300);
    router.navigateByUrl('/?tag=5&q=angular');
    tick();

    router.navigateByUrl('/');
    tick();

    expect(memory.read(ALL)).toBe(0);
  }));
});
