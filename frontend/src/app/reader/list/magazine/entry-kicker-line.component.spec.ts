import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { EntryKickerLineComponent } from './entry-kicker-line.component';
import { EntryDto } from '../../models';
import { TrendingStoryDto } from '../../trending/trending.models';
import { anEntry, aStory, aStoryArticle } from '../../../../testing/entry-testing';
import { authorlessHomePost, holdUnrenamedHome } from '../../../../testing/unrenamed-home-testing';
import { provideStoryContext } from '../../../../testing/story-context-testing';
import { provideSocialAccounts } from '../../../../testing/social-accounts-testing';
import { provideOpenStory } from '../../../../testing/open-story-testing';

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    publishedAt: new Date(Date.now() - 5 * 60_000).toISOString(),
    source: 'NDR.de - Das Beste am Norden - Radio - Fernsehen - Nachrichten',
    ...over,
  });

function mount(testEntry: EntryDto, inputs: Record<string, unknown> = {}, arrange?: () => void) {
  // Several cases mount twice to compare two states, and a configured TestBed
  // cannot be reconfigured once instantiated.
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    imports: [EntryKickerLineComponent, provideTranslocoTesting()],
    providers: [provideRouter([]), provideSocialAccounts()],
  });
  arrange?.();
  const fixture = TestBed.createComponent(EntryKickerLineComponent);
  fixture.componentRef.setInput('entry', testEntry);
  for (const [name, value] of Object.entries(inputs)) {
    fixture.componentRef.setInput(name, value);
  }
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('EntryKickerLineComponent', () => {
  it("names an authorless Home post by the Home's label", () => {
    const element = mount(authorlessHomePost(7), {}, () => holdUnrenamedHome(7));

    expect(element.querySelector('.source')?.textContent?.trim()).toBe('Home@bsky');
  });

  it('renders the source in full and the relative time beside it', () => {
    const element = mount(entry());

    expect(element.querySelector('.source')!.textContent).toBe(
      'NDR.de - Das Beste am Norden - Radio - Fernsehen - Nachrichten',
    );
    expect(element.querySelector('.when')!.textContent).toContain('5');
  });

  it('links an author source out to their profile, and keeps the in-app filter otherwise', () => {
    const external = mount(
      entry({
        poster: { name: 'Bob', url: 'https://bsky.app/profile/bob', imageUrl: null },
        subscriptionId: 4,
      }),
    ).querySelector<HTMLAnchorElement>('.source')!;
    const internal = mount(entry({ subscriptionId: 4 })).querySelector<HTMLAnchorElement>(
      '.source',
    )!;

    expect(external.getAttribute('href')).toBe('https://bsky.app/profile/bob');
    expect(external.target).toBe('_blank');
    expect(external.rel).toBe('noopener noreferrer');
    expect(internal.getAttribute('href')).toContain('subscription=4');
    expect(internal.target).toBe('');
  });

  it('shows the author avatar in place of the favicon', () => {
    const element = mount(
      entry({ poster: { name: 'Bob', url: null, imageUrl: 'https://cdn.example/bob.png' } }),
    );

    expect(element.querySelector('img.avatar')?.getAttribute('src')).toBe(
      'https://cdn.example/bob.png',
    );
  });

  it('fills the dot while the entry is unread, empties it once read', () => {
    expect(mount(entry()).querySelector('.dot')!.classList).toContain('on');
    expect(mount(entry({ isHidden: true })).querySelector('.dot')!.classList).not.toContain('on');
  });

  it('times an entry by its published date, falling back to when we ingested it', () => {
    const element = mount(entry({ publishedAt: null, createdAt: new Date().toISOString() }));

    expect(element.querySelector('.when')!.textContent).not.toBe('');
  });

  it('drops the source, its favicon and the separator when the caller suppresses it', () => {
    const element = mount(entry(), { showSource: false });

    expect(element.querySelector('.source')).toBeNull();
    expect(element.querySelector('app-favicon')).toBeNull();
    expect(element.querySelector('.separator')).toBeNull();
    expect(element.querySelector('.when')!.textContent).not.toBe('');
  });

  it('renders the read-indicator dot after the time (#486)', () => {
    const element = mount(entry());
    const when = element.querySelector('.when')!;
    const dot = element.querySelector('.dot');
    expect(dot).not.toBeNull();
    expect(when.compareDocumentPosition(dot!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('sizes the favicon at 12px by default and honours the hero override', () => {
    const withIcon = (inputs: Record<string, unknown>) =>
      mount(entry({ faviconUrl: 'https://i/f.png' }), inputs).querySelector('img.favicon')!;

    expect(withIcon({}).getAttribute('width')).toBe('12');
    expect(withIcon({ faviconSize: 14 }).getAttribute('width')).toBe('14');
  });

  // #769: a container query, not JSDOM-visible here, picks between these two
  // at render time — both are always in the DOM so the swap never refetches.
  it('renders both the wide and the narrow relative-time forms', () => {
    const element = mount(entry());
    const wide = element.querySelector('.when-wide')!;
    const narrow = element.querySelector('.when-narrow')!;
    expect(wide.textContent).toContain('5');
    expect(narrow.textContent).toContain('5');
    expect(narrow.textContent!.length).toBeLessThan(wide.textContent!.length);
  });

  describe('the time of a post of the rise (#3306)', () => {
    const inStory = (rising: boolean) => () =>
      TestBed.configureTestingModule({ providers: [provideOpenStory(() => rising)] });
    const marked = (element: HTMLElement) =>
      Array.from(element.querySelectorAll('.rising'), (node) => node.className);

    it('is marked in both its forms, and nothing else is', () => {
      const element = mount(entry(), {}, inStory(true));

      expect(marked(element)).toEqual(['when rising']);
      expect(element.querySelectorAll('.when.rising > :is(.when-wide, .when-narrow)')).toHaveLength(
        2,
      );
    });

    it('is not marked for an older post, nor outside a story page', () => {
      expect(marked(mount(entry(), {}, inStory(false)))).toEqual([]);
      expect(marked(mount(entry()))).toEqual([]);
    });
  });

  describe('on a Trending lead (#2017)', () => {
    const lead = entry({ isHidden: false });
    const storyOf = (viewed = false) => aStory({ outletCount: 7, viewed, shareCount: 0 });
    const inContext = (story: TrendingStoryDto) => () =>
      TestBed.configureTestingModule({ providers: [provideStoryContext(story).provider] });

    it('keeps the unread dot while nobody opened the story', () => {
      expect(mount(lead, {}, inContext(storyOf())).querySelector('.dot')!.classList).toContain(
        'on',
      );
    });

    it('drops the unread dot once the story was opened anywhere', () => {
      expect(
        mount(lead, {}, inContext(storyOf(true))).querySelector('.dot')!.classList,
      ).not.toContain('on');
    });

    it('drops the unread dot as soon as one of its articles is opened here (#2328)', () => {
      const other = aStoryArticle({ id: 2 });
      const story = aStory({ articles: [aStoryArticle(lead), other] });
      const context = provideStoryContext(story);
      TestBed.configureTestingModule({
        imports: [EntryKickerLineComponent, provideTranslocoTesting()],
        providers: [provideRouter([]), provideSocialAccounts(), context.provider],
      });
      const fixture = TestBed.createComponent(EntryKickerLineComponent);
      fixture.componentRef.setInput('entry', lead);
      fixture.detectChanges();
      const dot = () => (fixture.nativeElement as HTMLElement).querySelector('.dot')!.classList;
      expect(dot()).toContain('on');

      context.story.set({
        ...story,
        articles: [story.articles[0], { ...other, isViewed: true }],
      });
      fixture.detectChanges();

      expect(dot()).not.toContain('on');
    });
  });
});
