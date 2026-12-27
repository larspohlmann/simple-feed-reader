import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { OverlayContainer } from '@angular/cdk/overlay';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { EntryRowComponent } from './entry-row.component';
import { EntryActionsComponent } from '../../entry/entry-actions/entry-actions.component';
import { EntryDto, ImageRenditionDto } from '../../models';
import { ListItem, leadOf, storyOf } from '../../state/list-item';
import { StoryArticleDto } from '../../trending/trending.models';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { neverRecoveringImageProxy } from '../../../../testing/image-proxy-testing';
import { describeShortMarking } from '../../../../testing/short-marking-testing';
import { describePortraitCover } from '../../../../testing/portrait-cover-testing';
import { aLinkCard, anEntry, aStory, aStoryArticle } from '../../../../testing/entry-testing';
import { aThreadPost } from '../../../../testing/thread-testing';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { authorlessHomePost, holdUnrenamedHome } from '../../../../testing/unrenamed-home-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import { provideStoryContext } from '../../../../testing/story-context-testing';
import { provideSocialAccounts } from '../../../../testing/social-accounts-testing';
import { provideOpenStory } from '../../../../testing/open-story-testing';

const entryActions = {
  favorite: jest.fn(),
  keep: jest.fn(),
  toggleRead: jest.fn(),
  open: jest.fn(),
};

beforeEach(() => {
  Object.values(entryActions).forEach((spy) => spy.mockReset());
});

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    title: 'Hello',
    url: 'https://x/1',
    summary: '<p>Summary text</p>',
    excerpt: 'Summary text',
    imageUrl: 'https://cdn.test/a.jpg',
    publishedAt: '2026-07-22T11:00:00Z',
    source: 'heise',
    ...over,
  });

function mount(item: ListItem) {
  TestBed.configureTestingModule({
    providers: [provideStoryContext(storyOf(item)).provider],
  });
  return createRow(item);
}

function createRow(item: ListItem) {
  const fixture = TestBed.createComponent(EntryRowComponent);
  fixture.componentRef.setInput('entry', leadOf(item));
  fixture.detectChanges();
  return fixture;
}

/** jsdom does not fire `click` for a focused button's Enter/Space itself, so
 *  this reproduces it: Enter's click follows keydown, Space's follows keyup —
 *  skipped once that governing event's default was prevented. */
function pressEnter(target: HTMLElement): void {
  const keydown = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
  target.dispatchEvent(keydown);
  if (!keydown.defaultPrevented) {
    target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
  }
}

function pressSpace(target: HTMLElement): void {
  const keydown = new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
  target.dispatchEvent(keydown);
  const keyup = new KeyboardEvent('keyup', { key: ' ', bubbles: true, cancelable: true });
  target.dispatchEvent(keyup);
  if (!keydown.defaultPrevented && !keyup.defaultPrevented) {
    target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
  }
}

describe('EntryRowComponent', () => {
  it('links an author source out to their profile and shows their avatar', () => {
    const fixture = mount(
      entry({
        poster: {
          name: 'Bob',
          url: 'https://bsky.app/profile/bob',
          imageUrl: 'https://cdn.example/bob.png',
        },
      }),
    );
    const link: HTMLAnchorElement = fixture.nativeElement.querySelector('.meta a');

    expect(link.getAttribute('href')).toBe('https://bsky.app/profile/bob');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener noreferrer');
    expect(link.textContent).toContain('Bob');
    expect(fixture.nativeElement.querySelector('.meta img.avatar')).not.toBeNull();
  });

  it('keeps a plain source label when the entry has no profile', () => {
    const meta: HTMLElement = mount(entry()).nativeElement.querySelector('.meta');

    expect(meta.querySelector('a')).toBeNull();
    expect(meta.textContent).toContain('heise');
  });

  describeShortMarking((over) => mount(entry(over)));
  describePortraitCover((over) => mount(entry(over)));

  let imageProxy: ReturnType<typeof neverRecoveringImageProxy>;

  beforeEach(() => {
    imageProxy = neverRecoveringImageProxy();
    TestBed.configureTestingModule({
      imports: [EntryRowComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        { provide: ImageProxyService, useValue: imageProxy },
        provideRouter([]),
      ],
    });
  });

  describe('the time of a post of the rise (#3306)', () => {
    const marked = (element: HTMLElement) =>
      Array.from(element.querySelectorAll('.rising'), (node) => node.className);
    const mountInStory = (rising: boolean): HTMLElement => {
      TestBed.configureTestingModule({ providers: [provideOpenStory(() => rising)] });
      return mount(entry()).nativeElement;
    };

    it('is marked, and nothing else is', () => {
      expect(marked(mountInStory(true))).toEqual(['when rising']);
    });

    it('is not marked for an older post', () => {
      expect(marked(mountInStory(false))).toEqual([]);
    });

    it('is not marked outside a story page', () => {
      expect(marked(mount(entry()).nativeElement)).toEqual([]);
    });
  });

  it('keeps one space on either side of the time', () => {
    const meta: HTMLElement = mount(entry()).nativeElement.querySelector('.meta');
    const when = meta.querySelector('.when')!;

    expect(when.textContent).toBe(when.textContent!.trim());
    expect(when.previousSibling!.textContent).toBe(' · ');
    expect(when.nextSibling!.textContent).toBe(' ');
  });

  it('renders no story pieces without a story context', () => {
    const element = mount(entry()).nativeElement as HTMLElement;

    expect(element.querySelector('app-story-source-count')).toBeNull();
    expect(element.querySelector('app-story-sharers')).toBeNull();
    expect(element.querySelector('app-story-actions')).toBeNull();
  });

  it("names who shared a row's article outside a story (#2698)", () => {
    const element = mount(
      entry({
        foldedShares: [
          anEntry({ id: 8, poster: { name: 'Ann', url: null, imageUrl: null } }),
          anEntry({ id: 9, poster: { name: 'Ben', url: null, imageUrl: null } }),
        ],
      }),
    ).nativeElement as HTMLElement;

    const sharers = element.querySelectorAll('app-story-sharers .sharer .name');
    expect(Array.from(sharers).map((sharer) => sharer.textContent!.trim())).toEqual(['Ann', 'Ben']);
  });

  it('renders no sharer pills for a row without shares (#2698)', () => {
    const element = mount(entry({ foldedShares: [] })).nativeElement as HTMLElement;

    expect(element.querySelector('app-story-sharers')).toBeNull();
  });

  describe('a Trending lead (#2017)', () => {
    const lead = (others: StoryArticleDto[] = []) =>
      aStory({
        outletCount: 7,
        viewed: false,
        shareCount: 0,
        articles: [aStoryArticle(entry()), ...others],
      });

    it("leaves the story's counts to its title card", () => {
      const element = mount(lead()).nativeElement as HTMLElement;

      expect(element.querySelector('app-story-source-count')).toBeNull();
    });

    it('names who shared the lead article', () => {
      const element = mount(
        aStory({
          outletCount: 7,
          viewed: false,
          shareCount: 2,
          articles: [
            aStoryArticle({
              ...entry(),
              shares: [
                anEntry({ id: 8, poster: { name: 'Ann', url: null, imageUrl: null } }),
                anEntry({ id: 9, poster: { name: 'Ben', url: null, imageUrl: null } }),
              ],
            }),
          ],
        }),
      ).nativeElement as HTMLElement;

      const sharers = element.querySelectorAll('app-story-sharers .sharer .name');
      expect(Array.from(sharers).map((sharer) => sharer.textContent!.trim())).toEqual([
        'Ann',
        'Ben',
      ]);
    });

    it('drops the unread dot once another outlet was opened', () => {
      const opened = aStoryArticle({ id: 5, isViewed: true });
      const element = mount(lead([opened])).nativeElement as HTMLElement;

      expect(element.querySelector('.meta .dot')!.classList).not.toContain('on');
    });

    it('lists the other outlets under Also covered by', () => {
      const other = aStoryArticle({ id: 5, source: 'Spiegel' });
      const element = mount(lead([other])).nativeElement as HTMLElement;
      const foot = element.querySelector('.also-foot')!;

      expect(foot.querySelector('.lead')!.textContent!.trim()).toBe('Also covered by');
      expect(foot.textContent).toContain('Spiegel');
    });
  });

  it("names an authorless Home post by the Home's label", () => {
    const item = authorlessHomePost(7);
    TestBed.configureTestingModule({ providers: [provideStoryContext(null).provider] });
    holdUnrenamedHome(7);
    const element = createRow(item).nativeElement as HTMLElement;

    expect(element.querySelector('.meta')?.textContent).toContain('Home@bsky');
  });

  it('renders title, source, snippet and the https thumbnail', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.title')!.textContent).toContain('Hello');
    expect(element.querySelector('.meta')!.textContent).toContain('heise');
    expect(element.querySelector('.snippet')!.textContent).toContain('Summary text');
    expect(element.querySelector('img.thumb')!.getAttribute('src')).toBe('https://cdn.test/a.jpg');
  });

  it('shows a post its own text as the title and renders no snippet', () => {
    const element = mount(entry({ titleDerived: true, title: 'Body', excerpt: 'Body and more' }))
      .nativeElement as HTMLElement;
    const title = element.querySelector('.title')!;
    expect(title.textContent).toContain('Body and more');
    expect(title.classList).toContain('post');
    expect(element.querySelector('.snippet')).toBeNull();
  });

  it('renders no title element for an untitled entry', () => {
    const element = mount(entry({ title: '', excerpt: '' })).nativeElement as HTMLElement;

    expect(element.querySelector('.title')).toBeNull();
  });

  it('keeps title and snippet for an ordinary entry', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.title')!.classList).not.toContain('post');
    expect(element.querySelector('.snippet')).not.toBeNull();
  });

  it('omits the thumbnail when the entry has no persisted image', () => {
    const element = mount(entry({ imageUrl: null })).nativeElement as HTMLElement;
    expect(element.querySelector('img.thumb')).toBeNull();
  });

  it('shows the persisted imageUrl', () => {
    const element = mount(entry({ imageUrl: 'https://cdn.test/hero.jpg' }))
      .nativeElement as HTMLElement;
    expect(element.querySelector('img.thumb')!.getAttribute('src')).toBe(
      'https://cdn.test/hero.jpg',
    );
  });

  it('hides a thumbnail that fails to load, without a proxy retry', () => {
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    element.querySelector('img.thumb')!.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(element.querySelector('img.thumb')).toBeNull();
    expect(imageProxy.attempts).toEqual([]);
  });

  it('ends on the shared meta line below the image and text, with md actions', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    const meta = element.querySelector('app-entry-meta')!;
    expect(meta.previousElementSibling?.querySelector('img.thumb')).not.toBeNull();
    expect(meta.querySelector('app-entry-actions')!.classList).toContain('glyph-md');
  });

  it('moves the thumbnail to the left when imageSide is left', () => {
    const fixture = mount(entry());
    fixture.componentRef.setInput('imageSide', 'left');
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.row')!.classList).toContain('img-left');
  });

  it('emits actions and open', () => {
    const fixture = mount(entry());
    const out = { favorite: 0, keep: 0, read: 0, open: 0 };
    entryActions.favorite.mockImplementation(() => out.favorite++);
    entryActions.keep.mockImplementation(() => out.keep++);
    entryActions.toggleRead.mockImplementation(() => out.read++);
    entryActions.open.mockImplementation(() => out.open++);
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('[aria-label="Favorite"]') as HTMLButtonElement).click();
    (element.querySelector('[aria-label="Keep"]') as HTMLButtonElement).click();
    (element.querySelector('[aria-label="Toggle read"]') as HTMLButtonElement).click();
    (element.querySelector('.row') as HTMLElement).click();
    expect(out).toEqual({ favorite: 1, keep: 1, read: 1, open: 1 });
  });

  it('keeps the list its larger md action glyphs', () => {
    const actions = mount(entry()).debugElement.query(By.directive(EntryActionsComponent));
    expect(actions.componentInstance.size()).toBe('md');
  });

  it('favorites exactly once on Enter over an action, and does not open the entry', () => {
    const fixture = mount(entry());
    const out = { favorite: 0, open: 0 };
    entryActions.favorite.mockImplementation(() => out.favorite++);
    entryActions.open.mockImplementation(() => out.open++);

    pressEnter(fixture.nativeElement.querySelector('[aria-label="Favorite"]') as HTMLElement);
    fixture.detectChanges();

    expect(out).toEqual({ favorite: 1, open: 0 });
  });

  it('favorites exactly once on Space over an action, and does not open the entry', () => {
    const fixture = mount(entry());
    const out = { favorite: 0, open: 0 };
    entryActions.favorite.mockImplementation(() => out.favorite++);
    entryActions.open.mockImplementation(() => out.open++);

    pressSpace(fixture.nativeElement.querySelector('[aria-label="Favorite"]') as HTMLElement);
    fixture.detectChanges();

    expect(out).toEqual({ favorite: 1, open: 0 });
  });

  it('renders a pill for each saved search the entry belongs to (#1118)', () => {
    const element = mount(entry({ savedSearches: [{ id: 1, slug: '1-climate', term: 'climate' }] }))
      .nativeElement as HTMLElement;
    const pill = element.querySelector('a.pill.saved-search')!;
    expect(pill.textContent).toContain('climate');
    expect(pill.getAttribute('href')).toContain('/searches/saved/1-climate');
  });

  it('renders no saved-search pill when the entry matches none (#1118)', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('a.pill.saved-search')).toBeNull();
    expect(element.querySelector('.saved-search-pill')).toBeNull();
  });

  it('exposes its entry id on the host element', () => {
    const fixture = mount(entry({ id: 4242 }));
    expect(fixture.nativeElement.getAttribute('data-entry-id')).toBe('4242');
  });

  it('bubbles open for a duplicate copy through the footer', () => {
    const dup = entry({ id: 9, source: 'NDR SH' });
    const fixture = mount(entry({ duplicates: [dup] }));
    const opened = jest.fn();
    entryActions.open.mockImplementation(opened);
    (
      fixture.nativeElement.querySelector('app-entry-duplicates .also-entry') as HTMLElement
    ).click();
    fixture.detectChanges();
    const overlay = TestBed.inject(OverlayContainer).getContainerElement();
    (overlay.querySelector('.dup-popover app-entry-row .row') as HTMLElement).click();
    expect(opened).toHaveBeenCalledWith(dup);
    expect(opened).toHaveBeenCalledTimes(1);
  });

  it('offers its renditions to the browser at the 88×66 cover box, up to a 2:1 picture', () => {
    const renditions: ImageRenditionDto[] = [
      { url: 'https://cdn.test/a-150.jpg', width: 150 },
      { url: 'https://cdn.test/a-300.jpg', width: 300 },
    ];
    const element = mount(entry({ imageRenditions: renditions })).nativeElement as HTMLElement;
    const img = element.querySelector('img.thumb') as HTMLImageElement;
    expect(img.getAttribute('srcset')).toBe(
      'https://cdn.test/a-150.jpg 150w, https://cdn.test/a-300.jpg 300w',
    );
    expect(img.getAttribute('sizes')).toBe('132px');
  });

  describe('self-reply thread', () => {
    const navigation = { layer: jest.fn(), openAlone: jest.fn() };

    function mountThread(thread: EntryDto['thread']): HTMLElement {
      TestBed.configureTestingModule({
        providers: [
          provideSocialAccounts(),
          provideAccountIdentity(),
          ...provideEntryActionsContext(),
          { provide: LinkReaderNavigation, useValue: navigation },
        ],
      });
      return mount(entry({ id: 9, thread })).nativeElement as HTMLElement;
    }

    it('draws a thread post per reply', () => {
      const element = mountThread([aThreadPost({ text: 'One' }), aThreadPost({ text: 'Two' })]);

      expect(element.querySelectorAll('app-thread-line-post')).toHaveLength(2);
      expect(element.querySelector('.snippet')).not.toBeNull();
    });

    it('draws no thread line without replies', () => {
      expect(mountThread([]).querySelector('app-thread-line')).toBeNull();
    });

    it('opens a reply’s card alone', () => {
      const replyCard = aLinkCard({ url: 'https://reply.test/' });
      const element = mountThread([aThreadPost({ linkCard: replyCard })]);

      element.querySelector<HTMLButtonElement>('button.open-in-reader')!.click();

      expect(navigation.openAlone).toHaveBeenCalledWith(replyCard);
    });
  });
});
