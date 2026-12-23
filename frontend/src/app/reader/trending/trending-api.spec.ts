import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { aFollowedStoryWire, aStory } from '../../../testing/entry-testing';
import { ListPage } from '../state/list-page';
import { TrendingApi } from './trending-api';
import { FollowedStoriesResponseDto } from './trending.models';
import { TrendingBuiltAt } from './trending-built-at';

describe('TrendingApi (#2017)', () => {
  let api: TrendingApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(TrendingApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it("reads a window's stories as a list page with no further page", () => {
    let page: ListPage | undefined;
    api.page('week').subscribe((answer) => (page = answer));
    const request = ctrl.expectOne((each) => each.url === 'https://api.test/api/trending');
    expect(request.request.params.get('window')).toBe('week');
    request.flush({ window: 'week', builtAt: null, stories: [aStory({ id: 9 })] });

    expect(page).toEqual({ items: [aStory({ id: 9 })], nextCursor: null });
  });

  it("reads the 24h tab's story count from its own endpoint (#3075)", () => {
    let count: unknown;
    api.count().subscribe((answer) => (count = answer));
    const request = ctrl.expectOne((each) => each.url === 'https://api.test/api/trending/count');
    expect(request.request.params.keys()).toEqual([]);
    request.flush({ stories: 4 });

    expect(count).toEqual({ stories: 4 });
  });

  it("records when the window's stories were built (#2264)", () => {
    api.page('week').subscribe();
    ctrl
      .expectOne((each) => each.url === 'https://api.test/api/trending')
      .flush({ window: 'week', builtAt: '2026-11-16T07:00:00+00:00', stories: [] });

    expect(TestBed.inject(TrendingBuiltAt).at('week')).toBe('2026-11-16T07:00:00+00:00');
  });

  const answered = (method: string, url: string, body: unknown = null) => {
    const request = ctrl.expectOne(`https://api.test${url}`);
    expect([request.request.method, request.request.body]).toEqual([method, body]);
    request.flush(null, { status: 204, statusText: 'No Content' });
  };

  it('hides a story by its id (#2128)', () => {
    api.hideStory(12).subscribe();

    answered('POST', '/api/trending/hidden', { storyId: 12 });
  });

  it('takes a hide back by the story id (#3192)', () => {
    api.unhideStory(12).subscribe();

    answered('DELETE', '/api/trending/hidden/12');
  });

  it('follows a story by its id (#2128)', () => {
    api.follow(12).subscribe();

    answered('PUT', '/api/trending/stories/12/follow');
  });

  it('unfollows a story by its id (#2128)', () => {
    api.unfollow(12).subscribe();

    answered('DELETE', '/api/trending/stories/12/follow');
  });

  it('marks a story for the digest', () => {
    api.setStoryInDigest(3, true).subscribe();

    const request = ctrl.expectOne('https://api.test/api/trending/stories/3/follow');
    expect([request.request.method, request.request.body]).toEqual([
      'PATCH',
      { includeInDigest: true },
    ]);
    request.flush(null);
  });

  it('records that a followed story was opened (#2128)', () => {
    api.opened(12).subscribe();

    answered('POST', '/api/trending/stories/12/opened');
  });

  it("reads the reader's followed stories (#2128)", () => {
    const followed = {
      stories: [aFollowedStoryWire({ id: 3, unreadEntryIds: [8], newEntryIds: [8] })],
    };
    let answer: FollowedStoriesResponseDto | undefined;
    api.followed().subscribe((stories) => (answer = stories));
    const request = ctrl.expectOne('https://api.test/api/trending/followed');
    request.flush(followed);

    expect([request.request.method, answer]).toEqual(['GET', followed]);
  });

  it('reads the unread members of each story a window shows (#3104)', () => {
    const unread = { stories: [{ id: 3, unreadEntryIds: [31, 32] }] };
    let answer: unknown;
    api.unread('week').subscribe((stories) => (answer = stories));
    const request = ctrl.expectOne((each) => each.url === 'https://api.test/api/trending/unread');
    expect(request.request.params.get('window')).toBe('week');
    request.flush(unread);

    expect([request.request.method, answer]).toEqual(['GET', unread]);
  });
});
