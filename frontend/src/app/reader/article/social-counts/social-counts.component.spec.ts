import { Subject } from 'rxjs';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { WritableSignal, signal } from '@angular/core';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { anEntry } from '../../../../testing/entry-testing';
import { LanguageService } from '../../../core/i18n/language.service';
import { HandednessService } from '../../../core/preferences/handedness.service';
import { Lang } from '../../../core/i18n/language';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { EntrySocialDto, PostActionsView, SocialCountsDto } from '../../entry-social';
import { EntryDto } from '../../models';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { SocialCountsComponent } from './social-counts.component';
import { SocialCountsService, SocialCountsState } from './social-counts.service';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

const COUNTS: SocialCountsDto = { likes: 41, reposts: 5, replies: 7, quotes: 2 };

describe('SocialCountsComponent', () => {
  let fixture: ComponentFixture<SocialCountsComponent>;
  let states: Map<number, WritableSignal<SocialCountsState>>;
  let service: { state: jest.Mock; load: jest.Mock; toggleRepost: jest.Mock };
  let actions: { like: jest.Mock };
  let likeAnswer: Subject<void>;
  let responses: { reply: jest.Mock; quote: jest.Mock };
  let language: { lang: WritableSignal<Lang> };

  beforeEach(() => {
    states = new Map();
    service = {
      state: jest.fn((item: { id: number }) => stateOf(item.id)),
      load: jest.fn(),
      toggleRepost: jest.fn(),
    };
    likeAnswer = new Subject<void>();
    actions = { like: jest.fn(() => likeAnswer) };
    responses = { reply: jest.fn(), quote: jest.fn() };
    language = { lang: signal<Lang>('en') };
    TestBed.configureTestingModule({
      imports: [SocialCountsComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        { provide: SocialCountsService, useValue: service },
        { provide: EntryActionHandler, useValue: actions },
        { provide: LanguageService, useValue: language },
        { provide: ArticlePostActions, useValue: responses },
      ],
    });
    fixture = TestBed.createComponent(SocialCountsComponent);
  });

  function stateOf(id: number): WritableSignal<SocialCountsState> {
    const existing = states.get(id);
    if (existing) return existing;
    const created = signal<SocialCountsState>({ status: 'idle' });
    states.set(id, created);
    return created;
  }

  const post = (social: Partial<EntrySocialDto> = {}): EntryDto =>
    anEntry({
      id: 1,
      social: {
        network: 'bluesky',
        isLiked: false,
        canLike: true,
        isOwn: false,
        ...social,
      },
    });

  const loaded = (
    counts: Partial<SocialCountsDto> = {},
    likedAtLoad = false,
    actions: PostActionsView | null = null,
  ): SocialCountsState => ({
    status: 'ok',
    counts: { ...COUNTS, ...counts },
    likedAtLoad,
    actions,
    loadedAt: 0,
  });

  function show(entry: EntryDto): HTMLElement {
    fixture.componentRef.setInput('entry', entry);
    fixture.detectChanges();
    return fixture.nativeElement;
  }

  function settle(state: SocialCountsState): HTMLElement {
    stateOf(1).set(state);
    fixture.detectChanges();
    return fixture.nativeElement;
  }

  const labels = (element: HTMLElement) =>
    Array.from(element.querySelectorAll('.count')).map((count) => count.getAttribute('aria-label'));
  const likeButton = (element: HTMLElement) =>
    element.querySelector('button.like') as HTMLButtonElement | null;
  const repostButton = (element: HTMLElement) =>
    element.querySelector('app-repost-button button.repost') as HTMLButtonElement | null;
  const likeNumber = (element: HTMLElement) =>
    likeButton(element)?.querySelector('.number')?.textContent?.trim() ?? null;

  it('loads as soon as the post opens', () => {
    const entry = post();
    show(entry);

    expect(service.load).toHaveBeenCalledWith(entry);
  });

  it('loads a post once, however often its like changes', () => {
    show(post());
    show(post({ isLiked: true }));

    expect(service.load).toHaveBeenCalledTimes(1);
  });

  it('offers the like alone until the counts arrive', () => {
    const element = show(post());

    expect(element.querySelectorAll('.count')).toHaveLength(0);
    expect(likeButton(element)).not.toBeNull();
    expect(likeNumber(element)).toBeNull();
  });

  it('offers the local like for a post the user cannot like there until the counts arrive', () => {
    const element = show(post({ canLike: false, isOwn: false }));

    expect(element.querySelectorAll('.count')).toHaveLength(0);
    expect(likeButton(element)!.getAttribute('aria-label')).toBe('Like');
  });

  it('orders reposts, replies and quotes, then the like at the right end', () => {
    show(post());
    const element = settle(loaded());

    expect(labels(element)).toEqual(['5 reposts', '7 replies', '2 quotes']);
    expect(element.querySelector('.row')!.lastElementChild).toBe(likeButton(element));
    expect(likeNumber(element)).toBe('41');
  });

  it('calls Mastodon reposts boosts and shows no quotes there', () => {
    show(post({ network: 'mastodon' }));

    expect(labels(settle(loaded({ quotes: null })))).toEqual(['5 boosts', '7 replies']);
  });

  it('words a count of one in the singular', () => {
    show(post());

    expect(labels(settle(loaded({ replies: 1 })))[1]).toBe('1 reply');
  });

  it('compacts large numbers in the active language', () => {
    show(post());
    const element = settle(loaded({ likes: 1234 }));
    expect(likeNumber(element)).toBe('1.2K');

    language.lang.set('de');
    fixture.detectChanges();

    expect(likeNumber(element)).toBe('1234');
  });

  it('moves the like number with the like, and back with its rollback', () => {
    show(post());
    settle(loaded());

    expect(likeNumber(show(post({ isLiked: true })))).toBe('42');
    expect(likeNumber(show(post({ isLiked: false })))).toBe('41');
  });

  it('counts down from a like that was already in the loaded number', () => {
    show(post({ isLiked: true }));
    settle(loaded({}, true));

    expect(likeNumber(show(post({ isLiked: true })))).toBe('41');
    expect(likeNumber(show(post({ isLiked: false })))).toBe('40');
  });

  it('keeps the like button and hides every number when the counts fail', () => {
    show(post());
    const element = settle({ status: 'failed', failedAt: 0 });

    expect(element.querySelectorAll('.count')).toHaveLength(0);
    expect(likeButton(element)).not.toBeNull();
    expect(likeNumber(element)).toBeNull();
  });

  it('gives a user without an account there the local like, with the live count and no second thumb', () => {
    const entry = post({ canLike: false, isOwn: false });
    show(entry);
    const element = settle(loaded());
    const button = likeButton(element)!;

    expect(labels(element)).toEqual(['5 reposts', '7 replies', '2 quotes']);
    expect(likeNumber(element)).toBe('41');
    expect(button.getAttribute('title')).toBe('Like — kept here, it shapes your For you picks');
    button.click();
    expect(actions.like).toHaveBeenCalledWith(entry);
  });

  it('marks a locally liked post the user cannot like there pressed', () => {
    const element = show(anEntry({ ...post({ canLike: false }), isLiked: true }));

    expect(likeButton(element)!.getAttribute('aria-pressed')).toBe('true');
    expect(likeButton(element)!.getAttribute('aria-label')).toBe('Unlike');
  });

  it('likes through the entry actions, named and hinted for its network', () => {
    const entry = post();
    const element = show(entry);
    const button = likeButton(element)!;

    expect(button.getAttribute('aria-label')).toBe('Like on Bluesky');
    expect(button.getAttribute('title')).toBe('Like on Bluesky — a public like the author sees');
    expect(button.getAttribute('aria-pressed')).toBe('false');
    button.click();

    expect(actions.like).toHaveBeenCalledWith(entry);
  });

  it('shows the pending dots in place of the thumb until the like settles', () => {
    const element = show(post());
    likeButton(element)!.click();
    fixture.detectChanges();

    expect(likeButton(element)!.querySelector('app-pending-dots')).not.toBeNull();
    expect(likeButton(element)!.getAttribute('aria-busy')).toBe('true');
    likeAnswer.complete();
    fixture.detectChanges();
    expect(likeButton(element)!.querySelector('app-pending-dots')).toBeNull();
  });

  it('marks a liked post pressed and filled', () => {
    const button = likeButton(show(post({ network: 'mastodon', isLiked: true })))!;

    expect(button.getAttribute('aria-label')).toBe('Unlike on Mastodon');
    expect(button.getAttribute('aria-pressed')).toBe('true');
    expect(button.classList).toContain('on');
  });

  describe('handedness', () => {
    const row = (element: HTMLElement) => element.querySelector('app-social-counts-row')!;

    it('keeps the row right-handed until the account says otherwise', () => {
      expect(row(show(post())).classList).not.toContain('left-handed');
    });

    it('mirrors the row for a left-handed account', () => {
      TestBed.inject(HandednessService).set('left');

      expect(row(show(post())).classList).toContain('left-handed');
    });
  });

  describe('reply', () => {
    const replyButton = (element: HTMLElement) =>
      element.querySelector('button.reply') as HTMLButtonElement | null;

    it('opens the composer for the post from the replies count', () => {
      const entry = anEntry({
        id: 1,
        social: { network: 'bluesky', isLiked: false, canLike: true, isOwn: false },
      });
      show(entry);
      const button = replyButton(
        settle(
          loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
        ),
      )!;

      expect(button.getAttribute('aria-label')).toBe('Add comment, 7 replies');
      button.click();

      expect(responses.reply).toHaveBeenCalledWith(
        expect.objectContaining({ id: 1 }),
        'bluesky',
        null,
      );
    });

    it('offers the reply disabled, with its reason, on a post the author closed', () => {
      show(post());
      const button = replyButton(
        settle(
          loaded({}, false, {
            isReposted: false,
            canRepost: true,
            canReply: false,
            canQuote: true,
          }),
        ),
      )!;
      button.click();

      expect(button.getAttribute('aria-disabled')).toBe('true');
      expect(button.title).toBe('The author limits who can reply');
      expect(responses.reply).not.toHaveBeenCalled();
    });

    it('sits just left of the like, with the replies icon of the lists', () => {
      show(post());
      const element = settle(
        loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
      );
      const button = replyButton(element)!;

      expect(button.nextElementSibling).toBe(likeButton(element));
      expect(button.querySelector('app-icon')?.textContent?.trim()).toBe('chat_bubble');
    });

    it('stays a plain count until the network says what the reader may do', () => {
      show(post());

      expect(replyButton(settle(loaded()))).toBeNull();
    });
  });

  describe('quote', () => {
    const quoteButton = (element: HTMLElement) =>
      element.querySelector('button.quote') as HTMLButtonElement | null;

    it('turns the quotes count into a button that opens the composer for a quote', () => {
      show(
        anEntry({
          id: 1,
          excerpt: 'Big news',
          social: {
            network: 'bluesky',
            isLiked: false,
            canLike: true,
            isOwn: false,
          },
        }),
      );
      const button = quoteButton(
        settle(
          loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
        ),
      )!;

      expect(button.getAttribute('aria-label')).toBe('Quote on Bluesky, 2 quotes');
      expect(button.querySelector('.number')?.textContent?.trim()).toBe('2');
      button.click();

      expect(responses.quote).toHaveBeenCalledWith(
        expect.objectContaining({ id: 1 }),
        'bluesky',
        null,
      );
    });

    it('offers the quote disabled, with its reason, on a post the author keeps from quotes', () => {
      show(post());
      const button = quoteButton(
        settle(
          loaded({}, false, {
            isReposted: false,
            canRepost: true,
            canReply: true,
            canQuote: false,
          }),
        ),
      )!;
      button.click();

      expect(button.getAttribute('aria-disabled')).toBe('true');
      expect(button.title).toBe('The author doesn’t allow quotes of this post');
      expect(responses.quote).not.toHaveBeenCalled();
    });

    it('shows Mastodon, which counts no quotes, a quote button without a number', () => {
      show(post({ network: 'mastodon' }));
      const button = quoteButton(
        settle(
          loaded({ quotes: null }, false, {
            isReposted: false,
            canRepost: true,
            canReply: true,
            canQuote: true,
          }),
        ),
      )!;

      expect(button.querySelector('.number')).toBeNull();
      expect(button.getAttribute('aria-label')).toBe('Quote on Mastodon');
    });

    it('stays a plain count until the network says what the reader may do', () => {
      show(post());

      expect(quoteButton(settle(loaded()))).toBeNull();
    });
  });

  describe('repost', () => {
    it('stays a plain count until the network says what the reader did', () => {
      show(post());
      const element = settle(loaded());

      expect(repostButton(element)).toBeNull();
      expect(labels(element)[0]).toBe('5 reposts');
    });

    it('turns the repost count into the first button once the network answers', () => {
      show(post());
      const element = settle(
        loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
      );
      const button = repostButton(element)!;

      expect(labels(element)).toEqual([]);
      expect(element.querySelector('.row')!.firstElementChild?.tagName).toBe('APP-REPOST-BUTTON');
      expect(button.querySelector('.number')?.textContent?.trim()).toBe('5');
      expect(button.getAttribute('aria-label')).toBe('Repost on Bluesky, 5 reposts');
      expect(button.classList).not.toContain('on');
    });

    it('marks a reposted post', () => {
      show(post({ network: 'mastodon' }));
      const button = repostButton(
        settle(
          loaded({}, false, { isReposted: true, canRepost: true, canReply: true, canQuote: true }),
        ),
      )!;

      expect(button.getAttribute('aria-label')).toBe('Undo boost on Mastodon, 5 boosts');
      expect(button.classList).toContain('on');
    });

    it('reposts through the counts service', () => {
      const entry = post();
      show(entry);
      const element = settle(
        loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
      );
      repostButton(element)!.click();
      fixture.detectChanges();

      const item = document.querySelector('[role="menuitem"]') as HTMLButtonElement;
      expect(item.textContent).toContain('Repost on Bluesky');
      item.click();

      expect(service.toggleRepost).toHaveBeenCalledWith(entry);
    });

    it('quotes the post from the repost menu', () => {
      show(
        anEntry({
          id: 1,
          excerpt: 'Big news',
          social: {
            network: 'bluesky',
            isLiked: false,
            canLike: true,
            isOwn: false,
          },
        }),
      );
      repostButton(
        settle(
          loaded({}, false, { isReposted: false, canRepost: true, canReply: true, canQuote: true }),
        ),
      )!.click();
      fixture.detectChanges();
      document.querySelectorAll<HTMLButtonElement>('[role="menuitem"]')[1].click();

      expect(responses.quote).toHaveBeenCalledWith(
        expect.objectContaining({ id: 1 }),
        'bluesky',
        null,
      );
    });
  });
});
