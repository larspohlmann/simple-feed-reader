import { Component, Signal, WritableSignal, signal } from '@angular/core';
import { ArticleSummaryApi } from '../summary/article-summary-api';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../../../core/summary-availability.service';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { By } from '@angular/platform-browser';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { of, Subject, throwError } from 'rxjs';
import { HttpErrorResponse } from '@angular/common/http';
import { ReaderViewComponent } from './reader-view.component';
import { ArticleGestures } from '../article-layer/article-gestures.service';
import { ArticleLayerComponent } from '../article-layer/article-layer.component';
import { ReaderContentService } from '../content/reader-content.service';
import { EntryBodyService, EntryBodyState } from '../content/entry-body.service';
import { articleScrollKey } from '../../scroll/list-scroll-memory';
import { entryPageKey } from '../reading/article-page-key';
import { EntryArticlePage } from './entry-article-page';
import {
  ArticleSiteDto,
  ChapterDto,
  EntryDto,
  ReaderContent,
  SubscriptionDto,
  TranscriptDto,
} from '../../models';
import { aReaderArticle, aReaderFailure } from '../../../../testing/reader-content-testing';
import { ReaderModeService } from '../content/reader-mode.service';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { ListAutoplayService } from '../../../core/preferences/list-autoplay.service';
import { AudioPlayerService } from '../../audio-player.service';
import { NO_EMBED_DETAILS } from '../../../../testing/embed-details-testing';
import { CommentsService, CommentsState } from '../entry-comments/comments.service';
import { SocialCountsService, SocialCountsState } from '../social-counts/social-counts.service';
import { ImageProxyService, ProxyOutcome } from '../../../shared/proxied-image/image-proxy.service';
import { IconComponent } from '../../../shared/icon/icon.component';
import { EntryStateActions } from '../../shell/entry-state-actions.service';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { LabelMenu } from '../../labels/label-menu.service';
import { PreviewProgress } from '../../link-card/preview-progress';
import { aThreadPost } from '../../../../testing/thread-testing';
import { aLinkCard, aQuotedPost, anEntry, anEntryComment } from '../../../../testing/entry-testing';
import {
  MockResizeObserver,
  fireResizeOf,
  installMockResizeObserver,
  resizeTo,
} from '../../../../testing/resize-observer-testing';
import {
  layOutElements,
  scrollerOf,
  spyOnSpringJump,
  stubCssEscape,
  trackScrollTop,
} from '../../../../testing/scroll-testing';
import {
  longArticleHtml,
  provideInertUrlOpener,
  settleContent,
} from '../../../../testing/article-page-testing';
import {
  MockIntersectionObserver,
  installMockIntersectionObserver,
  restoreIntersectionObserver,
} from '../../../../testing/intersection-observer-testing';
import { EntryMediumDto } from '../../entry-medium';
import { PostMediaComponent } from '../../media/post-media/post-media.component';
import { EntryCommentDto } from '../../entry-comment';
import { authorlessHomePost, holdUnrenamedHome } from '../../../../testing/unrenamed-home-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import {
  aMastodonAccount,
  provideSocialAccounts,
} from '../../../../testing/social-accounts-testing';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { ReaderApi } from '../../reader-api';
import { RelatedArticlesApi } from '../related-articles/related-articles-api';
import { provideNoRelatedTrail } from '../../../../testing/related-articles-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { ArticlePageComponent } from '../article-page/article-page.component';
import { SubscriptionRows } from '../../state/subscription-rows';
import { RefreshActions } from '../../shell/refresh-actions.service';
import { aSubscription } from '../../../../testing/subscription-testing';
import { quoteOf, selectContents } from '../../../../testing/article-selection-testing';
import { RelatedArticlesPage } from '../related-articles/related-articles.models';

const entryActions = {
  favorite: jest.fn(),
  keep: jest.fn(),
  toggleRead: jest.fn(),
  open: jest.fn(),
  like: jest.fn(),
};

beforeEach(() => {
  Object.values(entryActions).forEach((spy) => spy.mockReset());
});

/** A controllable double for the real, HTTP-backed store: `entry-body.service.spec.ts`
 *  covers caching/dedup/eviction; this file only needs to drive what the view renders. */
class FakeEntryBodyService {
  private readonly states = new Map<number, WritableSignal<EntryBodyState>>();
  private readonly defaults = new Map<number, string | null>();
  readonly retriedIds: number[] = [];

  body(id: number): Signal<EntryBodyState> {
    return this.stateFor(id).asReadonly();
  }

  seed(id: number, html: string | null, chapters: ChapterDto[] = []): void {
    this.stateFor(id).set({
      status: 'ok',
      html,
      chapters,
      transcript: null,
      summary: null,
      articleSite: null,
    });
  }

  seedSite(id: number, articleSite: ArticleSiteDto): void {
    this.stateFor(id).set({
      status: 'ok',
      html: DEFAULT_BODY,
      chapters: [],
      transcript: null,
      summary: null,
      articleSite,
    });
  }

  seedTranscript(id: number, html: string, transcript: TranscriptDto): void {
    this.seedEpisode(id, html, { chapters: [], transcript });
  }

  seedEpisode(
    id: number,
    html: string,
    text: { chapters: ChapterDto[]; transcript: TranscriptDto },
  ): void {
    this.stateFor(id).set({ status: 'ok', html, ...text, summary: null, articleSite: null });
  }

  retry(id: number): void {
    this.retriedIds.push(id);
    this.stateFor(id).set({
      status: 'ok',
      html: 'RETRIED',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  }

  /** What `body(id)` answers before anything else sets it — the stand-in for
   *  the real store's first fetch landing. */
  setDefault(id: number, html: string | null): void {
    this.defaults.set(id, html);
  }

  setLoading(id: number): void {
    this.stateFor(id).set({ status: 'loading' });
  }

  setError(id: number): void {
    this.stateFor(id).set({ status: 'error' });
  }

  private stateFor(id: number): WritableSignal<EntryBodyState> {
    let state = this.states.get(id);
    if (!state) {
      state = signal<EntryBodyState>({
        status: 'ok',
        html: this.defaults.get(id) ?? null,
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
      this.states.set(id, state);
    }
    return state;
  }
}

/** What the body store answers for entry 1 by default (see `beforeEach` below),
 *  so most of these presentational tests need no body-store setup of their own. */
const gestures = (fixture: ComponentFixture<ReaderViewComponent>): ArticleGestures =>
  fixture.debugElement.query(By.directive(ArticleLayerComponent)).injector.get(ArticleGestures);

const DEFAULT_BODY = '<p>Body</p><a href="https://ext.test/z">link</a>';

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    title: 'Deep dive',
    url: 'https://x/1',
    author: 'Ada',
    publishedAt: '2026-07-22T11:00:00Z',
    source: 'Ars',
    ...over,
  });

/** An entry whose feed body is `html`, for tests that care what the original
 *  view renders — the feed-mode analogue of passing `contentHtml` directly. */
function entryWithBody(html: string | null, over: Partial<EntryDto> = {}): EntryDto {
  const built = entry(over);
  fakeBody.setDefault(built.id, html);
  return built;
}

/** Mounts the view only while an entry is open, as the reader shell does. */
@Component({
  imports: [ReaderViewComponent],
  template: `@if (entry(); as open) {
    <app-reader-view [entry]="open" />
  }`,
})
class OpenEntryHost {
  readonly entry = signal<EntryDto | null>(null);
}

let loadMock: jest.Mock;
let reloadMock: jest.Mock;
let relatedArticlesMock: jest.Mock;
let fakeBody: FakeEntryBodyService;
const discoverFeeds = jest.fn();

function mount(testEntry: EntryDto) {
  const fixture = TestBed.createComponent(ReaderViewComponent);
  fixture.componentRef.setInput('entry', testEntry);
  fixture.detectChanges();
  return fixture;
}

const loadedReplies = (comments: EntryCommentDto[]): CommentsState => ({
  status: 'ok',
  comments,
  omitted: 0,
  fetchedAt: '2026-09-24T12:00:00Z',
  loadedAt: 0,
});

function stubComments(state: Signal<CommentsState>): void {
  TestBed.overrideProvider(CommentsService, {
    useValue: { state: () => state, load: jest.fn(), reload: jest.fn() },
  });
}

describe('ReaderViewComponent', () => {
  let imageProxy: { recover: jest.Mock<Promise<ProxyOutcome>, [HTMLImageElement]> };

  afterEach(() => jest.restoreAllMocks());

  beforeEach(() => {
    imageProxy = { recover: jest.fn().mockResolvedValue('failed') };
    localStorage.clear();
    sessionStorage.clear();
    installMockResizeObserver();
    // Default: extraction fails so the existing presentational tests keep
    // asserting against the feed's own content. Reader-specific tests override.
    loadMock = jest.fn(() => of<ReaderContent>(aReaderFailure()));
    reloadMock = jest.fn(() => of<ReaderContent>(aReaderArticle()));
    relatedArticlesMock = jest.fn(() =>
      of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 0, story: null }),
    );
    discoverFeeds.mockReset();
    fakeBody = new FakeEntryBodyService();
    fakeBody.setDefault(1, DEFAULT_BODY);
    TestBed.configureTestingModule({
      imports: [ReaderViewComponent, provideTranslocoTesting()],
      providers: [
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        { provide: EntryStateActions, useValue: { share: jest.fn() } },
        provideRouter([]),
        { provide: LinkReaderNavigation, useValue: { layer: jest.fn() } },
        { provide: ReaderContentService, useValue: { load: loadMock, reload: reloadMock } },
        { provide: RelatedArticlesApi, useValue: { page: relatedArticlesMock } },
        provideNoRelatedTrail(),
        provideInertUrlOpener(),
        { provide: ReaderApi, useValue: {} },
        { provide: EntryBodyService, useValue: fakeBody },
        { provide: ArticleSummaryApi, useValue: { generate: jest.fn() } },
        { provide: RefreshActions, useValue: { discoverFeeds } },
        {
          provide: SummaryAvailabilityService,
          useValue: { summaries: signal(NO_SUMMARY_AVAILABILITY).asReadonly(), apply: jest.fn() },
        },
        { provide: ImageProxyService, useValue: imageProxy },
        NO_EMBED_DETAILS,
        { provide: PreviewProgress, useValue: { isLoading: () => true } },
        { provide: ListAutoplayService, useValue: { enabled: signal(false) } },
        {
          provide: ArticlePostActions,
          useValue: { reply: jest.fn(), quote: jest.fn(), delete: jest.fn() },
        },
        provideSocialAccounts(),
        {
          provide: CommentsService,
          useValue: { state: () => signal<CommentsState>({ status: 'idle' }), load: jest.fn() },
        },
        {
          provide: SocialCountsService,
          useValue: { state: () => signal<SocialCountsState>({ status: 'idle' }), load: jest.fn() },
        },
      ],
    });
  });

  describe('the back button label (#2919)', () => {
    const backLabel = (fixture: ComponentFixture<ReaderViewComponent>) =>
      (fixture.nativeElement as HTMLElement)
        .querySelector('button.close')!
        .getAttribute('aria-label');

    it('names the list it returns to', () => {
      expect(backLabel(mount(entry()))).toBe('Back to list');
    });

    it('names the article it returns to after a related jump', () => {
      const fixture = mount(entry());

      fixture.componentRef.setInput('returnsTo', 'article');
      fixture.detectChanges();

      expect(backLabel(fixture)).toBe('Back to article');
    });
  });

  describe('the summary link (#2894)', () => {
    const LONG_BODY = `<p>${Array.from({ length: 250 }, (_, index) => `word${index}`).join(' ')}</p>`;

    beforeEach(() =>
      TestBed.overrideProvider(SummaryAvailabilityService, {
        useValue: {
          summaries: signal({ available: true, model: 'Mistral Small' }).asReadonly(),
          apply: jest.fn(),
        },
      }),
    );

    it('puts the summary link in the action row after the entry actions', () => {
      const element = mount(entryWithBody(LONG_BODY)).nativeElement as HTMLElement;

      const actions = element.querySelector('.actions app-entry-actions')!;
      const link = element.querySelector('.actions app-summary-link')!;
      expect(link.querySelector('.summary-link')).not.toBeNull();
      expect(actions.parentElement).toBe(link.parentElement);
      expect(actions.nextElementSibling).toBe(link);
    });

    it('starts the summary in the card of the same page', () => {
      TestBed.overrideProvider(ArticleSummaryApi, {
        useValue: { generate: jest.fn(() => new Subject()) },
      });
      const fixture = mount(entryWithBody(LONG_BODY));
      const element = fixture.nativeElement as HTMLElement;

      element.querySelector<HTMLButtonElement>('.actions .summary-link')!.click();
      fixture.detectChanges();

      expect(element.querySelector('app-article-summary .card[aria-busy="true"]')).not.toBeNull();
      expect(element.querySelector('.summary-link')).toBeNull();
    });
  });

  it('shows the labels of an entry that is neither favourite nor kept in the head line (#3215)', () => {
    const labels = [{ id: 3, name: 'Work', color: null, icon: null }];
    const element = mount(entry({ labels })).nativeElement as HTMLElement;

    expect(element.querySelector('.head-line a.pill.label')?.textContent?.trim()).toContain('Work');
  });

  describe('the vote pill in the head line (#2217)', () => {
    it('movesAVotablePillIntoTheActionRow', () => {
      const fixture = mount(entryWithBody('<p>x</p>', { score: 5, myVote: 1 }));

      expect(fixture.nativeElement.querySelector('.head-line app-vote-pill')).toBeNull();
      const up = fixture.nativeElement.querySelector(
        'app-social-counts-row button[aria-label="Upvote"]',
      );
      expect(up?.getAttribute('aria-pressed')).toBe('true');
    });

    it('sits before the tag pills when the entry has a score', () => {
      const fixture = mount(entryWithBody('<p>x</p>', { score: 463 }));
      const line = fixture.nativeElement.querySelector('.head-line') as HTMLElement;
      const pill = line.querySelector('app-vote-pill') as HTMLElement;
      const tags = line.querySelector('app-entry-pills') as HTMLElement;
      expect(pill.compareDocumentPosition(tags) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('renders a score of zero', () => {
      const fixture = mount(entryWithBody('<p>x</p>', { score: 0 }));
      expect(fixture.nativeElement.querySelector('app-vote-pill')).not.toBeNull();
    });

    it('is absent without a score', () => {
      const fixture = mount(entryWithBody('<p>x</p>', { score: null }));
      expect(fixture.nativeElement.querySelector('app-vote-pill')).toBeNull();
    });

    describe('the reply button before the pill (#2218, #2309)', () => {
      const lemmyAccount = (status: 'connected' | 'needs_reconnect') =>
        TestBed.overrideProvider(
          SubscriptionsStore,
          provideSocialAccounts([
            {
              id: 1,
              network: 'lemmy',
              handle: '@ann@lemmy.example',
              status,
              serviceUrl: 'https://lemmy.example',
            },
          ]),
        );
      const replyButton = (fixture: ComponentFixture<ReaderViewComponent>) =>
        fixture.nativeElement.querySelector(
          'app-social-counts-row button.reply',
        ) as HTMLButtonElement | null;

      it('offersReplyToTheLemmyPost', () => {
        lemmyAccount('connected');
        const fixture = mount(entryWithBody('<p>x</p>', { id: 7, score: 5, myVote: 0 }));
        const button = replyButton(fixture)!;
        const pill = fixture.nativeElement.querySelector(
          'app-social-counts-row app-vote-pill',
        ) as HTMLElement;

        expect(button.textContent).toContain('Add comment');
        expect(
          button.compareDocumentPosition(pill) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        button.click();
        expect(TestBed.inject(ArticlePostActions).reply).toHaveBeenCalledWith(
          expect.objectContaining({ id: 7 }),
          'lemmy',
          null,
        );
      });

      it('offersNoReplyWithoutAConnectedAccount', () => {
        lemmyAccount('needs_reconnect');
        const fixture = mount(entryWithBody('<p>x</p>', { score: 5, myVote: 0 }));

        expect(replyButton(fixture)).toBeNull();
      });

      it('offersNoReplyOnAPostWithoutAVote', () => {
        lemmyAccount('connected');
        const fixture = mount(entryWithBody('<p>x</p>', { score: 5, myVote: null }));

        expect(replyButton(fixture)).toBeNull();
      });
    });
  });

  describe('reading focus setting', () => {
    let restoreLayout: () => void;
    beforeEach(() => {
      localStorage.setItem('sfr.readingFocus', 'true');
      restoreLayout = layOutElements();
    });
    afterEach(() => restoreLayout());

    it('clears dimming from the open article when disabled', async () => {
      const fixture = mount(entryWithBody('<p>First</p><p>Second</p>'));
      await Promise.resolve();
      fixture.detectChanges();
      const blocks = Array.from(
        (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>('.content > *'),
      );
      for (const block of blocks) block.style.opacity = '0.28';

      TestBed.inject(ReadingFocusService).setEnabled(false);
      fixture.detectChanges();

      expect(blocks.map((block) => block.style.opacity)).toEqual(['', '']);
    });

    it('restores dimming in the open article when enabled again', async () => {
      const readingFocus = TestBed.inject(ReadingFocusService);
      readingFocus.setEnabled(false);
      const fixture = mount(entryWithBody('<p>First</p><p>Second</p>'));
      await Promise.resolve();
      fixture.detectChanges();
      const blocks = Array.from(
        (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>('.content > *'),
      );
      expect(blocks.map((block) => block.style.opacity)).toEqual(['', '']);

      readingFocus.setEnabled(true);
      fixture.detectChanges();
      await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));

      expect(blocks.map((block) => block.style.opacity)).not.toContain('');
    });
  });

  it('renders title, meta, content and decorates external links', async () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.title')!.textContent).toContain('Deep dive');
    expect(element.querySelector('.meta')!.textContent).toContain('Ars');
    expect(element.querySelector('.content')!.textContent).toContain('Body');
    await Promise.resolve(); // link decoration runs in a microtask
    const link = element.querySelector('.content a') as HTMLAnchorElement;
    expect(link.target).toBe('_blank');
    expect(link.rel).toContain('noopener');
  });

  it('opens a Mastodon post on the reader’s own instance', () => {
    TestBed.overrideProvider(
      SubscriptionsStore,
      provideSocialAccounts([aMastodonAccount('https://home.test')]),
    );
    const fixture = mount(
      entry({
        url: 'https://mastodon.social/@Gargron/1',
        social: {
          network: 'mastodon',
          isLiked: false,
          canLike: true,
          isOwn: false,
        },
      }),
    );

    const element = fixture.nativeElement as HTMLElement;
    expect(
      element.querySelector(
        `.meta a[href="https://home.test/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@Gargron/1')}"]`,
      ),
    ).not.toBeNull();
  });

  it('opens a Lemmy post at its post page', () => {
    const fixture = mount(
      entry({
        url: null,
        discussionUrl: 'https://lemmy.test/post/7',
        comments: 'auto',
        social: null,
      }),
    );

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.meta a[href="https://lemmy.test/post/7"]')).not.toBeNull();
  });

  it('opens an article at its own address', () => {
    const element = mount(entry()).nativeElement as HTMLElement;

    expect(element.querySelector('.meta a[href="https://x/1"]')).not.toBeNull();
  });

  describe('the source link', () => {
    const sourceLink = (over: Partial<EntryDto>): HTMLAnchorElement =>
      (mount(entry(over)).nativeElement as HTMLElement).querySelector('.meta .source')!;

    it('goes out to the poster profile with their avatar when the entry has one', () => {
      const element = mount(
        entry({
          poster: {
            name: 'Bob',
            url: 'https://bsky.app/profile/bob',
            imageUrl: 'https://cdn.example/bob.png',
          },
        }),
      ).nativeElement as HTMLElement;
      const link = element.querySelector<HTMLAnchorElement>('.meta .source')!;

      expect(link.getAttribute('href')).toBe('https://bsky.app/profile/bob');
      expect(link.target).toBe('_blank');
      expect(link.rel).toBe('noopener noreferrer');
      expect(element.querySelector('.meta img.avatar')).not.toBeNull();
    });

    it("names an authorless Home post by the Home's label", () => {
      holdUnrenamedHome(1);

      expect(sourceLink(authorlessHomePost(1)).textContent?.trim()).toBe('Home@bsky');
    });

    it('stays the in-app subscription filter otherwise', () => {
      const link = sourceLink({ poster: null });

      expect(link.target).toBe('');
      expect(link.getAttribute('href')).toContain('subscription=');
    });
  });

  describe("the article's own site (#2911)", () => {
    const site: ArticleSiteDto = {
      name: 'Models and Risk - Blog',
      url: 'https://blog.test/',
      iconUrl: null,
    };
    const meta = (over: Partial<EntryDto> = {}, articleSite: ArticleSiteDto | null = site) => {
      const open = entry({ source: 'Bubbles', author: 'Ada', ...over });
      if (articleSite) fakeBody.seedSite(open.id, articleSite);
      const element = mount(open).nativeElement as HTMLElement;
      return element.querySelector('.meta')!;
    };
    const flat = (element: Element): string => element.textContent!.replace(/\s+/g, ' ').trim();

    it('leads the byline with the site, then via the feed, then the time', () => {
      const text = flat(meta());

      expect(text).toMatch(/^Models and Risk - Blog · via (?:rss_feed)?Bubbles · Ada · /);
    });

    it('links the site and keeps the feed link after via', () => {
      const element = meta();

      expect(element.querySelector('app-article-site a')?.getAttribute('href')).toBe(
        'https://blog.test/',
      );
      expect(element.querySelector('app-entry-source a.source')?.textContent?.trim()).toBe(
        'Bubbles',
      );
    });

    it('leaves out an author equal to the site name', () => {
      const text = flat(meta({ author: 'Models and Risk - Blog' }));

      expect(text).not.toContain('· Models and Risk - Blog ·');
      expect(text).toMatch(/^Models and Risk - Blog · via (?:rss_feed)?Bubbles · \S/);
    });

    it('is unchanged without a site', () => {
      const element = meta({}, null);

      expect(element.querySelector('app-article-site')).toBeNull();
      expect(flat(element)).not.toContain('via');
    });
  });

  describe('finding feeds (#3310)', () => {
    const findFeeds = (open: EntryDto): HTMLButtonElement | null =>
      (mount(open).nativeElement as HTMLElement).querySelector('.nav [aria-label="Find feeds"]');
    const subscribeSavedFeed = (social: SubscriptionDto['social'] = null) =>
      TestBed.inject(SubscriptionRows).stored.set([
        aSubscription({ id: 1, sourceFormat: 'saved', social }),
      ]);

    it('looks on the site an aggregator’s article lives on', () => {
      fakeBody.seedSite(1, { name: 'A blog', url: 'https://blog.test/post', iconUrl: null });

      findFeeds(entry())!.click();

      expect(discoverFeeds.mock.calls).toEqual([['https://blog.test/post']]);
    });

    it('looks on the site of a saved article', () => {
      subscribeSavedFeed();

      findFeeds(entry({ url: 'https://saved.test/read' }))!.click();

      expect(discoverFeeds.mock.calls).toEqual([['https://saved.test/read']]);
    });

    it('is absent on an article of its site’s own feed', () => {
      TestBed.inject(SubscriptionRows).stored.set([aSubscription({ id: 1 })]);

      expect(findFeeds(entry())).toBeNull();
    });

    it('is absent on a post saved from a network', () => {
      subscribeSavedFeed({ network: 'bluesky', kind: 'saved', accountId: null });

      expect(findFeeds(entry())).toBeNull();
    });

    it('is absent on a saved article without an address', () => {
      subscribeSavedFeed();

      expect(findFeeds(entry({ url: null }))).toBeNull();
    });

    it('moves Share to the corner of a narrow pane only where Find feeds joins the bar', () => {
      const barShare = (open: EntryDto): Element =>
        (mount(open).nativeElement as HTMLElement).querySelector('.nav app-share-button')!;
      fakeBody.seedSite(1, { name: 'A blog', url: 'https://blog.test/post', iconUrl: null });
      fakeBody.setDefault(2, DEFAULT_BODY);

      expect(barShare(entry({ id: 1 })).classList).toContain('share-in-corner-when-narrow');
      expect(barShare(entry({ id: 2 })).classList).not.toContain('share-in-corner-when-narrow');
    });
  });

  it('gives every toolbar button a tooltip with its spoken name (#3310)', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    fakeBody.seedSite(1, { name: 'A blog', url: 'https://blog.test/post', iconUrl: null });
    const buttons = [
      ...(mount(entry()).nativeElement as HTMLElement).querySelectorAll('.nav button'),
    ];

    expect(buttons).toHaveLength(7);
    expect(buttons.map((button) => button.getAttribute('title'))).toEqual(
      buttons.map((button) => button.getAttribute('aria-label')),
    );
  });

  describe('the meta line author', () => {
    const metaText = (over: Partial<EntryDto>): string =>
      (mount(entry(over)).nativeElement as HTMLElement).querySelector('.meta')!.textContent!;

    it('names the author after a differing source', () => {
      expect(metaText({ source: 'Ars', author: 'Ada' })).toContain('· Ada');
    });

    it('does not repeat an author equal to the source', () => {
      expect(metaText({ source: 'POLITICO Europe', author: 'POLITICO Europe' })).not.toContain(
        '· POLITICO Europe',
      );
    });

    it("shows the author's handle, whole on one selection, for copying into muted terms", () => {
      const element = mount(entry({ authorHandle: 'ada@lemmy.world' }))
        .nativeElement as HTMLElement;
      const handle = element.querySelector<HTMLElement>('.meta .author-handle')!;

      expect(handle.textContent).toBe('@ada@lemmy.world');
    });

    it('shows no handle for an author without one', () => {
      const element = mount(entry({ authorHandle: null })).nativeElement as HTMLElement;

      expect(element.querySelector('.meta .author-handle')).toBeNull();
    });
  });

  describe('an untitled entry', () => {
    const untitled = () => entry({ title: '', source: 'Ars' });

    it('keeps a focusable heading, hidden visually, named after the source', () => {
      const element = mount(untitled()).nativeElement as HTMLElement;
      const heading = element.querySelector('h1.title') as HTMLElement;

      expect(heading.classList).toContain('sr-only');
      expect(heading.getAttribute('tabindex')).toBe('-1');
      expect(heading.textContent!.trim()).toBe('Ars');
    });

    it('names the nameplate after the source', () => {
      const element = mount(untitled()).nativeElement as HTMLElement;

      expect(element.querySelector('.mini-title, .bar-title')!.textContent!.trim()).toBe('Ars');
    });
  });

  describe('a post (derived title)', () => {
    const post = () =>
      entryWithBody('<p>Just a post</p>', { titleDerived: true, url: 'https://example.test/p/1' });

    it('requests no reader page, renders the feed body and shows no fallback notice', () => {
      const element = mount(post()).nativeElement as HTMLElement;

      expect(loadMock).not.toHaveBeenCalled();
      expect(element.querySelector('.content')!.textContent).toContain('Just a post');
      expect(element.querySelector('.reader-fallback, .reader-fallback-quiet')).toBeNull();
    });

    it('keeps the title heading as a focus target but hides it visually', () => {
      const element = mount(post()).nativeElement as HTMLElement;

      expect(element.querySelector('h1.title')!.classList).toContain('sr-only');
    });

    it('renders one link card per shared link after the body', () => {
      const element = mount(
        entryWithBody('<p>Just a post</p>', {
          titleDerived: true,
          linkCards: [
            aLinkCard({
              description: 'What it is about.',
              imageUrl: 'https://news.test/story.jpg',
            }),
            aLinkCard({ url: 'https://other.test/', title: 'Another', siteName: 'other.test' }),
          ],
        }),
      ).nativeElement as HTMLElement;

      expect(element.querySelectorAll('.content')).toHaveLength(1);
      const cards = element.querySelectorAll('app-link-cards .link-card');
      expect(cards).toHaveLength(2);
      const link = cards[0].querySelector<HTMLAnchorElement>('a[href]')!;
      expect(link.href).toBe('https://news.test/story');
      expect(link.target).toBe('_blank');
      expect(link.rel).toBe('noopener noreferrer');
      expect([...link.children].map((child) => child.tagName)).toEqual([
        'IMG',
        'STRONG',
        'SPAN',
        'SMALL',
      ]);
      const image = link.querySelector('img')!;
      expect(image.getAttribute('loading')).toBe('lazy');
      expect(image.getAttribute('referrerpolicy')).toBe('no-referrer');
      image.dispatchEvent(new Event('error'));
      expect(imageProxy.recover).toHaveBeenCalledWith(image);
      expect([...cards[1].querySelector('a')!.children].map((child) => child.tagName)).toEqual([
        'STRONG',
        'SMALL',
      ]);
    });

    describe("the post's own media (#1656)", () => {
      const PHOTO = 'https://cdn.test/photo.jpg';
      const photo = (): EntryMediumDto => ({ url: PHOTO, kind: 'image', width: 800, height: 600 });
      const postWith = (html: string, over: Partial<EntryDto> = {}) =>
        entryWithBody(html, { titleDerived: true, media: [photo()], ...over });

      it('renders the media after the body', () => {
        const fixture = mount(postWith('<p>Hi</p>'));
        const element = fixture.nativeElement as HTMLElement;

        const media = element.querySelector('app-post-media')!;
        const content = element.querySelector('app-article-content')!;
        expect(media.querySelector('img')).not.toBeNull();
        expect(
          content.compareDocumentPosition(media) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        const shown = fixture.debugElement.query(By.directive(PostMediaComponent));
        expect((shown.componentInstance as PostMediaComponent).media()).toEqual([photo()]);
      });

      it('renders nothing while the body is still loading', () => {
        const built = postWith('<p>Hi</p>');
        fakeBody.setLoading(built.id);

        const element = mount(built).nativeElement as HTMLElement;

        expect(element.querySelector('app-post-media')).toBeNull();
      });

      it('still renders the media when the body failed to load', () => {
        const built = postWith('<p>Hi</p>');
        fakeBody.setError(built.id);

        const element = mount(built).nativeElement as HTMLElement;

        expect(element.querySelector('app-post-media img')).not.toBeNull();
      });

      it('renders nothing when the body already shows the picture', () => {
        const element = mount(postWith(`<p>Hi</p><img src="${PHOTO}">`))
          .nativeElement as HTMLElement;

        expect(element.querySelector('app-post-media')).toBeNull();
      });

      it('renders nothing for an article', () => {
        const element = mount(postWith('<p>Hi</p>', { titleDerived: false }))
          .nativeElement as HTMLElement;

        expect(element.querySelector('app-post-media')).toBeNull();
      });
    });

    it('renders the quoted post of a quote share after the body, in the article layout', () => {
      const element = mount(
        entryWithBody('<p>Just a post</p>', {
          titleDerived: true,
          share: 'quote',
          quote: aQuotedPost({ text: 'The quoted words' }),
        }),
      ).nativeElement as HTMLElement;

      const quoted = element.querySelector('app-quoted-post')!;
      expect(quoted.classList).toContain('article');
      expect(quoted.textContent).toContain('The quoted words');
      expect(element.querySelector('.content')!.nextElementSibling).toBe(quoted);
      expect(element.querySelector('app-link-cards')).toBeNull();
    });

    describe("the quoted post's link on the reader's instance", () => {
      const quotedOpenLink = (network: 'mastodon' | 'bluesky') => {
        TestBed.overrideProvider(
          SubscriptionsStore,
          provideSocialAccounts([aMastodonAccount('https://home.test')]),
        );
        const element = mount(
          entryWithBody('<p>Just a post</p>', {
            titleDerived: true,
            share: 'quote',
            quote: aQuotedPost({ url: 'https://mastodon.social/@Gargron/9' }),
            social: { network, isLiked: false, canLike: true, isOwn: false },
          }),
        ).nativeElement as HTMLElement;
        return element.querySelector('app-quoted-post a.open')!.getAttribute('href');
      };

      it('rewrites the quoted post of a Mastodon entry', () => {
        expect(quotedOpenLink('mastodon')).toBe(
          `https://home.test/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@Gargron/9')}`,
        );
      });

      it("moves a Mastodon status quoted in another network's entry by its shape", () => {
        expect(quotedOpenLink('bluesky')).toBe(
          `https://home.test/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@Gargron/9')}`,
        );
      });
    });

    it('renders the quoted post and the link cards of a quote share that carries both', () => {
      const element = mount(
        entryWithBody('<p>Just a post</p>', {
          titleDerived: true,
          share: 'quote',
          quote: aQuotedPost(),
          linkCards: [aLinkCard()],
        }),
      ).nativeElement as HTMLElement;

      const quoted = element.querySelector('app-quoted-post')!;
      const cards = element.querySelector('app-link-cards')!;
      expect(quoted.nextElementSibling).toBe(cards);
    });

    it('renders no quoted post for a link share', () => {
      const element = mount(
        entryWithBody('<p>Just a post</p>', {
          titleDerived: true,
          share: 'link',
          quote: aQuotedPost(),
          linkCards: [aLinkCard()],
        }),
      ).nativeElement as HTMLElement;

      expect(element.querySelector('app-quoted-post')).toBeNull();
      expect(element.querySelector('app-link-cards')).not.toBeNull();
    });

    it('renders no link card for an entry without shared links', () => {
      const element = mount(post()).nativeElement as HTMLElement;

      expect(element.querySelector('.link-card')).toBeNull();
      expect(element.querySelector('app-link-cards')).toBeNull();
    });

    it('holds the cards place with a placeholder under the body while the post is completed', () => {
      const element = mount(
        entryWithBody('<p>Just a post</p>', { titleDerived: true, pending: true }),
      ).nativeElement as HTMLElement;

      expect(element.querySelector('.link-card')).toBeNull();
      expect(
        element.querySelector('app-link-cards app-link-card-placeholder')!.textContent,
      ).toContain('Loading preview…');
    });

    it('leaves an ordinary entry title visible', () => {
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('h1.title')!.classList).not.toContain('sr-only');
    });
  });

  it('leaves in-page fragment anchors undecorated', async () => {
    const element = mount(
      entryWithBody('<a href="#footnote">jump</a><a href="https://ext.test/z">ext</a>'),
    ).nativeElement as HTMLElement;
    await Promise.resolve(); // link decoration runs in a microtask
    const anchors = element.querySelectorAll('.content a');
    expect((anchors[0] as HTMLAnchorElement).target).toBe(''); // fragment link untouched
    expect((anchors[1] as HTMLAnchorElement).target).toBe('_blank'); // external decorated
  });

  it('hides a body video the browser cannot play behind a link to the original page', () => {
    const element = mount(
      entryWithBody('<video controls src="https://x.test/clip.mp4"></video>', {
        url: 'https://news.test/story',
      }),
    ).nativeElement as HTMLElement;

    element.querySelector('.content video')!.dispatchEvent(new Event('error'));

    expect(element.querySelector('.content video.reader-video--unplayable')).not.toBeNull();
    const link = element.querySelector<HTMLAnchorElement>('.content app-link-card a')!;
    expect(link.href).toBe('https://news.test/story');
  });

  it('gives a body video the playsinline its markup lacks', async () => {
    const element = mount(entryWithBody('<video controls src="https://x.test/clip.mp4"></video>'))
      .nativeElement as HTMLElement;
    await Promise.resolve();

    expect(element.querySelector('.content video')!.hasAttribute('playsinline')).toBe(true);
  });

  describe('reading time', () => {
    const longBody = longArticleHtml();

    it('shows the estimate for a long article', () => {
      const fixture = mount(entryWithBody(longBody));

      expect(fixture.nativeElement.querySelector('.meta')?.textContent).toContain('≈ 3 min');
    });

    it('hides the estimate for a short article', () => {
      const fixture = mount(entryWithBody('<p>Tiny.</p>'));

      expect(fixture.nativeElement.querySelector('.meta')?.textContent).not.toContain('≈');
    });
  });

  describe('table of contents', () => {
    const threeHeadings = '<h2>Alpha</h2><p>a</p><h2>Beta</h2><p>b</p><h3>Gamma</h3>';

    it('shows a table of contents, collapsed by default, for articles with several headings', async () => {
      const fixture = mount(entryWithBody(threeHeadings));
      await Promise.resolve(); // content-processing microtask builds the TOC
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;
      const toggle = element.querySelector('.reader-panel__toggle') as HTMLButtonElement;
      expect(toggle).not.toBeNull();
      expect(toggle.getAttribute('aria-expanded')).toBe('false');
      expect(element.querySelectorAll('.toc-list li').length).toBe(0); // collapsed

      toggle.click();
      fixture.detectChanges();
      expect(toggle.getAttribute('aria-expanded')).toBe('true');
      const items = [...element.querySelectorAll('.toc-list button')].map((button) =>
        button.textContent?.trim(),
      );
      expect(items).toEqual(['Alpha', 'Beta', 'Gamma']);
    });

    it('gives the headings unique ids so the TOC can jump to them', async () => {
      const fixture = mount(entryWithBody('<h2>Same</h2><h2>Same</h2><h2>Same</h2>'));
      await Promise.resolve();
      fixture.detectChanges();
      const ids = [...(fixture.nativeElement as HTMLElement).querySelectorAll('.content h2')].map(
        (heading) => (heading as HTMLElement).id,
      );
      expect(ids.every((id) => id.length > 0)).toBe(true);
      expect(new Set(ids).size).toBe(3); // deduped
    });

    it('omits the TOC for short articles', async () => {
      const fixture = mount(entryWithBody('<h2>Only one</h2><p>x</p>'));
      await Promise.resolve();
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.toc')).toBeNull();
    });
  });

  describe('back-to-top button', () => {
    function scrollArticleTo(fixture: ReturnType<typeof mount>, top: number): void {
      const scroller = scrollerOf(fixture);
      Object.defineProperty(scroller, 'scrollTop', { configurable: true, value: top });
      scroller.dispatchEvent(new Event('scroll'));
    }

    it('appears only after scrolling down and jumps back to the top on click', () => {
      const fixture = mount(entry());
      const host = fixture.nativeElement as HTMLElement;
      expect(host.querySelector('app-to-top-button')).toBeNull(); // hidden at the top

      scrollArticleTo(fixture, 900);
      fixture.detectChanges();
      const button = host.querySelector('app-to-top-button button') as HTMLButtonElement;
      expect(button).not.toBeNull();

      const springJump = spyOnSpringJump();
      button.click();
      expect(springJump).toHaveBeenCalledWith(expect.anything(), expect.anything(), 0);
    });

    it('hides again when scrolled back near the top', () => {
      const fixture = mount(entry());
      const host = fixture.nativeElement as HTMLElement;
      scrollArticleTo(fixture, 900);
      fixture.detectChanges();
      expect(host.querySelector('app-to-top-button')).not.toBeNull();

      scrollArticleTo(fixture, 20);
      fixture.detectChanges();
      expect(host.querySelector('app-to-top-button')).toBeNull();
    });

    // #98: the button unmounts once showToTop flips false, which would otherwise
    // drop keyboard focus to <body> and strand a keyboard/screen-reader user.
    it('moves focus to the article title instead of dropping it to the body', () => {
      const fixture = mount(entry());
      const host = fixture.nativeElement as HTMLElement;
      scrollArticleTo(fixture, 900);
      fixture.detectChanges();
      spyOnSpringJump();

      (host.querySelector('app-to-top-button button') as HTMLButtonElement).click();

      expect(document.activeElement).toBe(host.querySelector('h1.title'));
    });
  });

  // #101: the restore has to fire on every path that ends with the article
  // rendered — including extraction failure, where the rendered HTML never
  // changes value (mode flips reader -> original but the feed's own content is
  // shown either way), so the content signal alone can never trigger it.
  describe('article scroll restore', () => {
    /** Mount entry 1 with a remembered offset and extraction still in flight. */
    function mountRemembering(top: number) {
      const load = new Subject<ReaderContent>();
      loadMock.mockReturnValue(load);
      sessionStorage.setItem(articleScrollKey(entryPageKey(1)), String(top));
      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry({ id: 1 }));
      fixture.detectChanges();
      const scroll = trackScrollTop(scrollerOf(fixture));
      return { fixture, scroll, load };
    }

    it('restores the remembered offset when extraction fails', async () => {
      const { fixture, scroll, load } = mountRemembering(900);
      load.next(aReaderFailure());
      await settleContent(fixture);
      expect(scroll.top).toBe(900);
      fixture.destroy();
    });

    it('restores the remembered offset when extraction succeeds', async () => {
      const { fixture, scroll, load } = mountRemembering(900);
      load.next(aReaderArticle());
      await settleContent(fixture);
      expect(scroll.top).toBe(900);
      fixture.destroy();
    });

    it('leaves an article with no remembered offset at the top', async () => {
      const { fixture, scroll, load } = mountRemembering(0);
      load.next(aReaderFailure());
      await settleContent(fixture);
      expect(scroll.top).toBe(0);
      fixture.destroy();
    });

    it('restores the remembered offset of the next article when it loads synchronously', async () => {
      loadMock.mockImplementation((id: number) =>
        of<ReaderContent>(aReaderArticle({ contentHtml: `<p>Article ${id}</p>` })),
      );
      sessionStorage.setItem(articleScrollKey(entryPageKey(2)), String(700));
      const fixture = mount(entry({ id: 1 }));
      const scroll = trackScrollTop(scrollerOf(fixture));
      await settleContent(fixture);

      fixture.componentRef.setInput('entry', entry({ id: 2 }));
      fixture.detectChanges();
      await settleContent(fixture);

      expect(scroll.top).toBe(700);
      fixture.destroy();
    });
  });

  describe('article page lifetime', () => {
    it('adds no resize listener however often the article closes and reopens', () => {
      const added = jest.spyOn(window, 'addEventListener');
      const removed = jest.spyOn(window, 'removeEventListener');
      const liveResizeListeners = () =>
        added.mock.calls.filter(([type]) => type === 'resize').length -
        removed.mock.calls.filter(([type]) => type === 'resize').length;
      const fixture = TestBed.createComponent(OpenEntryHost);
      fixture.componentInstance.entry.set(entry({ id: 1 }));
      fixture.detectChanges();
      const afterFirstOpen = liveResizeListeners();

      for (let round = 0; round < 3; round++) {
        fixture.componentInstance.entry.set(null);
        fixture.detectChanges();
        fixture.componentInstance.entry.set(entry({ id: 1 }));
        fixture.detectChanges();
      }

      expect(liveResizeListeners()).toBe(afterFirstOpen);
      added.mockRestore();
      removed.mockRestore();
      fixture.destroy();
    });
  });

  // #107: the reading focus only fully highlights the block at the viewport
  // centre, so the article needs tail space for its last paragraph to get there.
  describe('tail space below a long article', () => {
    /** Pin the pane's height and where the article's own content box ends. */
    function pinGeometry(
      fixture: ReturnType<typeof mount>,
      contentBottom: number,
      viewport: number,
    ): HTMLElement {
      const host = fixture.nativeElement as HTMLElement;
      const scroller = scrollerOf(fixture);
      Object.defineProperty(scroller, 'clientHeight', { configurable: true, value: viewport });
      scroller.getBoundingClientRect = () => ({ top: 0, bottom: viewport }) as DOMRect;
      const content = host.querySelector('.content') as HTMLElement;
      content.getBoundingClientRect = () => ({ top: 0, bottom: contentBottom }) as DOMRect;
      return host;
    }

    /** Pin the geometry, then re-measure it on a resize, one of the moments the pane does. */
    function stubGeometry(
      fixture: ReturnType<typeof mount>,
      contentBottom: number,
      viewport: number,
    ): HTMLElement {
      const host = pinGeometry(fixture, contentBottom, viewport);
      window.dispatchEvent(new Event('resize'));
      fixture.detectChanges();
      return host;
    }

    it('adds it when the article is taller than the pane', () => {
      const fixture = mount(entry());
      const host = stubGeometry(fixture, 2400, 800);
      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    /** A 2400-tall article in an 800-tall pane whose geometry follows the scroll. */
    function scrollingArticle(fixture: ReturnType<typeof mount>) {
      const host = stubGeometry(fixture, 2400, 800);
      fixture.detectChanges();
      const scroller = scrollerOf(fixture);
      const content = host.querySelector('.content') as HTMLElement;
      content.getBoundingClientRect = () =>
        ({ top: -scroller.scrollTop, bottom: 2400 - scroller.scrollTop }) as DOMRect;
      const scrollTo = (top: number): void => {
        scroller.scrollTop = top;
        scroller.dispatchEvent(new Event('scroll'));
        fixture.detectChanges();
      };
      const fill = (): string =>
        host
          .querySelector<HTMLElement>('app-progress-rail:not(.idle)')!
          .style.getPropertyValue('--rail-fill');
      return { host, scroller, scrollTo, fill };
    }

    it('lays the progress rail over the pane and fills it as the article scrolls', () => {
      const fixture = mount(entry());
      const { host, scrollTo, fill } = scrollingArticle(fixture);

      scrollTo(800);

      expect(host.querySelector('app-progress-rail')!.parentElement!.classList).toContain(
        'chrome-head',
      );
      expect(fill()).toBe('50');
    });

    it('repaints the rail when only the pane changes height', () => {
      const fixture = mount(entry());
      const { scroller, scrollTo, fill } = scrollingArticle(fixture);
      scrollTo(400);

      Object.defineProperty(scroller, 'clientHeight', { configurable: true, value: 2000 });
      MockResizeObserver.instances
        .filter((observer) => observer.targets.has(scroller))
        .forEach((observer) => observer.fire());
      fixture.detectChanges();

      expect(fill()).toBe('100');
    });

    it('measures the inner scroller once the article first renders', async () => {
      const fixture = mount(entry());
      const host = pinGeometry(fixture, 2400, 800);

      await Promise.resolve(); // the content-processing microtask
      fixture.detectChanges();

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('withholds it from an article that fits, which would be dead scroll', () => {
      const fixture = mount(entry());
      const host = stubGeometry(fixture, 400, 800);
      expect(host.querySelector('.reader')!.classList).not.toContain('with-tail');
    });

    it('adds it when the comments carry a short post past the pane (#1150)', () => {
      stubComments(signal<CommentsState>({ status: 'idle' }));
      const fixture = mount(entry({ comments: 'manual' }));
      const comments = (fixture.nativeElement as HTMLElement).querySelector(
        'app-entry-comments',
      ) as HTMLElement;
      comments.getBoundingClientRect = () => ({ top: 400, bottom: 2400 }) as DOMRect;

      const host = stubGeometry(fixture, 400, 800);
      TestBed.tick();
      fixture.detectChanges();

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
      expect(host.querySelector('app-progress-rail:not(.idle)')).not.toBeNull();
    });

    it('runs the rail on through the comments below the body (#1662)', () => {
      stubComments(signal<CommentsState>({ status: 'idle' }));
      const fixture = mount(entry({ comments: 'manual' }));
      const comments = (fixture.nativeElement as HTMLElement).querySelector(
        'app-entry-comments',
      ) as HTMLElement;
      const { scroller, scrollTo, fill } = scrollingArticle(fixture);
      comments.getBoundingClientRect = () =>
        ({
          top: 2400 - scroller.scrollTop,
          bottom: 4000 - scroller.scrollTop,
          height: 1600,
        }) as DOMRect;

      scrollTo(1600);

      expect(fill()).toBe('50');
    });

    it('runs the rail on by the thread a social post counts before it loads (#1662)', () => {
      stubComments(signal<CommentsState>({ status: 'idle' }));
      TestBed.overrideProvider(SocialCountsService, {
        useValue: {
          state: () =>
            signal<SocialCountsState>({
              status: 'ok',
              counts: { likes: 0, reposts: 0, replies: 10, quotes: 0 },
              likedAtLoad: false,
              actions: null,
              loadedAt: 0,
            }),
          load: jest.fn(),
          reload: jest.fn(),
        },
      });
      const fixture = mount(
        entry({
          comments: 'auto',
          social: {
            network: 'bluesky',
            isLiked: false,
            canLike: true,
            isOwn: false,
          },
        }),
      );
      const host = fixture.nativeElement as HTMLElement;
      const comments = host.querySelector('app-entry-comments') as HTMLElement;
      const { scroller, scrollTo, fill } = scrollingArticle(fixture);
      comments.getBoundingClientRect = () =>
        ({
          top: 2400 - scroller.scrollTop,
          bottom: 2448 - scroller.scrollTop,
          height: 48,
        }) as DOMRect;
      Object.defineProperty(comments, 'clientWidth', { value: 343 });
      (host.querySelector('.content') as HTMLElement).style.fontSize = '16px';

      scrollTo(1600);

      expect(Number(fill())).toBeLessThan(40);
    });

    /** A short post whose one link card reaches `cardsBottom`. */
    function mountCardedPost(cardsBottom: number): {
      fixture: ReturnType<typeof mount>;
      cards: HTMLElement;
    } {
      const fixture = mount(
        entry({
          titleDerived: true,
          linkCards: [aLinkCard()],
        }),
      );
      const cards = (fixture.nativeElement as HTMLElement).querySelector(
        'app-link-cards',
      ) as HTMLElement;
      cards.getBoundingClientRect = () => ({ top: 400, bottom: cardsBottom }) as DOMRect;
      return { fixture, cards };
    }

    it('adds it when the link cards carry a short post past the pane', () => {
      const { fixture } = mountCardedPost(2400);

      const host = stubGeometry(fixture, 400, 800);

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('adds it when the quoted post carries a short post past the pane', () => {
      const fixture = mount(entry({ titleDerived: true, share: 'quote', quote: aQuotedPost() }));
      const quoted = (fixture.nativeElement as HTMLElement).querySelector(
        'app-quoted-post',
      ) as HTMLElement;
      quoted.getBoundingClientRect = () => ({ top: 400, bottom: 2400 }) as DOMRect;

      const host = stubGeometry(fixture, 400, 800);

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('adds it when the thread replies carry a short post past the pane', () => {
      const fixture = mount(entry({ titleDerived: true, thread: [aThreadPost()] }));
      const replies = (fixture.nativeElement as HTMLElement).querySelector(
        'app-thread-replies',
      ) as HTMLElement;
      replies.getBoundingClientRect = () => ({ top: 400, bottom: 2400 }) as DOMRect;

      const host = stubGeometry(fixture, 400, 800);

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('re-measures the reading scope when a link card grows', () => {
      const { fixture, cards } = mountCardedPost(600);
      const host = stubGeometry(fixture, 400, 800);
      expect(host.querySelector('.reader')!.classList).not.toContain('with-tail');

      cards.getBoundingClientRect = () => ({ top: 400, bottom: 2400 }) as DOMRect;
      MockResizeObserver.instances.find((observer) => observer.targets.has(cards))!.fire();
      fixture.detectChanges();

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('re-measures the reading scope when the related section expands (#2965)', () => {
      relatedArticlesMock.mockReturnValue(
        of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 3, story: null }),
      );
      const fixture = mount(entry());
      const host = stubGeometry(fixture, 400, 800);
      expect(host.querySelector('.reader')!.classList).not.toContain('with-tail');

      const related = host.querySelector('app-related-articles') as HTMLElement;
      related.getBoundingClientRect = () => ({ top: 400, bottom: 2400 }) as DOMRect;
      fireResizeOf(related);
      fixture.detectChanges();

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });

    it('re-measures the reading scope when the toolbar’s reservation moves the article', () => {
      const fixture = mount(entry());
      const host = stubGeometry(fixture, 400, 800);
      expect(host.querySelector('.reader')!.classList).not.toContain('with-tail');

      const content = host.querySelector('.content') as HTMLElement;
      content.getBoundingClientRect = () => ({ top: 0, bottom: 2400 }) as DOMRect;
      resizeTo(host.querySelector<HTMLElement>('.bar')!, 56);
      fixture.detectChanges();

      expect(host.querySelector('.reader')!.classList).toContain('with-tail');
    });
  });

  it('renders the article’s action row through the shared entry actions', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    const row = element.querySelector('.actions app-entry-actions');
    expect(row).not.toBeNull();
    expect(row!.classList).toContain('glyph-md');
  });

  it('sends favorite/keep/read to the handler and emits back', () => {
    const fixture = mount(entry());
    let closes = 0;
    fixture.componentInstance.back.subscribe(() => closes++);
    const element = fixture.nativeElement as HTMLElement;
    // Scoped to the article's own row: the split pane's toolbar carries a
    // second favourite/keep pair, and it comes first in the DOM.
    (element.querySelector('.actions [aria-label="Favorite"]') as HTMLButtonElement).click();
    (element.querySelector('.actions [aria-label="Keep"]') as HTMLButtonElement).click();
    (element.querySelector('.actions [aria-label="Toggle read"]') as HTMLButtonElement).click();
    (element.querySelector('.close') as HTMLButtonElement).click();
    expect(entryActions.favorite).toHaveBeenCalledTimes(1);
    expect(entryActions.keep).toHaveBeenCalledTimes(1);
    expect(entryActions.toggleRead).toHaveBeenCalledTimes(1);
    expect(closes).toBe(1);
  });

  describe('the keep and favourite corner discs (#1914)', () => {
    const discs = (element: HTMLElement) => [
      ...element.querySelectorAll<HTMLButtonElement>('.corner-actions .corner-flag'),
    ];

    it('puts Favourite first and Keep right of it, off: outline and not pressed', () => {
      const [favourite, keep] = discs(mount(entry()).nativeElement as HTMLElement);

      expect(keep.getAttribute('aria-label')).toBe('Keep');
      expect(favourite.getAttribute('aria-label')).toBe('Favorite');
      for (const disc of [keep, favourite]) {
        expect(disc.classList).not.toContain('on');
        expect(disc.getAttribute('aria-pressed')).toBe('false');
        expect(disc.querySelector('app-icon')!.classList).not.toContain('filled');
      }
    });

    it('puts the share disc left of Favourite', () => {
      const element = mount(entry()).nativeElement as HTMLElement;

      const [first] = element.querySelectorAll<HTMLButtonElement>('.corner-actions button');
      expect(first.classList).toContain('corner-share');
      expect(first.getAttribute('aria-label')).toBe('Share');
    });

    it('fills and marks the disc of a kept, favourite entry', () => {
      const element = mount(entry({ isKept: true, isFavorite: true })).nativeElement as HTMLElement;

      for (const disc of discs(element)) {
        expect(disc.classList).toContain('on');
        expect(disc.querySelector('app-icon')!.classList).toContain('filled');
      }
    });

    it('keeps and favourites the entry like the toolbar does', () => {
      const [favourite, keep] = discs(mount(entry()).nativeElement as HTMLElement);
      entryActions.keep.mockClear();
      entryActions.favorite.mockClear();

      keep.click();
      favourite.click();

      expect(entryActions.keep).toHaveBeenCalledTimes(1);
      expect(entryActions.favorite).toHaveBeenCalledTimes(1);
    });

    describe('the label disc (#2643)', () => {
      const labelDisc = (element: HTMLElement) =>
        element.querySelector<HTMLButtonElement>('.corner-actions .corner-label');

      it('follows the keep disc, off while the entry carries no label', () => {
        const element = mount(entry()).nativeElement as HTMLElement;

        const buttons = [...element.querySelectorAll<HTMLButtonElement>('.corner-actions button')];
        const disc = labelDisc(element)!;
        expect(buttons.indexOf(disc)).toBe(buttons.length - 1);
        expect(buttons[buttons.length - 2].getAttribute('aria-label')).toBe('Keep');
        expect(disc.getAttribute('aria-haspopup')).toBe('menu');
        expect(disc.classList).not.toContain('on');
      });

      it('fills once the entry carries a label', () => {
        const element = mount(entry({ labels: [{ id: 1, name: 'Home', color: null, icon: null }] }))
          .nativeElement as HTMLElement;

        expect(labelDisc(element)!.classList).toContain('on');
        expect(labelDisc(element)!.querySelector('app-icon')!.classList).toContain('filled');
      });

      it('opens the label menu beside itself', () => {
        const labelMenu = TestBed.inject(LabelMenu);
        const openBeside = jest.spyOn(labelMenu, 'openBeside').mockImplementation(() => undefined);
        const unmarked = entry();
        const disc = labelDisc(mount(unmarked).nativeElement as HTMLElement)!;

        disc.click();

        expect(openBeside).toHaveBeenCalledWith(unmarked, disc, expect.anything());
      });
    });
  });

  describe('the counts row of a social post (#1615)', () => {
    const realIntersectionObserver = globalThis.IntersectionObserver;
    const post = (over: Partial<EntryDto> = {}): EntryDto =>
      entry({
        social: { network: 'bluesky', isLiked: false, canLike: true, isOwn: false },
        ...over,
      });
    let counts: { state: () => Signal<SocialCountsState>; load: jest.Mock; reload: jest.Mock };

    beforeEach(() => {
      globalThis.IntersectionObserver = jest.fn(() => ({
        observe: jest.fn(),
        disconnect: jest.fn(),
      })) as unknown as typeof IntersectionObserver;
      counts = {
        state: () => signal<SocialCountsState>({ status: 'idle' }),
        load: jest.fn(),
        reload: jest.fn(),
      };
      TestBed.overrideProvider(SocialCountsService, { useValue: counts });
    });

    afterEach(() => {
      globalThis.IntersectionObserver = realIntersectionObserver;
    });

    it('sits below the post and before its categories', () => {
      const element = mount(post({ categories: ['Tech'] })).nativeElement as HTMLElement;
      const counts = element.querySelector('app-social-counts')!;
      const following = Node.DOCUMENT_POSITION_FOLLOWING;

      expect(element.querySelector('.content')!.compareDocumentPosition(counts) & following).toBe(
        following,
      );
      const categories = element.querySelector('.categories')!;
      expect(counts.compareDocumentPosition(categories) & following).toBe(following);
    });

    it('carries the like the article header no longer offers', () => {
      const element = mount(post()).nativeElement as HTMLElement;

      expect(element.querySelector('.actions')!.textContent).not.toContain('thumb_up');
      expect(element.querySelector('app-social-counts button.like')).not.toBeNull();
    });

    it('carries the one thumb of a post the reader cannot like on its network, as a local like', () => {
      counts.state = () =>
        signal<SocialCountsState>({
          status: 'ok',
          counts: { likes: 41, reposts: 5, replies: 7, quotes: 2 },
          likedAtLoad: false,
          actions: null,
          loadedAt: 0,
        });
      entryActions.like.mockReturnValue(of(undefined));
      const unconnected = post({
        social: { network: 'bluesky', isLiked: false, canLike: false, isOwn: false },
      });
      const element = mount(unconnected).nativeElement as HTMLElement;
      const thumbs = Array.from(element.querySelectorAll('.material-symbols-outlined')).filter(
        (glyph) => glyph.textContent?.trim() === 'thumb_up',
      );

      expect(thumbs).toHaveLength(1);
      const like = element.querySelector<HTMLButtonElement>('app-social-counts button.like')!;
      expect(like.getAttribute('aria-label')).toBe('Like');
      like.click();
      expect(entryActions.like).toHaveBeenCalledWith(unconnected);
    });

    it('is absent from an ordinary article', () => {
      expect(
        (mount(entry()).nativeElement as HTMLElement).querySelector('app-social-counts'),
      ).toBeNull();
    });

    it('reloads with the replies when they are refreshed', () => {
      stubComments(signal(loadedReplies([])));
      const element = mount(post({ comments: 'manual' })).nativeElement as HTMLElement;

      element.querySelector<HTMLButtonElement>('app-entry-comments button.reload')!.click();

      expect(counts.reload).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }));
    });
  });

  it('emits openOriginal when the original-article link is clicked', () => {
    const fixture = mount(entry({ url: 'https://example.com/full-story' }));
    const emitted = jest.fn();
    fixture.componentInstance.openOriginal.subscribe(emitted);

    const link = fixture.debugElement.query(By.css('a[target="_blank"]'));
    link.triggerEventHandler('click', null);

    expect(emitted).toHaveBeenCalled();
  });

  it("shows the poster's avatar in the nameplate of the split pane and of full screen", () => {
    const poster = entry({
      poster: { name: 'Amy', url: null, imageUrl: 'https://cdn.example/amy.jpg' },
    });
    const pane = mount(poster).nativeElement as HTMLElement;
    expect(pane.querySelector('.bar-name img.avatar')?.getAttribute('src')).toBe(
      'https://cdn.example/amy.jpg',
    );

    const fixture = TestBed.createComponent(ReaderViewComponent);
    fixture.componentRef.setInput('entry', poster);
    fixture.componentRef.setInput('fullscreen', true);
    fixture.detectChanges();
    const full = fixture.nativeElement as HTMLElement;
    expect(full.querySelector('.mini img.avatar')?.getAttribute('src')).toBe(
      'https://cdn.example/amy.jpg',
    );
    fixture.destroy();
  });

  it('carries the full-screen back button in its own toolbar, sliding out before close', () => {
    // Full-screen chrome belongs to the article, not the shell's bar (#128):
    // the toolbar rides the overlay, so the list's header underneath never has
    // to change — and the back button plays the slide-out (like a back-swipe)
    // rather than cutting straight to the list, so close waits for it.
    const fixture = TestBed.createComponent(ReaderViewComponent);
    fixture.componentRef.setInput('entry', entry());
    fixture.componentRef.setInput('fullscreen', true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    const close = jest.fn();
    fixture.componentInstance.back.subscribe(close);
    const back = element.querySelector('.bar .close') as HTMLButtonElement;
    expect(back).not.toBeNull();
    back.click();
    expect(close).not.toHaveBeenCalled();
    expect(gestures(fixture).leaving()).toBe(true);
    fixture.destroy();
  });

  // The panel reserves the floating app bar's height only in the split pane,
  // where the shell's bar floats above it (#97). Full-screen, the article rides
  // an overlay ABOVE that bar and brings its own toolbar, so a
  // reservation would be a blank strip. jsdom cannot see the resulting layout,
  // so pin the flag the stylesheet keys off instead.
  it('reserves the app bar only in the split pane, not full-screen', () => {
    const withBar = mount(entry()).nativeElement as HTMLElement;
    expect(withBar.querySelector('.frame')!.classList).toContain('with-bar');

    const fixture = TestBed.createComponent(ReaderViewComponent);
    fixture.componentRef.setInput('entry', entry());
    fixture.componentRef.setInput('fullscreen', true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.frame')!.classList).not.toContain('with-bar');
    fixture.destroy();
  });

  // #1332: iOS spends a tap inside a coasting scroller on stopping it.
  it('keeps the chrome a tap must reach outside the article’s scroller', () => {
    const fixture = TestBed.createComponent(ReaderViewComponent);
    fixture.componentRef.setInput('entry', entry());
    fixture.componentRef.setInput('fullscreen', true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    const scroller = scrollerOf(fixture);
    scroller.scrollTop = 900;
    scroller.dispatchEvent(new Event('scroll'));
    fixture.detectChanges();

    for (const chrome of ['.mini', '.bar', 'app-to-top-button']) {
      const found = element.querySelector(chrome);
      expect(found).not.toBeNull();
      expect(scroller.contains(found)).toBe(false);
    }
    expect(scroller.contains(element.querySelector('.content'))).toBe(true);
    fixture.destroy();
  });

  it('reserves the toolbar’s measured height above the article', () => {
    const fixture = mount(entry());
    const element = (fixture.nativeElement as HTMLElement).querySelector(
      'app-article-layer',
    ) as HTMLElement;
    resizeTo(element.querySelector<HTMLElement>('.bar')!, 44);

    expect(element.style.getPropertyValue('--reader-bar-h')).toBe('44px');
  });

  it('lands a contents jump below the chrome covering the scroller', async () => {
    const fixture = mount(entryWithBody('<h2>A</h2><p>a</p><h2>B</h2><p>b</p><h2>C</h2><p>c</p>'));
    await Promise.resolve();
    fixture.detectChanges();
    const scroller = scrollerOf(fixture);
    const heading = scroller.querySelector('.content h2:last-of-type') as HTMLElement;
    heading.getBoundingClientRect = () => ({ top: 700 }) as DOMRect;
    scroller.getBoundingClientRect = () => ({ top: 0 }) as DOMRect;
    const computedStyle = jest
      .spyOn(window, 'getComputedStyle')
      .mockReturnValue({ scrollPaddingTop: '120px' } as CSSStyleDeclaration);
    const springJump = spyOnSpringJump();
    const restoreCss = stubCssEscape();

    try {
      const element = fixture.nativeElement as HTMLElement;
      element.querySelector<HTMLButtonElement>('.reader-panel__toggle')!.click();
      fixture.detectChanges();
      element.querySelector<HTMLButtonElement>('.toc-list li:last-child button')!.click();
    } finally {
      computedStyle.mockRestore();
      restoreCss();
    }

    expect(springJump).toHaveBeenCalledWith(expect.anything(), expect.anything(), 580);
  });

  describe('full-screen toolbar hide-on-scroll', () => {
    function fullscreenMount() {
      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry());
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();
      return fixture;
    }

    function scrollArticleTo(fixture: ReturnType<typeof mount>, top: number): void {
      const scroller = scrollerOf(fixture);
      scroller.scrollTop = top;
      scroller.dispatchEvent(new Event('scroll'));
      fixture.detectChanges();
    }

    it('opens presented, retracts scrolling down, returns scrolling up', () => {
      const fixture = fullscreenMount();
      const bar = (fixture.nativeElement as HTMLElement).querySelector('.bar')!;
      expect(bar.classList).not.toContain('hidden');

      scrollArticleTo(fixture, 400); // down
      expect(bar.classList).toContain('hidden');

      scrollArticleTo(fixture, 300); // up
      expect(bar.classList).not.toContain('hidden');
      fixture.destroy();
    });

    it('presents the toolbar anew for the next entry', () => {
      // prev/next reuse this component instance; a toolbar the previous
      // article's reading had retracted must not open the next one headless.
      const fixture = fullscreenMount();
      scrollArticleTo(fixture, 400);
      expect((fixture.nativeElement as HTMLElement).querySelector('.bar')!.classList).toContain(
        'hidden',
      );

      fixture.componentRef.setInput('entry', entry({ id: 2 }));
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.bar')!.classList).not.toContain(
        'hidden',
      );
      fixture.destroy();
    });

    it('never retracts the split-pane toolbar', () => {
      const fixture = mount(entry());
      const bar = (fixture.nativeElement as HTMLElement).querySelector('.bar')!;
      scrollArticleTo(fixture, 100);
      scrollArticleTo(fixture, 500);
      expect(bar.classList).not.toContain('hidden');
    });

    it('keeps the mini header while the toolbar below it retracts', () => {
      // The mini header is the only thing naming the article once the toolbar
      // is gone, so it must survive the very scroll that retracts the toolbar.
      const fixture = fullscreenMount();
      const element = fixture.nativeElement as HTMLElement;
      scrollArticleTo(fixture, 400);

      expect(element.querySelector('.bar')!.classList).toContain('hidden');
      expect(element.querySelector('.mini')!.classList).not.toContain('hidden');
      expect(element.querySelector('.mini .mini-title')!.textContent).toContain('Deep dive');
      fixture.destroy();
    });
  });

  describe('mini header', () => {
    it('names the article with its favicon and title', () => {
      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry({ faviconUrl: 'https://x/f.png' }));
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();

      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.mini .mini-title')!.textContent).toContain('Deep dive');
      expect(element.querySelector<HTMLImageElement>('.mini app-favicon img')!.src).toBe(
        'https://x/f.png',
      );
      fixture.destroy();
    });

    it('hides itself from assistive technology, which reads the h1 instead', () => {
      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry());
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();

      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.mini')!.getAttribute('aria-hidden'),
      ).toBe('true');
      fixture.destroy();
    });

    it('rides inside the split pane’s toolbar instead of taking a strip of its own', () => {
      const element = mount(entry({ faviconUrl: 'https://x/f.png' })).nativeElement as HTMLElement;
      expect(element.querySelector('.mini')).toBeNull();
      expect(element.querySelector('.bar .bar-title')!.textContent).toContain('Deep dive');
      expect(element.querySelector<HTMLImageElement>('.bar app-favicon img')!.src).toBe(
        'https://x/f.png',
      );
    });

    it('offers favourite and keep in the split pane’s toolbar', () => {
      const fixture = mount(entry({ isFavorite: true }));
      const element = fixture.nativeElement as HTMLElement;
      const favourite = element.querySelector<HTMLButtonElement>('.bar [aria-label="Favorite"]')!;
      const keep = element.querySelector<HTMLButtonElement>('.bar [aria-label="Keep"]')!;

      // The toolbar reports the entry's state, the way the article's action row does.
      expect(favourite.classList).toContain('on');
      expect(keep.classList).not.toContain('on');

      const favouriteEmits = jest.fn();
      const keepEmits = jest.fn();
      entryActions.favorite.mockImplementation(favouriteEmits);
      entryActions.keep.mockImplementation(keepEmits);
      favourite.click();
      keep.click();
      expect(favouriteEmits).toHaveBeenCalled();
      expect(keepEmits).toHaveBeenCalled();
    });

    it('draws the toolbar pair in the shared toggle look, filled only while on', () => {
      const fixture = mount(entry({ isFavorite: true, isKept: false }));
      const element = fixture.nativeElement as HTMLElement;
      const favourite = element.querySelector<HTMLButtonElement>('.bar [aria-label="Favorite"]')!;
      const keep = element.querySelector<HTMLButtonElement>('.bar [aria-label="Keep"]')!;
      const fillOf = (button: HTMLButtonElement) =>
        fixture.debugElement
          .queryAll(By.directive(IconComponent))
          .find((icon) => button.contains(icon.nativeElement))!
          .componentInstance.fill();

      expect(favourite.classList).toContain('flag-toggle');
      expect(keep.classList).toContain('flag-toggle');
      expect(favourite.getAttribute('aria-pressed')).toBe('true');
      expect(keep.getAttribute('aria-pressed')).toBe('false');
      expect(fillOf(favourite)).toBe(true);
      expect(fillOf(keep)).toBe(false);
    });

    describe('the label button in the toolbar (#3152)', () => {
      const barLabels = (element: HTMLElement) =>
        [...element.querySelectorAll('.bar button.flag-toggle')].map((button) =>
          button.getAttribute('aria-label'),
        );

      it('leads Keep on an article that is neither kept nor a favourite', () => {
        expect(barLabels(mount(entry()).nativeElement as HTMLElement)).toEqual([
          'Labels',
          'Keep',
          'Favorite',
        ]);
      });

      it('opens the label menu under itself', () => {
        const open = jest
          .spyOn(TestBed.inject(LabelMenu), 'open')
          .mockImplementation(() => undefined);
        const unmarked = entry();
        const button = (
          mount(unmarked).nativeElement as HTMLElement
        ).querySelector<HTMLButtonElement>('.bar [aria-label="Labels"]')!;

        button.click();

        expect(open).toHaveBeenCalledWith(unmarked, button, expect.anything());
      });
    });

    it('offers favourite and keep in the full-screen toolbar too', () => {
      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry());
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();

      const element = fixture.nativeElement as HTMLElement;
      // The nameplate still rides the .mini strip in full screen, not the bar.
      expect(element.querySelector('.bar .bar-title')).toBeNull();
      expect(element.querySelector('.bar [aria-label="Favorite"]')).not.toBeNull();
      expect(element.querySelector('.bar [aria-label="Keep"]')).not.toBeNull();
      fixture.destroy();
    });
  });

  describe('article refresh', () => {
    it('shows the refresh button in reader mode in both layouts', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      const pane = mount(entry()).nativeElement as HTMLElement;
      expect(pane.querySelector('.bar [aria-label="Reload article"]')).not.toBeNull();

      const fixture = TestBed.createComponent(ReaderViewComponent);
      fixture.componentRef.setInput('entry', entry());
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();
      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.bar [aria-label="Reload article"]'),
      ).not.toBeNull();
      fixture.destroy();
    });

    it('hides the refresh button once the reader switches to original', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      const fixture = mount(entry());
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.bar [aria-label="Reload article"]')).not.toBeNull();

      fixture.componentInstance.toggleMode(); // reader -> original
      fixture.detectChanges();
      expect(element.querySelector('.bar [aria-label="Reload article"]')).toBeNull();
    });

    it('hides the refresh button when extraction failed (original fallback)', () => {
      // Default loadMock resolves failed, so the view falls back to original.
      const element = mount(entry()).nativeElement as HTMLElement;
      expect(element.querySelector('.bar [aria-label="Reload article"]')).toBeNull();
    });

    it('refetches past the cache and shows the loading state', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      const subject = new Subject<ReaderContent>();
      reloadMock.mockReturnValue(subject.asObservable());
      const fixture = mount(entry());
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('.bar [aria-label="Reload article"]') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(reloadMock).toHaveBeenCalledWith(1);
      expect(element.querySelector('article.settled')).toBeNull();

      subject.next(aReaderArticle({ contentHtml: '<p>FRESH</p>' }));
      subject.complete();
      fixture.detectChanges();
      expect(element.querySelector('.content')!.innerHTML).toContain('FRESH');
    });

    it('refreshArticle does not reset the reader/original mode', () => {
      // The button is reader-only, but the method must leave the mode alone —
      // only a genuine entry change resets it.
      loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      reloadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      const fixture = mount(entry());
      fixture.componentInstance.toggleMode(); // reader -> original
      expect(fixture.componentInstance.mode()).toBe('original');

      fixture.debugElement.injector.get(EntryArticlePage).reload();
      fixture.detectChanges();
      expect(fixture.componentInstance.mode()).toBe('original');
    });
  });

  it('settles only once the first subscriptions, which name its tags, have answered (#3143)', async () => {
    const awaitingFirstRows = signal(true);
    TestBed.overrideProvider(SubscriptionsStore, {
      useValue: { ...provideSocialAccounts().useValue, awaitingFirstRows },
    });
    const fixture = mount(entry());
    const settled = () => (fixture.nativeElement as HTMLElement).querySelector('article.settled');

    // A macrotask flushes the decoration's microtasks long before the settle cap fires.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    expect(settled()).toBeNull();

    awaitingFirstRows.set(false);
    fixture.detectChanges();

    expect(settled()).not.toBeNull();
  });

  it('renders extracted reader content when extraction succeeds', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.content')!.innerHTML).toContain('READER');
  });

  it('falls back to feed content and shows a note when extraction fails', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure()));
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.content')!.innerHTML).toContain('Body');
    expect(element.querySelector('.reader-note')).not.toBeNull();
  });

  describe('reader fallback: retry and error detail', () => {
    it('retries extraction past the cache when the note link is clicked', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure()));
      const subject = new Subject<ReaderContent>();
      reloadMock.mockReturnValue(subject.asObservable());
      const fixture = mount(entry());
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('.note-link') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(reloadMock).toHaveBeenCalledWith(1);
      expect(element.querySelector('article.settled')).toBeNull();

      subject.next(aReaderArticle({ contentHtml: '<p>FRESH</p>' }));
      subject.complete();
      fixture.detectChanges();
      expect(element.querySelector('.content')!.innerHTML).toContain('FRESH');
    });

    it('reveals the server-supplied cause behind a collapsed "show error" disclosure', () => {
      loadMock.mockReturnValue(
        of<ReaderContent>(aReaderFailure({ reason: 'fetch', detail: 'HTTP 403 Forbidden' })),
      );
      const element = mount(entry()).nativeElement as HTMLElement;

      const details = element.querySelector('.reader-error') as HTMLDetailsElement;
      expect(details).not.toBeNull();
      expect(details.open).toBe(false);
      expect(details.querySelector('pre')!.textContent).toContain('HTTP 403 Forbidden');
    });

    it.each([
      ['fetch', "Couldn't reach the page — showing the feed's summary."],
      ['unextractable', "Couldn't find an article on this page — showing the feed's summary."],
      ['mismatch', "The page didn't match this entry — showing the feed's summary."],
    ] as const)('says why the %s failure fell back to the feed', (reason, message) => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason })));
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.reader-fallback .reader-note')!.textContent).toContain(
        message,
      );
    });

    it('falls back to the feed body without a note when the page is a player page', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason: 'player_page' })));
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.reader-fallback')).toBeNull();
      expect(element.querySelector('.reader-fallback-quiet')).toBeNull();
      expect(element.querySelector('.content')!.innerHTML).toContain('Body');
    });

    it('keeps the generic note when the load fails at the transport', () => {
      loadMock.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 502 })));
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.reader-fallback .reader-note')!.textContent).toContain(
        "Couldn't load the full article — showing the feed's summary.",
      );
    });

    it.each(['fetch', 'unextractable', 'mismatch'] as const)(
      'offers Retry but no error disclosure when the server gave no cause (%s)',
      (reason) => {
        loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason, detail: null })));
        const element = mount(entry()).nativeElement as HTMLElement;

        expect(element.querySelector('.reader-fallback .note-link')).not.toBeNull();
        expect(element.querySelector('.reader-error')).toBeNull();
      },
    );

    it('shows no note at all for a player page', () => {
      loadMock.mockReturnValue(
        of<ReaderContent>(aReaderFailure({ reason: 'player_page', detail: null })),
      );
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.reader-fallback, .reader-fallback-quiet')).toBeNull();
    });

    it('notes a page no longer than the feed quietly, outside the warning box', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason: 'empty' })));
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('app-warning-box')).toBeNull();
      expect(element.querySelector('.reader-fallback-quiet')!.textContent).toContain(
        "The page has no more text than the feed — showing the feed's version.",
      );
    });

    it('retries extraction past the cache from the quiet note too', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason: 'empty' })));
      reloadMock.mockReturnValue(
        of<ReaderContent>(aReaderArticle({ contentHtml: '<p>FRESH</p>' })),
      );
      const fixture = mount(entry());
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('.reader-fallback-quiet .note-link') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(reloadMock).toHaveBeenCalledWith(1);
      expect(element.querySelector('.content')!.innerHTML).toContain('FRESH');
    });

    it('reveals the complete HTTP message when the load fails at the transport', () => {
      loadMock.mockReturnValue(
        throwError(
          () =>
            new HttpErrorResponse({
              status: 502,
              statusText: 'Bad Gateway',
              url: 'https://host.test/api/entries/1/reader',
            }),
        ),
      );
      const element = mount(entry()).nativeElement as HTMLElement;

      const detail = element.querySelector('.reader-error pre')!.textContent!;
      expect(detail).toContain('502');
      expect(detail).toContain('Bad Gateway');
      expect(detail).toContain('https://host.test/api/entries/1/reader');
    });

    describe('on an audio-first entry', () => {
      const audioEntry = () =>
        entry({ attachments: [{ url: 'https://x.test/ep.mp3', mimeType: 'audio/mpeg' }] });

      it.each(['empty', 'unextractable', 'mismatch'] as const)(
        'shows the summary and player with no note when the page holds no article (%s)',
        (reason) => {
          loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason })));
          const element = mount(audioEntry()).nativeElement as HTMLElement;

          expect(element.querySelector('.reader-fallback')).toBeNull();
          expect(element.querySelector('.reader-fallback-quiet')).toBeNull();
          expect(element.querySelector('.listen')).not.toBeNull();
          expect(element.querySelector('.content')!.innerHTML).toContain('Body');
        },
      );

      it('keeps the note with Retry when the page could not be fetched', () => {
        loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason: 'fetch' })));
        const element = mount(audioEntry()).nativeElement as HTMLElement;

        expect(element.querySelector('.reader-fallback .note-link')).not.toBeNull();
      });

      it('keeps the note when the load fails at the transport', () => {
        loadMock.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 502 })));
        const element = mount(audioEntry()).nativeElement as HTMLElement;

        expect(element.querySelector('.reader-fallback')).not.toBeNull();
      });
    });

    it('keeps the note on an entry without audio whose page holds no article', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure({ reason: 'empty' })));
      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.reader-fallback-quiet')).not.toBeNull();
    });
  });

  it('says above the body that this is the free preview of a paywalled article', () => {
    loadMock.mockReturnValue(
      of<ReaderContent>(aReaderArticle({ paywalled: true, url: 'https://pub.test/a' })),
    );
    const element = mount(entry()).nativeElement as HTMLElement;
    const note = element.querySelector('.paywall-note');
    const content = element.querySelector('.content')!;
    expect(note).not.toBeNull();
    expect(note!.compareDocumentPosition(content) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(note!.querySelector('a')!.getAttribute('href')).toBe('https://pub.test/a');
  });

  it('shows no paywall note for a freely readable article', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle({ paywalled: false })));
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.paywall-note')).toBeNull();
  });

  it('drops the paywall note in the original view, which shows the feed body', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle({ paywalled: true })));
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.paywall-note')).not.toBeNull();

    (element.querySelector('.mode') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('.paywall-note')).toBeNull();
  });

  it('toggles between reader and original', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.content')!.innerHTML).toContain('READER');

    (element.querySelector('.mode') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('.content')!.innerHTML).toContain('Body');

    (element.querySelector('.mode') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('.content')!.innerHTML).toContain('READER');
  });

  it('toggles between reader and original offline too (#2830)', () => {
    TestBed.overrideProvider(ConnectivityService, {
      useValue: { offline: signal(true), unreachable: signal(true), goOffline: jest.fn() },
    });
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    const toggle = element.querySelector<HTMLButtonElement>('.mode')!;

    expect(toggle.disabled).toBe(false);
    toggle.click();
    fixture.detectChanges();
    expect(element.querySelector('.content')!.innerHTML).toContain('Body');
  });

  it('shows placeholders while extraction is pending', () => {
    loadMock.mockReturnValue(new Subject<ReaderContent>());
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.article-placeholder')).not.toBeNull();
    expect(element.querySelector('.content')).toBeNull();
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  it('does not reload or reset the toggle when the same entry changes by reference', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    expect(loadMock).toHaveBeenCalledTimes(1);

    // Switch to Original, then simulate an optimistic flag update: a NEW entry
    // object with the SAME id (what entries.store produces on favorite/keep/read).
    (element.querySelector('.mode') as HTMLButtonElement).click();
    fixture.detectChanges();
    fixture.componentRef.setInput('entry', entry({ isFavorite: true }));
    fixture.detectChanges();

    expect(loadMock).toHaveBeenCalledTimes(1); // no redundant re-fetch
    expect(element.querySelector('.content')!.innerHTML).toContain('Body'); // still Original
  });

  it('reloads when a different entry (new id) is shown', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
    const fixture = mount(entry({ id: 1 }));
    expect(loadMock).toHaveBeenCalledTimes(1);

    fixture.componentRef.setInput('entry', entry({ id: 2 }));
    fixture.detectChanges();

    expect(loadMock).toHaveBeenCalledTimes(2);
    expect(loadMock).toHaveBeenLastCalledWith(2);
  });

  const hero = (fixture: { nativeElement: unknown }) =>
    (fixture.nativeElement as HTMLElement).querySelector('.lead-image') as HTMLImageElement | null;

  it('renders no separate hero in reader mode; the lead rides in contentHtml', () => {
    // The backend now restores the lead picture into the extracted body itself
    // (#681), so reader mode shows it as part of the article, not a hero element.
    loadMock.mockReturnValue(
      of<ReaderContent>(
        aReaderArticle({
          contentHtml: '<figure><img src="https://img.test/hero.jpg"></figure><p>Body</p>',
        }),
      ),
    );
    const fixture = mount(entry());

    expect(hero(fixture)).toBeNull();
    const content = (fixture.nativeElement as HTMLElement).querySelector('.content');
    expect(content!.innerHTML).toContain('https://img.test/hero.jpg');
  });

  it('shows the original hero only after toggling to the original view', () => {
    loadMock.mockReturnValue(
      of<ReaderContent>(
        aReaderArticle({
          originalHero: { url: 'https://img.test/feed.jpg', width: 800, height: 450 },
        }),
      ),
    );
    const fixture = mount(entry());
    expect(hero(fixture)).toBeNull();

    fixture.debugElement.injector.get(ReaderModeService).toggle();
    fixture.detectChanges();

    expect(hero(fixture)!.getAttribute('src')).toBe('https://img.test/feed.jpg');
    expect(hero(fixture)!.getAttribute('width')).toBe('800');
    expect(hero(fixture)!.getAttribute('height')).toBe('450');
    expect(loadMock).toHaveBeenCalledTimes(1);
  });

  it('renders the original hero when extraction failed', () => {
    loadMock.mockReturnValue(
      of<ReaderContent>(
        aReaderFailure({
          originalHero: { url: 'https://img.test/feed.jpg', width: 800, height: 450 },
        }),
      ),
    );

    expect(hero(mount(entry()))!.getAttribute('src')).toBe('https://img.test/feed.jpg');
  });

  it('hides the original hero whose image fails to load', async () => {
    loadMock.mockReturnValue(
      of<ReaderContent>(
        aReaderFailure({
          originalHero: { url: 'https://img.test/gone.jpg', width: null, height: null },
        }),
      ),
    );
    const fixture = mount(entry());

    hero(fixture)!.dispatchEvent(new Event('error'));
    await fixture.whenStable();
    fixture.detectChanges();

    expect(hero(fixture)).toBeNull();
  });

  it('renders no hero in reader mode when the backend resolved none', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));

    expect(hero(mount(entry()))).toBeNull();
  });

  describe('entry with no article URL (#1140)', () => {
    it('does not ask for an extraction when the entry has no article URL', () => {
      const element = mount(
        entry({ url: null, discussionUrl: 'https://www.reddit.com/r/x/comments/1/t/' }),
      ).nativeElement as HTMLElement;

      expect(loadMock).not.toHaveBeenCalled();
      expect(element.querySelector('.reader-fallback')).toBeNull();
      expect(element.querySelector('.mode')).toBeNull();
    });

    it('treats an empty article URL as no article URL', () => {
      const element = mount(entry({ url: '' })).nativeElement as HTMLElement;

      expect(loadMock).not.toHaveBeenCalled();
      expect(element.querySelector('.mode')).toBeNull();
    });
  });

  describe('discussion link (#1140)', () => {
    it('links the discussion page when there is one', () => {
      const element = mount(entry({ discussionUrl: 'https://news.ycombinator.com/item?id=1' }))
        .nativeElement as HTMLElement;

      const link = element.querySelector('a.discussion-link');
      expect(link?.getAttribute('href')).toBe('https://news.ycombinator.com/item?id=1');
    });

    it('shows no discussion link when the entry has none', () => {
      const element = mount(entry({ discussionUrl: null })).nativeElement as HTMLElement;

      expect(element.querySelector('a.discussion-link')).toBeNull();
    });

    it('shows no discussion link when it would repeat the original (#1701)', () => {
      const postUrl = 'https://bsky.app/profile/alice.bsky.social/post/3k';
      const element = mount(entry({ url: postUrl, discussionUrl: postUrl }))
        .nativeElement as HTMLElement;

      expect(element.querySelector('a.discussion-link')).toBeNull();
    });
  });

  describe('comments section (#1140)', () => {
    let restoreLayout: () => void;
    let commentsState: WritableSignal<CommentsState>;

    beforeEach(() => {
      commentsState = signal<CommentsState>({ status: 'idle' });
      stubComments(commentsState);
      restoreLayout = layOutElements();
    });
    afterEach(() => restoreLayout());

    function commentsSection(fixture: { nativeElement: HTMLElement }): Element | null {
      return fixture.nativeElement.querySelector('article app-entry-comments');
    }

    const loadedComments = loadedReplies([
      anEntryComment({ author: 'u/first', html: '<p>First comment</p>' }),
    ]);

    it('follows the article when the entry has a comments feed', () => {
      expect(commentsSection(mount(entry({ comments: 'auto' })))).not.toBeNull();
    });

    it('is absent without a comments feed', () => {
      expect(commentsSection(mount(entry({ comments: null })))).toBeNull();
    });

    describe('header Discussion link (#1740)', () => {
      const postUrl = 'https://joe.substack.com/p/one-post';

      function discussionLink(fixture: { nativeElement: HTMLElement }): HTMLAnchorElement | null {
        return fixture.nativeElement.querySelector('a.discussion-link');
      }

      it('jumps to the comments when they load in the reader, even where it repeats the original', () => {
        const fixture = mount(entry({ url: postUrl, discussionUrl: postUrl, comments: 'auto' }));
        const scroller = scrollerOf(fixture);
        commentsSection(fixture)!.getBoundingClientRect = () => ({ top: 900 }) as DOMRect;
        scroller.getBoundingClientRect = () => ({ top: 0 }) as DOMRect;
        const computedStyle = jest
          .spyOn(window, 'getComputedStyle')
          .mockReturnValue({ scrollPaddingTop: '120px' } as CSSStyleDeclaration);
        const springJump = spyOnSpringJump();

        const link = discussionLink(fixture)!;
        const click = new MouseEvent('click', { cancelable: true });
        link.dispatchEvent(click);
        computedStyle.mockRestore();

        expect(link.getAttribute('href')).toBe('#comments');
        expect(click.defaultPrevented).toBe(true);
        expect(springJump).toHaveBeenCalledWith(expect.anything(), expect.anything(), 780);
      });

      it.each([
        [
          'every comment, the omitted ones too',
          { ...loadedReplies([anEntryComment(), anEntryComment()]), omitted: 3 },
          '(5)',
        ],
        ['a thread without comments as zero', loadedReplies([]), '(0)'],
      ])('counts %s', (_case: string, state: CommentsState, count: string) => {
        commentsState.set(state);
        const fixture = mount(entry({ comments: 'auto' }));

        expect(discussionLink(fixture)?.textContent).toContain(count);
      });

      it('shows no count before the comments are in', () => {
        commentsState.set({ status: 'loading' });
        const fixture = mount(entry({ comments: 'auto' }));

        expect(discussionLink(fixture)?.textContent).not.toContain('(');
      });

      it('still opens the discussion page when its comments do not load in the reader', () => {
        const fixture = mount(
          entry({ discussionUrl: 'https://news.ycombinator.com/item?id=1', comments: null }),
        );

        expect(discussionLink(fixture)?.getAttribute('href')).toBe(
          'https://news.ycombinator.com/item?id=1',
        );
      });
    });

    it('waits for the article to finish loading', () => {
      loadMock.mockReturnValue(new Subject<ReaderContent>());

      expect(commentsSection(mount(entry({ comments: 'manual' })))).toBeNull();
    });

    it('falls under the reading focus with the article body (#1150)', async () => {
      localStorage.setItem('sfr.readingFocus', 'true');
      commentsState.set(loadedComments);
      const fixture = mount(entry({ comments: 'manual' }));
      await Promise.resolve();
      fixture.detectChanges();
      await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));

      const list = commentsSection(fixture)!.querySelector<HTMLElement>('.list')!;
      expect(list.style.opacity).not.toBe('');
    });

    it('re-seats the reading focus when the comments arrive late (#1150)', async () => {
      localStorage.setItem('sfr.readingFocus', 'true');
      commentsState.set({ status: 'loading' });
      const fixture = mount(entry({ comments: 'manual' }));
      await Promise.resolve();
      fixture.detectChanges();
      await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));

      commentsState.set(loadedComments);
      fixture.detectChanges();
      const host = commentsSection(fixture)!;
      MockResizeObserver.instances.find((observer) => observer.targets.has(host))!.fire();
      await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));

      expect(host.querySelector<HTMLElement>('.list')!.style.opacity).not.toBe('');
    });
  });

  describe('one medium at a time across the article (#1616)', () => {
    const REPLY_VIDEO: EntryMediumDto = {
      url: 'https://cdn.test/reply.mp4',
      kind: 'video',
      width: 1280,
      height: 720,
    };
    const GIF: EntryMediumDto = {
      ...REPLY_VIDEO,
      url: 'https://cdn.test/loop.mp4',
      animated: true,
    };
    let autoplayEnabled: WritableSignal<boolean>;
    let play: jest.SpyInstance;

    beforeEach(() => {
      installMockIntersectionObserver();
      jest.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(() => undefined);
      play = jest.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
      autoplayEnabled = signal(false);
      TestBed.overrideProvider(ListAutoplayService, { useValue: { enabled: autoplayEnabled } });
    });

    afterEach(() => {
      TestBed.resetTestingModule();
      restoreIntersectionObserver();
      jest.restoreAllMocks();
    });

    async function mountPostWithReplies(media: EntryMediumDto[]) {
      stubComments(signal(loadedReplies([anEntryComment({ media })])));
      const fixture = mount(
        entryWithBody('<video controls src="https://cdn.test/post.mp4"></video>', {
          comments: 'manual',
        }),
      );
      await Promise.resolve();
      fixture.detectChanges();
      return fixture;
    }

    function postVideo(fixture: ComponentFixture<ReaderViewComponent>): HTMLVideoElement {
      return (fixture.nativeElement as HTMLElement).querySelector('.content video')!;
    }

    function replyVideo(fixture: ComponentFixture<ReaderViewComponent>): HTMLVideoElement {
      return (fixture.nativeElement as HTMLElement).querySelector('app-entry-comments video')!;
    }

    function startByHand(medium: HTMLMediaElement): jest.Mock {
      Object.defineProperty(medium, 'paused', { configurable: true, value: false });
      const pause = jest.fn();
      medium.pause = pause;
      medium.dispatchEvent(new Event('play'));
      return pause;
    }

    it("pauses the post's own video when a reply video starts", async () => {
      const fixture = await mountPostWithReplies([REPLY_VIDEO]);
      const pausePost = startByHand(postVideo(fixture));

      const pauseReply = startByHand(replyVideo(fixture));

      expect(pausePost).toHaveBeenCalledTimes(1);
      expect(pauseReply).not.toHaveBeenCalled();
    });

    it("leaves the post's own video playing when a reply GIF loops", async () => {
      const fixture = await mountPostWithReplies([GIF]);
      const pausePost = startByHand(postVideo(fixture));

      startByHand(replyVideo(fixture));

      expect(pausePost).not.toHaveBeenCalled();
    });

    it("holds reply autoplay while the post's own video plays, and resumes once it stops", async () => {
      autoplayEnabled.set(true);
      const fixture = await mountPostWithReplies([REPLY_VIDEO]);
      const post = postVideo(fixture);
      const reply = replyVideo(fixture);
      startByHand(post);
      fixture.detectChanges();

      MockIntersectionObserver.report(reply, 1);
      expect(play.mock.contexts).not.toContain(reply);

      post.dispatchEvent(new Event('pause'));
      fixture.detectChanges();
      expect(play.mock.contexts).toContain(reply);
    });

    it("starts the next article's replies muted, whatever sound the last one had", async () => {
      autoplayEnabled.set(true);
      const mutedAtPlay: boolean[] = [];
      play.mockImplementation(function (this: HTMLMediaElement) {
        mutedAtPlay.push(this.muted);
        return Promise.resolve();
      });
      const fixture = await mountPostWithReplies([REPLY_VIDEO]);
      replyVideo(fixture).dispatchEvent(new Event('volumechange'));

      fixture.componentRef.setInput('entry', entry({ id: 2, comments: 'manual' }));
      fixture.detectChanges();
      await Promise.resolve();
      fixture.detectChanges();
      MockIntersectionObserver.report(replyVideo(fixture), 1);

      expect(mutedAtPlay).toEqual([true]);
    });

    it('autoplays no medium outside the replies', async () => {
      autoplayEnabled.set(true);
      const quote = aQuotedPost({ media: [REPLY_VIDEO] });
      const fixture = mount(entry({ share: 'quote', quote }));
      await Promise.resolve();
      fixture.detectChanges();
      const quoted = (fixture.nativeElement as HTMLElement).querySelector('app-quoted-post video')!;

      MockIntersectionObserver.report(quoted, 1);

      expect(quoted).not.toBeNull();
      expect(play).not.toHaveBeenCalled();
    });
  });

  it('falls back to the feed summary when contentHtml is null on failure', () => {
    loadMock.mockReturnValue(of<ReaderContent>(aReaderFailure()));
    const element = mount(entryWithBody(null, { summary: 'Just a summary' }))
      .nativeElement as HTMLElement;
    expect(element.querySelector('.content')!.innerHTML).toContain('Just a summary');
  });

  describe('return-to-list gestures (full-screen)', () => {
    const touch = (x: number, y: number) =>
      ({
        touches: [{ clientX: x, clientY: y }],
        preventDefault() {
          /* test stub */
        },
      }) as unknown as TouchEvent;

    const audioControl = document.createElement('audio');
    const touchOnControl = (x: number, y: number) =>
      ({
        target: audioControl,
        touches: [{ clientX: x, clientY: y }],
        preventDefault() {
          /* test stub */
        },
      }) as unknown as TouchEvent;

    function fullscreen() {
      const fixture = mount(entry());
      fixture.componentRef.setInput('fullscreen', true);
      fixture.detectChanges();
      return fixture;
    }

    it('moves nothing at rest, the layer on a swipe and the article on a pull', () => {
      const fixture = fullscreen();
      const element = fixture.nativeElement as HTMLElement;
      const frame = element.querySelector('.frame') as HTMLElement;
      const reader = element.querySelector('.reader') as HTMLElement;
      expect([frame.style.transform, reader.style.transform]).toEqual(['none', 'none']);

      gestures(fixture).onTouchStart(touch(0, 0));
      gestures(fixture).onTouchMove(touch(40, 4));
      fixture.detectChanges();
      expect(frame.style.transform).toBe('translate3d(40px, 0px, 0)');
      expect(reader.style.transform).toBe('none');
      gestures(fixture).onTouchEnd();

      gestures(fixture).onTouchStart(touch(5, 300));
      gestures(fixture).onTouchMove(touch(7, 280));
      fixture.detectChanges();
      expect(frame.style.transform).toBe('none');
      expect(reader.style.transform).toMatch(/^translate3d\(0, -\d/);
      fixture.destroy();
    });

    it('returns to the list on a decisive rightward swipe', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      component.onTouchStart(touch(0, 0));
      component.onTouchMove(touch(130, 6));
      component.onTouchEnd();
      expect(component.leaving()).toBe(true);
      fixture.destroy();
    });

    it('slides the article out to the right, then returns, on a back-button click', fakeAsync(() => {
      const fixture = fullscreen();
      const element = fixture.nativeElement as HTMLElement;
      const close = jest.fn();
      fixture.componentInstance.back.subscribe(close);
      (element.querySelector('.bar .close') as HTMLButtonElement).click();
      fixture.detectChanges();
      // Committed to leaving and slid fully off to the right (same as a swipe).
      expect(gestures(fixture).leaving()).toBe(true);
      expect((element.querySelector('.frame') as HTMLElement).style.transform).toContain(
        `${window.innerWidth}px`,
      );
      // close only fires once the slide-out animation has played.
      expect(close).not.toHaveBeenCalled();
      tick(220);
      expect(close).toHaveBeenCalledTimes(1);
      fixture.destroy();
    }));

    it('snaps back (does not return) on a short swipe', () => {
      const component = gestures(fullscreen());
      component.onTouchStart(touch(0, 0));
      component.onTouchMove(touch(30, 4));
      component.onTouchEnd();
      expect(component.leaving()).toBe(false);
    });

    it('yields to a media control: a drag from the audio scrubber does not return to the list', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      component.onTouchStart(touchOnControl(0, 0));
      component.onTouchMove(touchOnControl(130, 6)); // a decisive rightward drag on the scrubber
      component.onTouchEnd();
      expect(component.leaving()).toBe(false);
      fixture.destroy();
    });

    function selectArticleText(fixture: ComponentFixture<ReaderViewComponent>): void {
      const content = (fixture.nativeElement as HTMLElement).querySelector('.content')!;
      window.getSelection()!.selectAllChildren(content);
    }

    it('yields to a text selection: dragging to extend it does not return to the list (#1989)', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      selectArticleText(fixture);
      component.onTouchStart(touch(0, 0));
      component.onTouchMove(touch(130, 6));
      component.onTouchEnd();
      expect(component.leaving()).toBe(false);
      window.getSelection()!.removeAllRanges();
      fixture.destroy();
    });

    it('gives up a swipe once a selection starts mid-drag, snapping the article back (#1989)', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      component.onTouchStart(touch(0, 0));
      component.onTouchMove(touch(40, 4));
      selectArticleText(fixture);
      component.onTouchMove(touch(130, 6));
      component.onTouchEnd();
      fixture.detectChanges();
      const frame = (fixture.nativeElement as HTMLElement).querySelector('.frame') as HTMLElement;
      expect([component.leaving(), frame.style.transform]).toEqual([false, 'none']);
      window.getSelection()!.removeAllRanges();
      fixture.destroy();
    });

    it('still returns to the list on a real swipe right after a suppressed one', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      component.onTouchStart(touchOnControl(0, 0)); // suppressed: began on the scrubber
      component.onTouchMove(touchOnControl(130, 6));
      component.onTouchEnd();
      component.onTouchStart(touch(0, 0)); // a real back-swipe on the article surface
      component.onTouchMove(touch(130, 6));
      component.onTouchEnd();
      expect(component.leaving()).toBe(true);
      fixture.destroy();
    });

    it('returns to the list on a pull past the article end', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      // jsdom has no layout, so the scroller reads as already at the bottom.
      component.onTouchStart(touch(5, 300));
      component.onTouchMove(touch(7, 0)); // strong upward pull → rubber-banded past threshold
      component.onTouchEnd();
      expect(component.leaving()).toBe(true);
      fixture.destroy();
    });

    it('slides the article straight up off-screen on a pull past the end (#1898)', () => {
      const fixture = fullscreen();
      const component = gestures(fixture);
      component.onTouchStart(touch(5, 300));
      component.onTouchMove(touch(7, 0));
      component.onTouchEnd();
      fixture.detectChanges();
      const frame = (fixture.nativeElement as HTMLElement).querySelector('.frame') as HTMLElement;
      expect(frame.style.transform).toBe(`translate3d(0px, ${-window.innerHeight}px, 0)`);
      fixture.destroy();
    });

    it('ignores swipes while the in-pane toolbar is shown (split-pane)', () => {
      const component = gestures(mount(entry())); // showToolbar defaults to true
      component.onTouchStart(touch(0, 0));
      component.onTouchMove(touch(200, 0));
      component.onTouchEnd();
      expect(component.leaving()).toBe(false);
    });
  });

  describe('audio attachment', () => {
    afterEach(() => {
      localStorage.clear();
      jest.restoreAllMocks();
    });

    it('offers a listen control for an audio enclosure and plays it', () => {
      const fixture = mount(
        entry({
          attachments: [
            {
              url: 'https://x.test/ep.mp3',
              mimeType: 'audio/mpeg',
              title: 'Ep 1',
              durationInSeconds: 120,
            },
          ],
        }),
      );
      const play = jest.spyOn(TestBed.inject(AudioPlayerService), 'play').mockImplementation(() => {
        /* Do not touch the real audio element in the render test. */
      });

      const button = fixture.debugElement.query(By.css('.listen'));
      button.nativeElement.click();

      expect(play).toHaveBeenCalledWith(
        expect.objectContaining({ url: 'https://x.test/ep.mp3', title: 'Ep 1' }),
      );
    });

    it('adds the episode to the playlist and, once queued, takes it out again', () => {
      const fixture = mount(
        entry({ attachments: [{ url: 'https://x.test/ep.mp3', mimeType: 'audio/mpeg' }] }),
      );
      const player = TestBed.inject(AudioPlayerService);
      for (const method of ['pause', 'load'] as const) {
        jest.spyOn(HTMLMediaElement.prototype, method).mockImplementation(() => {
          /* jsdom implements no media playback. */
        });
      }
      const queue = (): HTMLButtonElement =>
        fixture.debugElement.query(By.css('.listen.queue')).nativeElement;
      expect(queue().textContent).toContain('Add to playlist');

      queue().click();
      fixture.detectChanges();
      expect(player.isQueued('https://x.test/ep.mp3')).toBe(true);
      expect(queue().textContent).toContain('In playlist');

      queue().click();
      fixture.detectChanges();
      expect(player.isQueued('https://x.test/ep.mp3')).toBe(false);
    });

    it('gives an episode queued before it was opened its chapters once they load (#1810)', () => {
      const player = TestBed.inject(AudioPlayerService);
      for (const method of ['pause', 'load'] as const) {
        jest.spyOn(HTMLMediaElement.prototype, method).mockImplementation(() => {
          /* jsdom implements no media playback. */
        });
      }
      player.enqueue({
        url: 'https://x.test/ep.mp3',
        title: 'Ep 1',
        faviconUrl: null,
        imageUrl: null,
        durationInSeconds: 120,
      });
      fakeBody.setLoading(1);
      const fixture = mount(
        entry({ attachments: [{ url: 'https://x.test/ep.mp3', mimeType: 'audio/mpeg' }] }),
      );
      expect(player.tracks()[0].chapters).toBeUndefined();

      const chapters: ChapterDto[] = [{ startSeconds: 0, title: 'Intro' }];
      fakeBody.seed(1, '<p>Notes</p>', chapters);
      fixture.detectChanges();

      expect(player.tracks()[0].chapters).toEqual(chapters);
    });

    describe('episode panels in the header (#1880)', () => {
      const CHAPTERS: ChapterDto[] = [
        { startSeconds: 0, title: 'Intro' },
        { startSeconds: 60, title: 'Main' },
      ];
      const TRANSCRIPT: TranscriptDto = {
        language: 'en',
        paragraphs: [{ startSeconds: 0, speaker: null, text: 'Hello there.' }],
      };
      const episode = () =>
        entry({ attachments: [{ url: 'https://x.test/ep.mp3', mimeType: 'audio/mpeg' }] });
      const root = (fixture: { nativeElement: unknown }) => fixture.nativeElement as HTMLElement;

      beforeEach(() => {
        for (const method of ['pause', 'load'] as const) {
          jest.spyOn(HTMLMediaElement.prototype, method).mockImplementation(() => {
            /* jsdom implements no media playback. */
          });
        }
      });

      it('lists the chapters as a header panel, not in the body', () => {
        fakeBody.seed(1, '<p>Notes</p>', CHAPTERS);
        const element = root(mount(episode()));

        expect(element.querySelector('app-episode-chapters')).not.toBeNull();
        expect(element.querySelector('.content app-embed-chapters')).toBeNull();
      });

      it('shows the transcript as a header panel, not in the body', () => {
        fakeBody.seedTranscript(1, '<p>Notes</p>', TRANSCRIPT);
        const element = root(mount(episode()));

        expect(element.querySelector('app-episode-transcript')).not.toBeNull();
        expect(element.querySelector('.content .reader-transcript__paragraph')).toBeNull();
      });

      it('stacks chapters, transcript and contents above the body', () => {
        fakeBody.seedEpisode(1, '<h2>A</h2><h2>B</h2><h2>C</h2><p>Notes</p>', {
          chapters: CHAPTERS,
          transcript: TRANSCRIPT,
        });
        const element = root(mount(episode()));

        const order = Array.from(
          element.querySelectorAll(
            'app-episode-chapters, app-episode-transcript, app-reader-toc, app-article-content',
          ),
          (node) => node.tagName.toLowerCase(),
        );
        expect(order).toEqual([
          'app-episode-chapters',
          'app-episode-transcript',
          'app-reader-toc',
          'app-article-content',
        ]);
      });

      it('puts the original hero after the panels', () => {
        loadMock.mockReturnValue(
          of<ReaderContent>(
            aReaderArticle({
              originalHero: { url: 'https://img.test/feed.jpg', width: 800, height: 450 },
            }),
          ),
        );
        fakeBody.seedTranscript(1, '<p>Notes</p>', TRANSCRIPT);
        const fixture = mount(episode());
        fixture.debugElement.injector.get(ReaderModeService).toggle();
        fixture.detectChanges();

        const panel = root(fixture).querySelector('app-episode-transcript')!;
        const lead = root(fixture).querySelector('.lead-image')!;
        expect(panel.compareDocumentPosition(lead) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      });

      it('lists no chapters without an audio attachment', () => {
        fakeBody.seed(1, '<p>Notes</p>', CHAPTERS);

        expect(root(mount(entry())).querySelector('app-episode-chapters')).toBeNull();
      });

      it('opens the transcript when it is the whole body', () => {
        fakeBody.seedTranscript(1, '', TRANSCRIPT);
        const element = root(mount(episode()));

        const toggle = element.querySelector('app-episode-transcript .reader-panel__toggle');
        expect(toggle!.getAttribute('aria-expanded')).toBe('true');
      });
    });

    it("drops the page's own player for the enclosure, so only Listen plays it (#1434)", async () => {
      loadMock.mockReturnValue(
        of<ReaderContent>(
          aReaderArticle({
            contentHtml:
              '<audio><source src="https://x.test/ep.mp3?_=1"></audio>' +
              '<audio src="https://x.test/other.mp3"></audio><p>Notes</p>',
          }),
        ),
      );
      const element = mount(
        entry({ attachments: [{ url: 'https://x.test/ep.mp3', mimeType: 'audio/mpeg' }] }),
      ).nativeElement as HTMLElement;
      await Promise.resolve(); // decoration runs in a microtask

      const players = Array.from(element.querySelectorAll('.content audio'));
      expect(players.map((player) => player.getAttribute('src'))).toEqual([
        'https://x.test/other.mp3',
      ]);
    });

    it('shows no listen control when the entry has no audio enclosure', () => {
      const fixture = mount(
        entry({ attachments: [{ url: 'https://x.test/clip.mp4', mimeType: 'video/mp4' }] }),
      );

      expect(fixture.debugElement.query(By.css('.listen'))).toBeNull();
    });
  });

  describe('feed-declared categories', () => {
    it('renders the joined categories as a comma-separated footer row', () => {
      const element = mount(entry({ categories: ['Politics', 'World'] }))
        .nativeElement as HTMLElement;

      expect(element.querySelector('.categories')?.textContent?.trim()).toBe('Politics, World');
    });

    it('omits the categories row when there are none', () => {
      const element = mount(entry({ categories: [] })).nativeElement as HTMLElement;

      expect(element.querySelector('.categories')).toBeNull();
    });
  });

  describe('feed body from the store (#1100)', () => {
    it('holds the placeholders, not the summary, while the body it shows loads (#3029)', () => {
      fakeBody.setLoading(1);
      const element = mount(entry({ summary: 'The summary text' })).nativeElement as HTMLElement;

      expect(element.querySelector('.article-placeholder')).not.toBeNull();
      expect(element.querySelector('.content')).toBeNull();
      expect(element.querySelector('app-loading-overlay.shown')).toBeNull();
    });

    it('shows the body once it arrives', () => {
      fakeBody.setLoading(1);
      const fixture = mount(entry({ summary: 'The summary text' }));
      const element = fixture.nativeElement as HTMLElement;

      fakeBody.seed(1, '<p>The full body</p>');
      fixture.detectChanges();

      expect(element.querySelector('.content')!.innerHTML).toContain('The full body');
      expect(element.querySelector('.content')!.textContent).not.toContain('The summary text');
    });

    it('keeps the summary and shows an inline error when the body fails to load', () => {
      fakeBody.setError(1);
      const element = mount(entry({ summary: 'The summary text' })).nativeElement as HTMLElement;

      expect(element.querySelector('.content')!.textContent).toContain('The summary text');
      expect(element.querySelector('.body-error')).not.toBeNull();
    });

    it('retries the failed body fetch from the inline error action', () => {
      fakeBody.setError(1);
      const fixture = mount(entry());
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('.body-error .action') as HTMLButtonElement).click();

      expect(fakeBody.retriedIds).toEqual([1]);
    });

    it('suppresses the inline body error once reader mode has extracted content', () => {
      loadMock.mockReturnValue(of<ReaderContent>(aReaderArticle()));
      fakeBody.setError(1);

      const element = mount(entry()).nativeElement as HTMLElement;

      expect(element.querySelector('.body-error')).toBeNull();
    });
  });

  describe('related story articles (#2919)', () => {
    beforeEach(() => {
      stubComments(signal<CommentsState>({ status: 'idle' }));
      relatedArticlesMock.mockReturnValue(
        of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 3, story: null }),
      );
    });

    const section = (fixture: { nativeElement: HTMLElement }): HTMLElement | null =>
      fixture.nativeElement.querySelector('article app-related-articles');

    it('asks for the open entry’s related articles', () => {
      mount(entry({ id: 7 }));

      expect(relatedArticlesMock).toHaveBeenCalledWith({ kind: 'entry', id: 7 }, null, 1);
    });

    it('asks again when another entry opens', () => {
      const fixture = mount(entry({ id: 7 }));

      fixture.componentRef.setInput('entry', entry({ id: 8 }));
      fixture.detectChanges();

      expect(relatedArticlesMock).toHaveBeenLastCalledWith({ kind: 'entry', id: 8 }, null, 1);
    });

    it('sits after the categories and before the comments', () => {
      const fixture = mount(entry({ categories: ['Tech'], comments: 'auto' }));
      const categories = fixture.nativeElement.querySelector('.categories')!;
      const related = section(fixture)!;
      const comments = fixture.nativeElement.querySelector('app-entry-comments')!;

      expect(related.querySelector('.related-toggle')).not.toBeNull();
      expect(
        categories.compareDocumentPosition(related) & Node.DOCUMENT_POSITION_FOLLOWING,
      ).toBeTruthy();
      expect(
        related.compareDocumentPosition(comments) & Node.DOCUMENT_POSITION_FOLLOWING,
      ).toBeTruthy();
    });

    it('expands the section and jumps to it from the meta line', () => {
      const fixture = mount(entry());
      const page = fixture.debugElement.query(By.directive(ArticlePageComponent))
        .componentInstance as ArticlePageComponent;
      let bodyRenderedAtScroll = false;
      const scrollToElement = jest.spyOn(page, 'scrollToElement').mockImplementation((target) => {
        bodyRenderedAtScroll = target?.querySelector('.blocks') !== null;
      });

      fixture.nativeElement.querySelector('.meta a.related-link')!.click();
      fixture.detectChanges();

      expect(scrollToElement).toHaveBeenCalledWith(section(fixture));
      expect(bodyRenderedAtScroll).toBe(true);
      expect(
        section(fixture)!.querySelector('.related-toggle')!.getAttribute('aria-expanded'),
      ).toBe('true');
    });

    it('asks for nothing while Trending is off', () => {
      TestBed.overrideProvider(PreferencesService, {
        useValue: { trendingEnabled: signal(false), articleLinkMenu: signal(false) },
      });

      const fixture = mount(entry({ id: 7 }));

      expect(relatedArticlesMock).not.toHaveBeenCalled();
      expect(
        fixture.nativeElement.querySelector('app-related-articles .related-toggle'),
      ).toBeNull();
    });

    it('shows neither section nor link without related articles', () => {
      relatedArticlesMock.mockReturnValue(
        of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 0, story: null }),
      );
      const fixture = mount(entry());

      expect(fixture.nativeElement.querySelector('.related-toggle')).toBeNull();
      expect(fixture.nativeElement.querySelector('a.related-link')).toBeNull();
    });
  });

  describe('selecting text beside the body (#3076)', () => {
    beforeEach(() => jest.useFakeTimers());

    afterEach(() => {
      document.getSelection()?.removeAllRanges();
      jest.useRealTimers();
    });

    function selectAll(fixture: ReturnType<typeof mount>, selector: string) {
      const host = fixture.nativeElement as HTMLElement;
      document.body.append(host);
      selectContents(host.querySelector(selector)!);
      const quote = quoteOf(fixture);
      host.remove();
      return quote;
    }

    it("offers the quoted post's words, unanchored", () => {
      const fixture = mount(
        entryWithBody('<p>Just a post</p>', {
          titleDerived: true,
          share: 'quote',
          quote: aQuotedPost({ text: 'The quoted words' }),
        }),
      );

      expect(selectAll(fixture, 'app-quoted-post .text')).toEqual({
        text: 'The quoted words',
        words: 3,
        anchorable: false,
      });
    });

    it("offers a comment's words, unanchored", () => {
      stubComments(signal(loadedReplies([anEntryComment({ html: '<p>A fine comment</p>' })])));
      const fixture = mount(entry({ comments: 'auto' }));

      expect(selectAll(fixture, 'app-entry-comments .body')).toEqual({
        text: 'A fine comment',
        words: 3,
        anchorable: false,
      });
    });
  });
});
