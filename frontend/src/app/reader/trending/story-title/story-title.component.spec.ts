import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { aStory } from '../../../../testing/entry-testing';
import { provideStoryActions } from '../../../../testing/story-actions-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { SelectionKind } from '../../query/query';
import { TrendingStoryDto, TrendingWindow } from '../trending.models';
import { STORY_ICON } from '../story';
import { ListContext } from '../../state/list-context';
import { StoryTitleComponent } from './story-title.component';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

@Component({ template: '' })
class StoryListStubComponent {}

function mount(title: string, id = 12, synopsis: string | null = null): HTMLElement {
  return mountStory(aStory({ id, title, synopsis }));
}

function mountStory(
  story: TrendingStoryDto,
  kind: SelectionKind = 'trending',
  { linked = true, rising = false, unreadCount = 0, window = null as TrendingWindow | null } = {},
): HTMLElement {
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
              useValue: { selection: signal({ kind: 'trending', window }) },
            },
          ]),
    ],
  });
  const fixture = TestBed.createComponent(StoryTitleComponent);
  fixture.componentRef.setInput('story', story);
  fixture.componentRef.setInput('linked', linked);
  fixture.componentRef.setInput('rising', rising);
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
  it('says a rising story is rising, beside its counts (#2906)', () => {
    const element = mountStory(aStory(), 'trending', { rising: true });

    expect(element.querySelector('app-story-source-count .rising-label')?.textContent?.trim()).toBe(
      'Rising',
    );
  });

  it('says nothing of rising when the card is not given it, as on the story page (#2906)', () => {
    expect(mountStory(aStory()).querySelector('.rising-icon, .rising-label')).toBeNull();
  });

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
