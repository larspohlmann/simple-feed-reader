import { provideSocialAccounts } from '../../../../../testing/social-accounts-testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { EntryDto } from '../../../models';
import {
  StoryArticleDto,
  TrendingStoryDto,
  TrendingWindow,
} from '../../../trending/trending.models';
import { StorySourcesComponent } from './story-sources.component';
import { provideTranslocoTesting } from '../../../../../testing/transloco-testing';
import { EntryActionHandler } from '../../../entry/entry-actions/entry-action-handler';
import { aLinkCard, anEntry, aStory, aStoryArticle } from '../../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../../testing/account-identity-testing';
import { LinkReaderNavigation } from '../../../shell/link-reader-navigation.service';
import { provideConnectivityForTest } from '../../../../../testing/connectivity-testing';
import { ListContext } from '../../../state/list-context';

const open = jest.fn();
const navigation = { layer: jest.fn(), openAlone: jest.fn() };
let fixture: ComponentFixture<StorySourcesComponent>;

beforeEach(() => {
  open.mockReset();
  navigation.layer.mockReset();
  navigation.openAlone.mockReset();
});

function mount(
  story: TrendingStoryDto,
  reader: Partial<LinkReaderNavigation> | null = navigation,
  window: TrendingWindow = 'day',
): HTMLElement {
  TestBed.configureTestingModule({
    imports: [StorySourcesComponent, provideTranslocoTesting()],
    providers: [
      provideConnectivityForTest(),
      provideSocialAccounts(),
      provideAccountIdentity(),
      { provide: EntryActionHandler, useValue: { open } },
      ...(reader ? [{ provide: LinkReaderNavigation, useValue: reader }] : []),
      provideRouter([]),
      { provide: ListContext, useValue: { selection: signal({ kind: 'trending', window }) } },
    ],
  });
  fixture = TestBed.createComponent(StorySourcesComponent);
  fixture.componentRef.setInput('story', story);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

function expand(element: HTMLElement): void {
  element.querySelector<HTMLButtonElement>('.toggle')!.click();
  fixture.detectChanges();
}

const storyWith = (others: StoryArticleDto[]): TrendingStoryDto =>
  aStory({
    outletCount: others.length + 1,
    viewed: false,
    shareCount: 0,
    articles: [aStoryArticle(), ...others],
  });

const copies = [
  aStoryArticle({
    id: 2,
    source: 'NDR',
    title: 'Storm hits the coast',
    imageUrl: 'https://img/2.jpg',
  }),
  aStoryArticle({ id: 3, source: 'taz', title: 'Coast braces for storm', imageUrl: null }),
];

describe("a Trending story's sources (#2128)", () => {
  const onTrending = (story: TrendingStoryDto) => mount(story);

  it('holds only the toggle, leaving counts and actions to the title card (#2435)', () => {
    const sources = onTrending(storyWith(copies)).querySelector('.more-sources')!;

    expect(sources.firstElementChild!.classList.contains('toggle')).toBe(true);
    expect(sources.querySelector('app-story-actions')).toBeNull();
    expect(sources.querySelector('app-story-source-count')).toBeNull();
  });

  it('marks the toggle with the Trending icon', () => {
    const toggle = onTrending(storyWith(copies)).querySelector('.more-sources .toggle')!;

    expect(toggle.querySelector('app-icon')!.textContent!.trim()).toBe('trending_up');
  });

  it('shows no sources line for a story with no other articles', () => {
    expect(onTrending(storyWith([])).querySelector('.more-sources')).toBeNull();
  });
});

it('counts the other sources on one collapsed line', () => {
  const element = mount(storyWith(copies));

  const toggle = element.querySelector('.toggle')!;
  expect(toggle.textContent).toContain('2');
  expect(toggle.getAttribute('aria-expanded')).toBe('false');
  expect(element.querySelector('.mini')).toBeNull();
});

it("counts a story's other articles, not its sources, on the toggle", () => {
  expect(mount(storyWith(copies)).querySelector('.toggle')!.textContent).toContain('2 more');
});

it('counts a single other article too', () => {
  expect(mount(storyWith([copies[0]])).querySelector('.toggle')!.textContent).toContain('1 more');
});

it('shows an article no followed outlet carries as the card its posts share', () => {
  const sharedArticle = aStoryArticle({
    id: 4,
    titleDerived: true,
    excerpt: 'wow, look at this',
    imageUrl: null,
    linkCards: [
      aLinkCard({
        title: 'Keepers strike at dawn',
        description: 'The lighthouse keepers walked out.',
        imageUrl: 'https://img/card.jpg',
      }),
    ],
    shares: [anEntry({ id: 9 })],
  });
  const element = mount(storyWith([sharedArticle]));
  expand(element);

  const mini = element.querySelector('.mini')!;
  expect(mini.querySelector('.title')!.textContent).toContain('Keepers strike at dawn');
  expect(mini.querySelector('.dek')!.textContent).toContain('The lighthouse keepers walked out.');
  expect(mini.querySelector('img.thumb')!.getAttribute('src')).toBe('https://img/card.jpg');
});

it('expands to one mini card per source, naming its feed and title', () => {
  const element = mount(storyWith(copies));
  expand(element);

  const minis = element.querySelectorAll('.mini');
  expect(minis.length).toBe(2);
  expect(minis[0].querySelector('.feed')!.textContent).toContain('NDR');
  expect(minis[0].querySelector('.title')!.textContent).toContain('Storm hits the coast');
  expect(element.querySelector('.toggle')!.getAttribute('aria-expanded')).toBe('true');
});

it('names a copy by its poster when someone other than the feed posted it', () => {
  const post = aStoryArticle({
    id: 4,
    source: 'Home',
    poster: { name: 'Hank Green', url: null, imageUrl: null },
  });
  const element = mount(storyWith([post]));
  expand(element);

  expect(element.querySelector('.mini .feed')!.textContent).toContain('Hank Green');
});

it("shows a source's picture as its thumbnail, its favicon when it has none", () => {
  const element = mount(storyWith(copies));
  expand(element);

  const [withImage, withoutImage] = Array.from(element.querySelectorAll('.mini'));
  expect(withImage.querySelector('img.thumb')!.getAttribute('src')).toBe('https://img/2.jpg');
  expect(withoutImage.querySelector('img.thumb')).toBeNull();
  expect(withoutImage.querySelector('.thumb app-favicon')).not.toBeNull();
});

it("loads a source's picture asynchronously and without a referrer", () => {
  const element = mount(storyWith(copies));
  expand(element);

  const thumb = element.querySelector('img.thumb')!;
  expect(thumb.getAttribute('referrerpolicy')).toBe('no-referrer');
  expect(thumb.getAttribute('decoding')).toBe('async');
});

const withRenditions = aStoryArticle({
  id: 7,
  source: 'BBC',
  title: 'Raman wins',
  imageUrl: 'https://img/7.jpg',
  imageRenditions: [{ url: 'https://img/7-240.jpg', width: 240 }],
});

function breakThumb(element: HTMLElement, index: number): void {
  element
    .querySelectorAll('.mini')
    [index].querySelector('img.thumb')!
    .dispatchEvent(new Event('error'));
  fixture.detectChanges();
}

it("loads the smallest rendition that covers a mini card's picture", () => {
  const element = mount(storyWith([withRenditions]));
  expand(element);

  const thumb = element.querySelector('img.thumb')!;
  expect(thumb.getAttribute('srcset')).toContain('https://img/7-240.jpg 240w');
  expect(thumb.getAttribute('sizes')).toBe('104px');
});

it('retries the plain picture when its rendition fails to load', () => {
  const element = mount(storyWith([withRenditions]));
  expand(element);
  expect(element.querySelector('img.thumb')!.getAttribute('srcset')).not.toBeNull();

  breakThumb(element, 0);

  const thumb = element.querySelector('img.thumb')!;
  expect(thumb.getAttribute('srcset')).toBeNull();
  expect(thumb.getAttribute('src')).toBe('https://img/7.jpg');
});

it('shows the favicon box on the one card whose picture fails to load', () => {
  const element = mount(storyWith([copies[0], withRenditions]));
  expand(element);

  breakThumb(element, 0);

  const [broken, intact] = Array.from(element.querySelectorAll('.mini'));
  expect(broken.querySelector('img.thumb')).toBeNull();
  expect(broken.querySelector('.thumb app-favicon')).not.toBeNull();
  expect(intact.querySelector('img.thumb')).not.toBeNull();
});

it('collapses again on a second click', () => {
  const element = mount(storyWith(copies));
  expand(element);
  expand(element);

  expect(element.querySelector('.mini')).toBeNull();
});

/** Mounts the footer inside a card that records whether an event of `type` reached it. */
function mountOnCard(type: 'click' | 'keydown'): { element: HTMLElement; reached: jest.Mock } {
  return mountOnCardWith(type, storyWith(copies));
}

function mountOnCardWith(
  type: 'click' | 'keydown',
  story: TrendingStoryDto,
): { element: HTMLElement; reached: jest.Mock } {
  const card = document.createElement('div');
  const reached = jest.fn();
  card.addEventListener(type, reached);
  const element = mount(story);
  card.appendChild(element);
  return { element, reached };
}

it('opens the source a mini card shows, and not the card it sits on', () => {
  const { element, reached } = mountOnCard('click');
  expand(element);
  reached.mockReset();

  element.querySelectorAll<HTMLButtonElement>('.mini .face')[1].click();

  expect(open).toHaveBeenCalledWith(copies[1]);
  expect(reached).not.toHaveBeenCalled();
});

it("keeps the toggle's click from opening the card it sits on", () => {
  const { element, reached } = mountOnCard('click');

  expand(element);

  expect(reached).not.toHaveBeenCalled();
});

it.each([
  ['.toggle', 'Enter'],
  ['.toggle', ' '],
  ['.mini .face', 'Enter'],
  ['.mini .face', ' '],
])('keeps a "%s" key "%s" from reaching the card', (selector, key) => {
  const { element, reached } = mountOnCard('keydown');
  expand(element);

  element
    .querySelector(selector)!
    .dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));

  expect(reached).not.toHaveBeenCalled();
});

it("shows each source's dek under its title", () => {
  const withDek = aStoryArticle({
    id: 5,
    source: 'BBC',
    title: 'Raman wins',
    excerpt: 'A second big win.',
  });
  const element = mount(storyWith([withDek]));
  expand(element);

  expect(element.querySelector('.mini .dek')!.textContent).toContain('A second big win.');
});

it('leaves out the dek line when a source has none', () => {
  const bare = aStoryArticle({ id: 6, source: 'CBC', title: 'New mayor', excerpt: '' });
  const element = mount(storyWith([bare]));
  expand(element);

  expect(element.querySelector('.mini .dek')).toBeNull();
});

it("puts the source's favicon in its byline", () => {
  const element = mount(storyWith(copies));
  expand(element);

  expect(element.querySelector('.mini .byline app-favicon')).not.toBeNull();
});

const poster = (id: number, name: string): EntryDto =>
  anEntry({
    id,
    titleDerived: true,
    excerpt: `${name} on the ruling`,
    poster: { name, url: null, imageUrl: null },
  });

const shareLed = (card: Parameters<typeof aLinkCard>[0], shares: EntryDto[]): StoryArticleDto =>
  aStoryArticle({
    id: 8,
    titleDerived: true,
    excerpt: 'look at this',
    poster: { name: 'CharlesDarwin', url: null, imageUrl: null },
    linkCards: [aLinkCard(card)],
    shares,
  });

it("shows a pill for each account that shared a mini card's article, apart from its link", () => {
  const element = mount(
    storyWith([shareLed({}, [poster(10, 'CharlesDarwin'), poster(11, 'Rosalind')])]),
  );
  expand(element);

  const mini = element.querySelector('.mini')!;
  expect(mini.querySelector('.face app-story-sharers')).toBeNull();
  const pills = Array.from(mini.querySelectorAll('app-story-sharers .sharer .name'));
  expect(pills.map((pill) => pill.textContent!.trim())).toEqual(['CharlesDarwin', 'Rosalind']);
});

it('opens the post a sharer pill stands for, and not the card it sits on', () => {
  const second = poster(11, 'Rosalind');
  const { element, reached } = mountOnCardWith(
    'click',
    storyWith([shareLed({}, [poster(10, 'CharlesDarwin'), second])]),
  );
  expand(element);
  reached.mockReset();

  element.querySelectorAll<HTMLButtonElement>('.mini app-story-sharers .sharer')[1].click();

  expect(open).toHaveBeenCalledWith(second);
  expect(reached).not.toHaveBeenCalled();
});

it('shows sharer pills on an outlet mini card posts share too', () => {
  const shared = aStoryArticle({ id: 12, source: 'NDR', shares: [poster(10, 'Ann')] });
  const element = mount(storyWith([shared]));
  expand(element);

  expect(element.querySelector('.mini app-story-sharers .sharer')!.textContent).toContain('Ann');
});

it('leaves out the sharer pills on a mini card no post shares', () => {
  const element = mount(storyWith(copies));
  expand(element);

  expect(element.querySelector('.mini app-story-sharers .sharers')).toBeNull();
});

const cardUrl = 'https://edition.cnn.com/2026/11/14/politics/judge';

it.each([
  ['.mini a.face', 'Enter'],
  ['.mini a.face', ' '],
  ['.mini', 'Enter'],
  ['.mini', ' '],
])('keeps a share-led "%s" key "%s" from reaching the card', (selector, key) => {
  const { element, reached } = mountOnCardWith(
    'keydown',
    storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])]),
  );
  expand(element);

  element
    .querySelector(selector)!
    .dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));

  expect(reached).not.toHaveBeenCalled();
});

it.each([
  ['a share-led', storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])])],
  ['an outlet', storyWith(copies)],
])("keeps a click on %s mini card's padding from opening the card it sits on", (_, story) => {
  const { element, reached } = mountOnCardWith('click', story);
  expand(element);
  reached.mockReset();

  element.querySelector<HTMLElement>('.mini')!.click();

  expect(open).not.toHaveBeenCalled();
  expect(reached).not.toHaveBeenCalled();
});

it('marks the reader overlay available only where the reader can open', () => {
  const story = storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])]);
  const withReader = mount(story);
  expand(withReader);
  expect(withReader.querySelector('.mini > app-open-in-reader.available')).not.toBeNull();

  TestBed.resetTestingModule();
  const withoutReader = mount(story, null);
  expand(withoutReader);
  expect(withoutReader.querySelector('.mini > app-open-in-reader.available')).toBeNull();
  expect(withoutReader.querySelector('.mini button.open-in-reader')).toBeNull();
});

it("shows no thumb box on a share-led mini card without a picture, never the sharer's icon", () => {
  const element = mount(
    storyWith([shareLed({ url: cardUrl, imageUrl: null }, [poster(10, 'Ann')])]),
  );
  expand(element);

  expect(element.querySelector('.mini .thumb')).toBeNull();
});

it('drops a broken picture on a share-led mini card without a thumb box', () => {
  const element = mount(
    storyWith([shareLed({ url: cardUrl, imageUrl: 'https://img/card.jpg' }, [poster(10, 'Ann')])]),
  );
  expand(element);

  breakThumb(element, 0);

  expect(element.querySelector('.mini .thumb')).toBeNull();
});

it('links a share-led mini card to the real article, in a new tab', () => {
  const element = mount(storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])]));
  expand(element);

  const face = element.querySelector<HTMLAnchorElement>('.mini a.face')!;
  expect(face.getAttribute('href')).toBe(cardUrl);
  expect(face.getAttribute('target')).toBe('_blank');
  expect(face.getAttribute('rel')).toBe('noopener noreferrer');
});

it("keeps a click on a share-led mini card's link from opening the card it sits on", () => {
  const { element, reached } = mountOnCardWith(
    'click',
    storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])]),
  );
  expand(element);
  reached.mockReset();
  const face = element.querySelector<HTMLAnchorElement>('.mini a.face')!;
  face.addEventListener('click', (event) => event.preventDefault());

  face.click();

  expect(open).not.toHaveBeenCalled();
  expect(reached).not.toHaveBeenCalled();
});

it("opens a share-led mini card's article in the reader from its overlay", () => {
  const { element, reached } = mountOnCardWith(
    'click',
    storyWith([shareLed({ url: cardUrl }, [poster(10, 'Ann')])]),
  );
  expand(element);
  reached.mockReset();

  element.querySelector<HTMLButtonElement>('.mini button.open-in-reader')!.click();

  expect(navigation.openAlone).toHaveBeenCalledWith(expect.objectContaining({ url: cardUrl }));
  expect(element.querySelector('.mini .face button.open-in-reader')).toBeNull();
  expect(reached).not.toHaveBeenCalled();
});

it('keeps an outlet mini card opening its entry, with no reader overlay', () => {
  const element = mount(storyWith(copies));
  expand(element);

  expect(element.querySelector('.mini button.face')).not.toBeNull();
  expect(element.querySelector('.mini button.open-in-reader')).toBeNull();
});

it('counts no shares in the byline, which the sharers line already does', () => {
  const element = mount(storyWith([shareLed({}, [poster(10, 'Ann'), poster(11, 'Ben')])]));
  expand(element);

  expect(element.querySelector('.mini .byline')!.textContent).not.toContain('share');
});

it("names a share-led mini card by its article's site, not the post that shared it", () => {
  const element = mount(storyWith([shareLed({ siteName: 'CNN' }, [poster(10, 'CharlesDarwin')])]));
  expand(element);

  expect(element.querySelector('.mini .feed')!.textContent!.trim()).toBe('CNN');
});

it('names a share-led mini card by its host when the card has no site name', () => {
  const element = mount(
    storyWith([
      shareLed({ siteName: '', url: 'https://edition.cnn.com/2026/11/14/politics/judge' }, [
        poster(10, 'CharlesDarwin'),
      ]),
    ]),
  );
  expand(element);

  expect(element.querySelector('.mini .feed')!.textContent!.trim()).toBe('edition.cnn.com');
});

it("names a share-led mini card by its host without the host's www.", () => {
  const element = mount(
    storyWith([shareLed({ siteName: '', url: 'https://www.cnn.com/a' }, [poster(10, 'Ann')])]),
  );
  expand(element);

  expect(element.querySelector('.mini .feed')!.textContent!.trim()).toBe('cnn.com');
});

it('keeps a dek that merely mentions a URL', () => {
  const element = mount(
    storyWith([
      shareLed({ description: 'Read more at https://cnn.com today' }, [poster(10, 'Ann')]),
    ]),
  );
  expand(element);

  expect(element.querySelector('.mini .dek')!.textContent).toContain('Read more at');
});

it('leads a link post with a title of its own by the card it shares, as a Lemmy link post', () => {
  const linkPost = aStoryArticle({
    id: 13,
    titleDerived: false,
    title: 'Judge halts plan',
    excerpt: cardUrl,
    poster: { name: 'CharlesDarwin', url: null, imageUrl: null },
    linkCards: [aLinkCard({ url: cardUrl, siteName: 'CNN', description: null })],
    shares: [poster(10, 'CharlesDarwin')],
  });
  const element = mount(storyWith([linkPost]));
  expand(element);

  expect(element.querySelector('.mini a.face')!.getAttribute('href')).toBe(cardUrl);
  expect(element.querySelector('.mini .feed')!.textContent!.trim()).toBe('CNN');
  expect(element.querySelector('.mini .dek')).toBeNull();
});

const aPost = (id: number, overrides: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    id,
    title: '',
    titleDerived: true,
    excerpt: `post ${id}`,
    poster: { name: 'Hauck & Bauer', url: null, imageUrl: null },
    social: { network: 'bluesky', isLiked: false, canLike: false, isOwn: false },
    ...overrides,
  });

const storyWithPosts = (others: StoryArticleDto[], posts: EntryDto[]): TrendingStoryDto => ({
  ...storyWith(others),
  posts,
});

const fivePosts = [20, 21, 22, 23, 24].map((id) => aPost(id));

const toggleText = (element: HTMLElement): string =>
  element.querySelector('.toggle .pill-label')!.textContent!.trim();

describe("a Trending story's posts without an article (#3237)", () => {
  it('counts the other articles and the posts on the toggle', () => {
    const element = mount(storyWithPosts(copies, [aPost(20)]));

    expect(toggleText(element)).toBe('3 more in the past 24h');
  });

  it('counts a single one in the singular', () => {
    expect(toggleText(mount(storyWithPosts([], [aPost(20)])))).toBe('1 more in the past 24h');
  });

  it('names the week on the week tab', () => {
    const element = mount(storyWithPosts(copies, [aPost(20)]), navigation, 'week');

    expect(toggleText(element)).toBe('3 more in the past 7 days');
  });

  it('shows the toggle for a story with posts and no other article', () => {
    const element = mount(storyWithPosts([], [aPost(20)]));
    expand(element);

    expect(element.querySelectorAll('.mini').length).toBe(1);
    expect(element.querySelector('.minis')!.firstElementChild!.className).toBe('posts-heading');
  });

  it('lists the posts under their own heading after the articles', () => {
    const element = mount(storyWithPosts([copies[0]], [aPost(20)]));
    expand(element);

    const [article, heading, post] = Array.from(element.querySelector('.minis')!.children);
    expect(article.querySelector('.title')!.textContent).toContain('Storm hits the coast');
    expect(heading.textContent!.trim()).toBe('Posts');
    expect(post.querySelector('.title')!.textContent).toContain('post 20');
  });

  it('shows no posts heading for a story without posts', () => {
    const element = mount(storyWith(copies));
    expand(element);

    expect(element.querySelector('.posts-heading')).toBeNull();
    expect(element.querySelector('.posts-more')).toBeNull();
  });

  it('names a post by its poster, with the network logo in its byline', () => {
    const element = mount(storyWithPosts([], [aPost(20)]));
    expand(element);

    expect(element.querySelector('.mini .byline .feed')!.textContent!.trim()).toBe('Hauck & Bauer');
    expect(element.querySelector('.mini .byline app-network-logo')).not.toBeNull();
  });

  it("shows the poster's avatar in a post's byline", () => {
    const avatar = 'https://img/avatar.jpg';
    const poster = { name: 'Hauck & Bauer', url: null, imageUrl: avatar };
    const element = mount(storyWithPosts([], [aPost(20, { poster })]));
    expand(element);

    expect(element.querySelector('.mini .byline app-favicon img')!.getAttribute('src')).toBe(
      avatar,
    );
  });

  it('opens a post, and not the card it sits on', () => {
    const post = aPost(20);
    const { element, reached } = mountOnCardWith('click', storyWithPosts([], [post]));
    expand(element);
    reached.mockReset();

    element.querySelector<HTMLButtonElement>('.mini .face')!.click();

    expect(open).toHaveBeenCalledWith(post);
    expect(reached).not.toHaveBeenCalled();
  });

  it('gives a post without text a title line', () => {
    const picture = aPost(20, { excerpt: '', imageUrl: 'https://img/20.jpg' });
    const element = mount(storyWithPosts([], [picture]));
    expand(element);

    expect(element.querySelector('.mini .title')!.textContent!.trim()).toBe('Hauck & Bauer');
  });

  const titleOfOnly = (post: EntryDto): string => {
    const element = mount(storyWithPosts([], [post]));
    expand(element);
    return element.querySelector('.mini .title')!.textContent!.trim();
  };
  const linkCards = [aLinkCard({ title: 'Storm hits the coast' })];

  it("titles a post that is a bare URL by its card's title", () => {
    const post = aPost(20, { excerpt: 'https://news.example/storm', linkCards });

    expect(titleOfOnly(post)).toBe('Storm hits the coast');
  });

  it("leaves a carded post's link line out of its title", () => {
    const post = aPost(20, { excerpt: 'Look at this\nhttps://news.example/storm', linkCards });

    expect(titleOfOnly(post)).toBe('Look at this');
  });

  it('keeps the text of a post without a card as it is', () => {
    const post = aPost(20, { excerpt: 'https://news.example/storm' });

    expect(titleOfOnly(post)).toBe('https://news.example/storm');
  });

  it("clamps a post's title and not an article's", () => {
    const element = mount(storyWithPosts([copies[0]], [aPost(20)]));
    expand(element);

    const [article, post] = Array.from(element.querySelectorAll('.mini .title'));
    expect(article.classList.contains('clamped')).toBe(false);
    expect(post.classList.contains('clamped')).toBe(true);
  });

  it('shows three posts first and the rest on "+2 more"', () => {
    const element = mount(storyWithPosts([], fivePosts));
    expand(element);
    expect(element.querySelectorAll('.mini').length).toBe(3);

    const more = element.querySelector<HTMLButtonElement>('.posts-more')!;
    expect(more.textContent!.trim()).toBe('+2 more');
    more.click();
    fixture.detectChanges();

    expect(element.querySelectorAll('.mini').length).toBe(5);
    expect(element.querySelector('.posts-more')).toBeNull();
  });

  it('counts every post on the toggle, the folded ones too', () => {
    expect(toggleText(mount(storyWithPosts([], fivePosts)))).toBe('5 more in the past 24h');
  });

  it.each(['click', 'Enter', ' '])('keeps "%s" on "+2 more" from reaching the card', (action) => {
    const type = action === 'click' ? 'click' : 'keydown';
    const { element, reached } = mountOnCardWith(type, storyWithPosts([], fivePosts));
    expand(element);
    reached.mockReset();

    const more = element.querySelector<HTMLButtonElement>('.posts-more')!;
    if (type === 'click') more.click();
    else more.dispatchEvent(new KeyboardEvent('keydown', { key: action, bubbles: true }));

    expect(reached).not.toHaveBeenCalled();
  });

  it('keeps a broken picture dropped when the story is rebuilt around the same entries', () => {
    const story = storyWithPosts([], [aPost(20, { imageUrl: 'https://img/20.jpg' })]);
    const element = mount(story);
    expand(element);
    breakThumb(element, 0);

    fixture.componentRef.setInput('story', { ...story, posts: [...story.posts] });
    fixture.detectChanges();

    expect(element.querySelector('.mini img.thumb')).toBeNull();
  });
});
