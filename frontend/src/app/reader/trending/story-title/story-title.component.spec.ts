import { Component, WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { aStory } from '../../../../testing/entry-testing';
import { provideStoryActions } from '../../../../testing/story-actions-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { SelectionKind } from '../../query/query';
import { TrendingStoryDto, TrendingWindow } from '../trending.models';
import { STORY_ICON } from '../story';
import { ListContext } from '../../state/list-context';
import { STORY_ACTIONS, StoryActions } from '../story-actions/story-actions';
import { StoryTitleComponent } from './story-title.component';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

@Component({ template: '' })
class StoryListStubComponent {}

let fixture: ComponentFixture<StoryTitleComponent>;
const trendingSelection = signal<{ kind: 'trending'; window: TrendingWindow }>({
  kind: 'trending',
  window: 'day',
});

function mount(title: string, id = 12, synopsis: string | null = null): HTMLElement {
  return mountStory(aStory({ id, title, synopsis }));
}

function mountStory(
  story: TrendingStoryDto,
  kind: SelectionKind = 'trending',
  {
    linked = true,
    risingSources = null as number | null,
    unreadCount = 0,
    window = null as TrendingWindow | null,
  } = {},
): HTMLElement {
  if (window !== null) trendingSelection.set({ kind: 'trending', window });
  TestBed.configureTestingModule({
    imports: [StoryTitleComponent, provideTranslocoTesting()],
    providers: [
      ...provideConnectivityForTest(),
      provideRouter([{ path: 'trending/stories/:story', component: StoryListStubComponent }]),
      ...provideStoryActions(kind),
      ...(window === null
        ? []
        : [
            {
              provide: ListContext,
              useValue: { selection: trendingSelection },
            },
          ]),
    ],
  });
  fixture = TestBed.createComponent(StoryTitleComponent);
  fixture.componentRef.setInput('story', story);
  fixture.componentRef.setInput('linked', linked);
  fixture.componentRef.setInput('risingSources', risingSources);
  fixture.componentRef.setInput('unreadCount', unreadCount);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

afterEach(() => TestBed.resetTestingModule());

it("names the story's event as a heading", () => {
  const heading = mount('Harbour authority approves the tidal barrier').querySelector('h3.title');

  expect(heading?.textContent?.trim()).toBe('Harbour authority approves the tidal barrier');
});

it('leads with the Trending story glyph', () => {
  expect(mount('Any event').querySelector('app-icon')?.textContent?.trim()).toBe(STORY_ICON);
});

describe('the window its counts cover (#3104)', () => {
  const windowLabel = (element: HTMLElement) =>
    element.querySelector('app-story-source-count .window')?.textContent?.trim() ?? null;

  it("names the Trending list's window before its counts", () => {
    expect(windowLabel(mountStory(aStory(), 'trending', { window: 'week' }))).toBe('Last 7 days:');
  });

  it("names none off the Trending list, as on the story's own page", () => {
    expect(windowLabel(mountStory(aStory()))).toBeNull();
  });
});

describe('the unread count beside the glyph (#3104)', () => {
  const unreadNumber = (element: HTMLElement) => element.querySelector('.lead .unread');

  it('shows the count it is handed', () => {
    const number = unreadNumber(mountStory(aStory(), 'trending', { unreadCount: 3 }));

    expect(number?.textContent?.trim()).toBe('3');
    expect(number?.getAttribute('title')).toBe('3 unread');
  });

  it("leaves the story's total to the date line (#3214)", () => {
    const element = mountStory(aStory({ memberCount: 24 }), 'trending', { unreadCount: 3 });

    expect(element.querySelector('app-story-dates .total')?.textContent?.trim()).toBe('24 posts');
    expect(unreadNumber(element)?.textContent?.trim()).toBe('3');
  });

  it('raises a total that lags behind the unread count to it (#3214)', () => {
    const element = mountStory(aStory({ memberCount: 5 }), 'trending', { unreadCount: 8 });

    expect(element.querySelector('app-story-dates .total')?.textContent?.trim()).toBe('8 posts');
  });

  it('keeps a total above the unread count (#3214)', () => {
    const element = mountStory(aStory({ memberCount: 24 }), 'trending', { unreadCount: 15 });

    expect(element.querySelector('app-story-dates .total')?.textContent?.trim()).toBe('24 posts');
  });

  it('makes up no total for a card without one (#3214)', () => {
    const story = { ...aStory(), memberCount: undefined } as unknown as TrendingStoryDto;
    const element = mountStory(story, 'trending', { unreadCount: 8 });

    expect(element.querySelector('app-story-dates .total')).toBeNull();
  });

  it('shows no count once nothing is unread', () => {
    expect(unreadNumber(mountStory(aStory()))).toBeNull();
  });
});

describe('a rising story (#3279)', () => {
  const glyphsOf = (element: HTMLElement) =>
    [...element.querySelectorAll('.lead app-icon')].map((icon) => icon.textContent!.trim());

  it('wears a flame in place of the story glyph, named by its tooltip and for assistive tech', () => {
    const element = mountStory(aStory(), 'trending', { risingSources: 4, unreadCount: 3 });
    const flame = element.querySelector('.lead .rising')!;

    expect(glyphsOf(element)).toEqual(['local_fire_department']);
    expect(flame.getAttribute('role')).toBe('img');
    expect(flame.getAttribute('aria-label')).toBe('Rising');
    expect(flame.getAttribute('title')).toBe('Rising');
    expect(flame.nextElementSibling!.classList.contains('unread')).toBe(true);
  });

  it('describes the link by it, ahead of the synopsis', () => {
    const story = aStory({ id: 12, synopsis: 'Dockers walked out.' });
    const element = mountStory(story, 'trending', { risingSources: 4 });

    expect(element.querySelector('.lead .rising')!.id).toBe('story-rising-12');
    expect(element.querySelector('a.story-link')!.getAttribute('aria-describedby')).toBe(
      'story-rising-12 story-synopsis-12',
    );
  });

  it('names its new sources among the counts (#3287)', () => {
    const element = mountStory(aStory(), 'trending', { risingSources: 4 });

    expect(
      element.querySelector('app-story-source-count .rising .new-sources')!.textContent!.trim(),
    ).toBe('+4 in 2 h');
  });

  it('keeps the story glyph on a story that is not rising', () => {
    const element = mountStory(aStory());

    expect(glyphsOf(element)).toEqual([STORY_ICON]);
    expect(element.querySelector('.rising')).toBeNull();
  });
});

describe('the label before the counts (#3279)', () => {
  const WIDTHS: readonly [string, number][] = [
    ['window', 70],
    ['window-short', 20],
    ['words', 45],
    ['number', 10],
    ['rising', 46],
    ['separator', 4],
    ['boxed', 32],
  ];
  const ICON_WIDTH = 15;
  let inDigest: WritableSignal<boolean | null>;

  function widthOf(element: Element): number {
    if (element.matches('app-icon')) return ICON_WIDTH;
    if (element.matches('.story-actions')) return element.childElementCount * 32;
    if (element.textContent!.trim() === 'Last 7 days:') return 110;
    return WIDTHS.find(([name]) => element.classList.contains(name))?.[1] ?? 0;
  }

  /** The counts take 194px with the long label and 144px with the short one, two buttons 64px and three 96px.
   *  A rising story's take 50px more, and 124px in numbers. */
  function mountOnLine(width: number, risingSources: number | null = null): HTMLElement {
    jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(width);
    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (
      this: Element,
    ) {
      return { width: widthOf(this) } as DOMRect;
    });
    inDigest = signal(null);
    const actions: StoryActions = {
      follow: jest.fn(),
      hide: jest.fn(),
      isFollowed: () => inDigest() !== null,
      digest: { inclusion: () => inDigest(), toggle: jest.fn() },
    };
    TestBed.overrideProvider(STORY_ACTIONS, { useValue: signal(actions) });
    const element = mountStory(aStory({ outletCount: 7, shareCount: 2 }), 'trending', {
      window: 'day',
      risingSources,
    });
    TestBed.tick();
    return element;
  }

  const isShort = (element: HTMLElement) =>
    element.querySelector('app-story-source-count')!.classList.contains('short-window');

  const formOf = (element: HTMLElement) => {
    const { classList } = element.querySelector('app-story-source-count')!;
    if (classList.contains('numbers')) return 'numbers';
    return classList.contains('short-window') ? 'short-window' : 'long';
  };

  function follow(): void {
    inDigest.set(false);
    TestBed.tick();
  }

  afterEach(() => jest.restoreAllMocks());

  it.each([
    { room: 'for everything', width: 300, before: false, followed: false },
    { room: 'for everything but the envelope', width: 270, before: false, followed: true },
    { room: 'for the envelope on a second line only', width: 230, before: false, followed: false },
    { room: 'for less than the counts alone', width: 180, before: true, followed: true },
  ])(
    'with room $room, is short before a follow: $before, after: $followed',
    ({ width, before, followed }) => {
      const element = mountOnLine(width);
      expect(isShort(element)).toBe(before);

      follow();
      expect(isShort(element)).toBe(followed);
    },
  );

  it.each([180, 230, 270, 300])(
    'never turns the counts of a story that is not rising to numbers, on %ipx (#3287)',
    (width) => {
      const element = mountOnLine(width);
      expect(formOf(element)).not.toBe('numbers');

      follow();
      expect(formOf(element)).not.toBe('numbers');
    },
  );

  it.each([
    { room: 'for everything', width: 340, before: 'long', followed: 'long' },
    {
      room: 'for the long label until a follow',
      width: 310,
      before: 'long',
      followed: 'short-window',
    },
    { room: 'for the short label', width: 300, before: 'short-window', followed: 'short-window' },
    {
      room: 'for the short label until a follow',
      width: 270,
      before: 'short-window',
      followed: 'numbers',
    },
    { room: 'for the numbers only', width: 220, before: 'numbers', followed: 'numbers' },
    {
      room: 'too small for numbers once followed',
      width: 219,
      before: 'short-window',
      followed: 'short-window',
    },
  ])(
    'with room $room, a rising story shows $before before a follow and $followed after (#3287)',
    ({ width, before, followed }) => {
      const element = mountOnLine(width, 4);
      expect(formOf(element)).toBe(before);

      follow();
      expect(formOf(element)).toBe(followed);
    },
  );

  it('keeps its label while the list is hidden and nothing has a size', () => {
    const element = mountOnLine(300);
    jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(0);

    follow();

    expect(isShort(element)).toBe(false);
  });

  it('is chosen anew for new counts', () => {
    const element = mountOnLine(270);
    follow();
    expect(isShort(element)).toBe(true);

    fixture.componentRef.setInput('story', aStory({ outletCount: 7, shareCount: 0 }));
    TestBed.tick();

    expect(isShort(element)).toBe(false);
  });

  it('is chosen anew for the other window, whose label has its own width', () => {
    const element = mountOnLine(270);
    expect(isShort(element)).toBe(false);

    trendingSelection.set({ kind: 'trending', window: 'week' });
    TestBed.tick();

    expect(isShort(element)).toBe(true);
  });

  it('is long again once the envelope is gone', () => {
    const element = mountOnLine(270);
    follow();

    inDigest.set(null);
    TestBed.tick();

    expect(isShort(element)).toBe(false);
  });
});

it('shows the whole title, with no tooltip standing in for a cut line', () => {
  const heading = mount('A very long event headline').querySelector('h3.title');

  expect(heading?.hasAttribute('title')).toBe(false);
});

it('shows the synopsis beneath the title', () => {
  const synopsis = mount(
    'Any event',
    12,
    'Dockers walked out at dawn. The port is shut.',
  ).querySelector('h3.title ~ p.synopsis');

  expect(synopsis?.textContent?.trim()).toBe('Dockers walked out at dawn. The port is shut.');
});

it('names the link by the title and describes it by the synopsis, unique per story', () => {
  const element = mount('Any event', 12, 'Dockers walked out.');
  const link = element.querySelector('a.story-link')!;
  const heading = element.querySelector('h3.title')!;
  const synopsis = element.querySelector('p.synopsis')!;

  expect(link.getAttribute('aria-labelledby')).toBe(heading.id);
  expect(link.getAttribute('aria-describedby')).toBe(synopsis.id);
  expect(synopsis.id).toBe('story-synopsis-12');
});

it('describes the link by nothing without a synopsis', () => {
  expect(mount('Any event').querySelector('a.story-link')!.hasAttribute('aria-describedby')).toBe(
    false,
  );
});

it('shows no synopsis element without one', () => {
  expect(mount('Any event').querySelector('.synopsis')).toBeNull();
});

it("links to the story's list and opens it when clicked", async () => {
  const link = mount('Any event', 12).querySelector<HTMLAnchorElement>('a.story-link')!;

  expect(link.getAttribute('href')).toBe('/trending/stories/12');

  link.click();
  await TestBed.inject(Router).navigated;
  await new Promise((resolve) => setTimeout(resolve));

  expect(TestBed.inject(Router).url).toBe('/trending/stories/12');
});

it('opens the story over the current list but closes the open article (#2479)', async () => {
  const element = mount('Any event', 12);
  await TestBed.inject(Router).navigateByUrl(
    '/trending/stories/3?tag=56&entry=12-an-article&link=abc',
  );
  TestBed.tick();

  expect(element.querySelector('a.story-link')!.getAttribute('href')).toBe(
    '/trending/stories/12?tag=56',
  );
});

describe("the card's counts and actions (#2435)", () => {
  it('names how many feeds covered the story and how often it was shared', () => {
    const counts = mountStory(aStory({ outletCount: 7, shareCount: 2 })).querySelector(
      'app-story-source-count',
    )!;

    expect(counts.textContent).toContain('7 sources');
    expect(counts.textContent).toContain('2 shares');
  });

  it('names no shares on a story no post shares', () => {
    const counts = mountStory(aStory({ outletCount: 2, shareCount: 0 })).querySelector(
      'app-story-source-count',
    )!;

    expect(counts.textContent).not.toContain('share');
  });

  it('names the dates between the title and the synopsis', () => {
    const element = mountStory(aStory({ synopsis: 'Dockers walked out.' }));

    expect(element.querySelector('h3.title + app-story-dates + p.synopsis')).not.toBeNull();
  });

  it('offers the actions at the bottom of the card, after the synopsis', () => {
    const element = mountStory(aStory({ synopsis: 'Dockers walked out.' }));

    expect(element.lastElementChild!.classList.contains('story-foot')).toBe(true);
  });

  it('offers Follow and Hide beside the counts, outside the link', () => {
    const element = mountStory(aStory());

    expect(element.querySelectorAll('.story-foot .story-actions button')).toHaveLength(2);
    expect(element.querySelector('a.story-link button')).toBeNull();
  });

  it('offers no story actions off Trending', () => {
    const element = mountStory(aStory(), 'all');

    expect(element.querySelector('.story-actions')).toBeNull();
    expect(element.querySelector('app-story-source-count')).not.toBeNull();
  });
});

it('renders the counts at the foot, before the actions', () => {
  const element = mountStory(aStory());

  expect(
    element.querySelector('.story-foot > app-story-source-count + app-story-actions'),
  ).not.toBeNull();
});

it('with linked false renders no link, yet the title and the actions', () => {
  const element = mountStory(aStory({ title: 'Any event' }), 'trending', { linked: false });

  expect(element.querySelector('a')).toBeNull();
  expect(element.querySelector('h3.title')?.textContent?.trim()).toBe('Any event');
  expect(element.querySelectorAll('.story-foot .story-actions button')).toHaveLength(2);
});

describe("the list layout's one-line synopsis (#2721)", () => {
  const synopsis = 'Dockers walked out at dawn. The port is shut until the talks resume.';

  afterEach(() => jest.restoreAllMocks());

  function mountCollapsible(lines: number, story = aStory({ id: 12, synopsis })): HTMLElement {
    fakeSynopsisLines(lines);
    TestBed.configureTestingModule({
      imports: [StoryTitleComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        provideRouter([]),
        ...provideStoryActions('trending'),
      ],
    });
    const fixture = TestBed.createComponent(StoryTitleComponent);
    fixture.componentRef.setInput('story', story);
    fixture.componentRef.setInput('collapsibleSynopsis', true);
    fixture.detectChanges();
    TestBed.tick();
    return fixture.nativeElement as HTMLElement;
  }

  function fakeSynopsisLines(lines: number): void {
    jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(100);
    jest.spyOn(HTMLElement.prototype, 'scrollWidth', 'get').mockReturnValue(100 * lines);
  }

  function toggle(element: HTMLElement): HTMLButtonElement {
    return element.querySelector<HTMLButtonElement>('button.synopsis-toggle')!;
  }

  it('puts more on the same row as the synopsis, outside the link', () => {
    const element = mountCollapsible(3);

    expect(
      element.querySelector('.synopsis-row > p.synopsis + button.synopsis-toggle'),
    ).not.toBeNull();
    expect(element.querySelector('a.story-link .synopsis')).toBeNull();
    expect(element.querySelectorAll('p.synopsis')).toHaveLength(1);
  });

  it('still describes the link by the synopsis it moved out of', () => {
    const element = mountCollapsible(3);

    expect(element.querySelector('a.story-link')!.getAttribute('aria-describedby')).toBe(
      element.querySelector('p.synopsis')!.id,
    );
  });

  it('shows the first line of a wrapping synopsis, with more beside it', () => {
    const element = mountCollapsible(3);

    expect(element.querySelector('p.synopsis.clamped')).not.toBeNull();
    expect(toggle(element).textContent?.trim()).toBe('more...');
    expect(toggle(element).getAttribute('aria-expanded')).toBe('false');
    expect(toggle(element).getAttribute('aria-controls')).toBe('story-synopsis-12');
    expect(element.querySelector('a.story-link button')).toBeNull();
  });

  it('expands the whole synopsis and collapses it again', () => {
    const element = mountCollapsible(3);

    toggle(element).click();
    TestBed.tick();

    expect(element.querySelector('p.synopsis.clamped')).toBeNull();
    expect(toggle(element).textContent?.trim()).toBe('less');
    expect(element.querySelector('.synopsis-row.expanded > p.synopsis + button')).not.toBeNull();
    expect(toggle(element).getAttribute('aria-expanded')).toBe('true');

    toggle(element).click();
    TestBed.tick();

    expect(element.querySelector('p.synopsis.clamped')).not.toBeNull();
  });

  it('offers no toggle for a synopsis that fits on one line', () => {
    const element = mountCollapsible(1);

    expect(toggle(element)).toBeNull();
  });

  it('offers no toggle without a synopsis', () => {
    expect(toggle(mountCollapsible(3, aStory({ synopsis: null })))).toBeNull();
  });

  it('leaves the synopsis whole where the card is not collapsible', () => {
    fakeSynopsisLines(3);
    const element = mount('Any event', 12, synopsis);

    expect(element.querySelector('p.synopsis.clamped')).toBeNull();
    expect(toggle(element)).toBeNull();
  });
});
