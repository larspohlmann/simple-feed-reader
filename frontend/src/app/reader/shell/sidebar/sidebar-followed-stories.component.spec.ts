import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Location } from '@angular/common';
import { Router, provideRouter } from '@angular/router';
import { aFollowedStory } from '../../../../testing/entry-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { LayoutService } from '../../layout.service';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { FollowedStoryDto } from '../../trending/trending.models';
import { storyRootState } from '../../trending/story';
import { OrganiseFolders } from './organise-folders.service';
import { SidebarFollowedStoriesComponent } from './sidebar-followed-stories.component';
import { DigestRow, SidebarRowActions } from './sidebar-row-actions.service';

const story = (id: number, over: Partial<FollowedStoryDto> = {}): FollowedStoryDto =>
  aFollowedStory({ id, headline: `Headline ${id}`, ...over });

describe('SidebarFollowedStoriesComponent (#2128)', () => {
  const unfollow = jest.fn();
  const setIncludeInDigest = jest.fn();
  const closeMenu = jest.fn();
  const openDigestRowSheet = jest.fn<void, [DigestRow]>();
  const menuFor = signal<string | null>(null);

  function mount(
    stories: FollowedStoryDto[],
    activeStoryId: number | null = null,
    digestOn = true,
  ): ComponentFixture<SidebarFollowedStoriesComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [SidebarFollowedStoriesComponent, provideTranslocoTesting()],
      providers: [
        OrganiseFolders,
        provideRouter([{ path: '**', children: [] }]),
        { provide: FollowedStoriesStore, useValue: { unfollow, setIncludeInDigest } },
        {
          provide: SidebarRowActions,
          useValue: { menuFor, toggleMenu: jest.fn(), closeMenu, openDigestRowSheet },
        },
        { provide: LayoutService, useValue: { isCoarse: signal(false) } },
      ],
    });
    const fixture = TestBed.createComponent(SidebarFollowedStoriesComponent);
    fixture.componentRef.setInput('stories', stories);
    fixture.componentRef.setInput('activeStoryId', activeStoryId);
    fixture.componentRef.setInput('digestOn', digestOn);
    fixture.detectChanges();
    return fixture;
  }

  const root = (fixture: ComponentFixture<unknown>): HTMLElement => fixture.nativeElement;
  const expand = (fixture: ComponentFixture<unknown>): void => {
    root(fixture).querySelector<HTMLButtonElement>('.chevzone')?.click();
    fixture.detectChanges();
  };
  const rowTexts = (fixture: ComponentFixture<unknown>): string[] =>
    Array.from(root(fixture).querySelectorAll('.followed-row .name')).map(
      (name) => name.textContent?.trim() ?? '',
    );

  beforeEach(() => {
    jest.clearAllMocks();
    menuFor.set(null);
  });

  it('renders no head without stories', () => {
    const fixture = mount([]);

    expect(root(fixture).querySelector('.followed-head')).toBeNull();
  });

  const bubble = (within: Element | null): string | undefined =>
    within?.querySelector('.badge')?.textContent?.trim();

  it('starts collapsed, with the head label, the unread total and the new total on its bell', () => {
    const fixture = mount([
      story(1, { newCount: 2, unreadCount: 4 }),
      story(2, { newCount: 1, unreadCount: 1 }),
      story(3),
    ]);

    expect(root(fixture).querySelector('.label')?.textContent).toContain('Followed stories');
    expect(root(fixture).querySelector('.section-count')?.textContent?.trim()).toBe('5');
    expect(bubble(root(fixture).querySelector('.folder-head'))).toBe('3');
    expect(root(fixture).querySelector('.followed-row')).toBeNull();
    expect(root(fixture).querySelector('.chevzone')?.getAttribute('aria-expanded')).toBe('false');
  });

  it('shows no head count when nothing is unread, and no bubble when nothing is new', () => {
    const fixture = mount([story(1)]);

    expect(root(fixture).querySelector('.section-count')).toBeNull();
    expect(root(fixture).querySelector('.badge')).toBeNull();
  });

  it('opens on the chevron and closes again', () => {
    const fixture = mount([story(1, { newCount: 2 })]);

    expand(fixture);

    expect(root(fixture).querySelectorAll('.followed-row')).toHaveLength(1);
    expand(fixture);
    expect(root(fixture).querySelector('.followed-row')).toBeNull();
  });

  it('opens on the head label too', () => {
    const fixture = mount([story(1)]);

    root(fixture).querySelector<HTMLButtonElement>('.section-toggle')?.click();
    fixture.detectChanges();

    expect(root(fixture).querySelectorAll('.followed-row')).toHaveLength(1);
  });

  it('leads the head with the followed-story glyph', () => {
    const fixture = mount([story(1)]);

    expect(
      root(fixture)
        .querySelector('.folder-head .section-link > .lead app-icon')
        ?.textContent?.trim(),
    ).toBe('notifications_active');
  });

  it('hangs its story rows on the shared sidebar sublist', () => {
    const fixture = mount([story(1), story(2)]);
    expand(fixture);

    expect(root(fixture).querySelectorAll('.sublist > .followed-row')).toHaveLength(2);
  });

  describe('by unread count (#3145)', () => {
    const update = (
      fixture: ComponentFixture<SidebarFollowedStoriesComponent>,
      stories: FollowedStoryDto[],
    ): void => {
      fixture.componentRef.setInput('stories', stories);
      fixture.detectChanges();
    };

    it('lists the most unread first, and a tie in the order given', () => {
      const fixture = mount([
        story(1, { unreadCount: 2 }),
        story(3),
        story(2),
        story(4, { unreadCount: 9 }),
      ]);
      expand(fixture);

      expect(rowTexts(fixture)).toEqual(['Headline 4', 'Headline 1', 'Headline 3', 'Headline 2']);
    });

    it('keeps a story with much unread above the "Show more" cut', () => {
      const quiet = Array.from({ length: 7 }, (_, index) => story(index + 1));
      const fixture = mount([...quiet, story(8, { unreadCount: 1 })]);
      expand(fixture);

      expect(rowTexts(fixture)[0]).toBe('Headline 8');
    });

    it('moves a story down as soon as its articles are read', () => {
      const fixture = mount([story(1, { unreadCount: 2 }), story(2, { unreadCount: 3 })]);
      expand(fixture);
      expect(rowTexts(fixture)).toEqual(['Headline 2', 'Headline 1']);

      update(fixture, [story(1, { unreadCount: 2 }), story(2, { unreadCount: 0 })]);

      expect(rowTexts(fixture)).toEqual(['Headline 1', 'Headline 2']);
    });

    it('ranks again when a story is followed while open', () => {
      const fixture = mount([story(1, { unreadCount: 2 })]);
      expand(fixture);

      update(fixture, [story(1, { unreadCount: 2 }), story(2, { unreadCount: 5 })]);

      expect(rowTexts(fixture)).toEqual(['Headline 2', 'Headline 1']);
    });
  });

  it('links each row to its story', () => {
    const fixture = mount([story(7), story(4), story(9)]);
    expand(fixture);

    const links = Array.from(root(fixture).querySelectorAll('.followed-row .nav')).map((link) =>
      link.getAttribute('href'),
    );
    expect(links).toEqual(['/trending/stories/7', '/trending/stories/4', '/trending/stories/9']);
  });

  it('opens the story over the current list but closes the open article (#2479)', async () => {
    const fixture = mount([story(7)]);
    await TestBed.inject(Router).navigateByUrl('/?tag=56&entry=12-an-article&link=abc');
    expand(fixture);

    const link = root(fixture).querySelector('.followed-row .nav');
    expect(link?.getAttribute('href')).toBe('/trending/stories/7?tag=56');
  });

  it('opens the story as the root, as a feed is (#2518)', async () => {
    const fixture = mount([story(7)]);
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/?tag=56');
    expand(fixture);

    root(fixture).querySelector<HTMLAnchorElement>('.followed-row .nav')!.click();
    await fixture.whenStable();

    expect(router.url).toBe('/trending/stories/7?tag=56');
    expect(TestBed.inject(Location).getState()).toEqual(expect.objectContaining(storyRootState(7)));
  });

  it('counts the unread in a row’s count column and the new ones in its bell’s bubble', () => {
    const fixture = mount([
      story(1, { newCount: 1, unreadCount: 4 }),
      story(2, { unreadCount: 3 }),
      story(3, { newCount: 120 }),
      story(4),
    ]);
    expand(fixture);

    const shown = Array.from(root(fixture).querySelectorAll('.followed-row')).map((followed) => [
      followed.querySelector('.count')?.textContent?.trim(),
      bubble(followed),
    ]);
    expect(shown).toEqual([
      ['4', '1'],
      ['3', undefined],
      [undefined, '99+'],
      [undefined, undefined],
    ]);
  });

  it('says the new count to a screen reader', () => {
    const fixture = mount([story(1, { newCount: 2 })]);
    expand(fixture);

    expect(root(fixture).querySelector('.followed-row .sr-only')?.textContent?.trim()).toBe(
      '2 new',
    );
  });

  describe('past six stories (#2982)', () => {
    const eight = Array.from({ length: 8 }, (_, index) => story(index + 1));
    const showMore = (fixture: ComponentFixture<unknown>): HTMLButtonElement | null =>
      root(fixture).querySelector<HTMLButtonElement>('.show-more');

    it('shows the first six behind a "Show 2 more" link that opens and closes the rest', () => {
      const fixture = mount(eight);
      expand(fixture);
      expect(rowTexts(fixture)).toHaveLength(6);
      expect(showMore(fixture)?.querySelector('.name')?.textContent?.trim()).toBe('Show 2 more');

      showMore(fixture)!.click();
      fixture.detectChanges();
      expect(rowTexts(fixture)).toHaveLength(8);

      showMore(fixture)!.click();
      fixture.detectChanges();
      expect(rowTexts(fixture)).toHaveLength(6);
    });

    it('keeps the open story visible past the cap', () => {
      const fixture = mount(eight, 8);
      expand(fixture);

      expect(rowTexts(fixture).at(-1)).toBe('Headline 8');
      expect(showMore(fixture)?.querySelector('.name')?.textContent?.trim()).toBe('Show 1 more');
    });

    it('is cut again when the section reopens', () => {
      const fixture = mount(eight);
      expand(fixture);
      showMore(fixture)!.click();
      fixture.detectChanges();

      expand(fixture);
      expand(fixture);

      expect(rowTexts(fixture)).toHaveLength(6);
    });

    it('shows no link for six', () => {
      const fixture = mount(eight.slice(0, 6));
      expand(fixture);

      expect(showMore(fixture)).toBeNull();
    });
  });

  it('marks a quiet story with its hint', () => {
    const fixture = mount([story(1, { quiet: true }), story(2)]);
    expand(fixture);

    const badges = root(fixture).querySelectorAll('.quiet-badge');
    expect(badges).toHaveLength(1);
    expect(badges[0].textContent?.trim()).toBe('quiet');
    expect(badges[0].getAttribute('title')).toBe('Nothing new for two days');
  });

  it('falls back to a generic label for a story without a headline', () => {
    const fixture = mount([story(1, { headline: null })]);
    expand(fixture);

    expect(rowTexts(fixture)).toEqual(['Followed story']);
  });

  it('marks only the active story', () => {
    const fixture = mount([story(1), story(2)], 2);
    expand(fixture);

    const active = Array.from(root(fixture).querySelectorAll('.followed-row')).map((followed) =>
      followed.classList.contains('active'),
    );
    expect(active).toEqual([false, true]);
  });

  it('unfollows from the row menu', () => {
    const fixture = mount([story(1), story(2)]);
    expand(fixture);
    menuFor.set('followed-story-2');
    fixture.detectChanges();

    const item = root(fixture).querySelector<HTMLButtonElement>('[role="menuitem"]');
    expect(item?.textContent?.trim()).toBe('Unfollow story');
    item?.click();

    expect(unfollow).toHaveBeenCalledWith(2);
  });

  describe('in the digest (#3200)', () => {
    const stories = [story(1, { unreadCount: 2 }), story(2, { includeInDigest: true })];
    const rowOf = (fixture: ComponentFixture<unknown>, id: number): HTMLElement =>
      Array.from(root(fixture).querySelectorAll<HTMLElement>('.followed-row')).find(
        (row) => row.querySelector('.name')?.textContent?.trim() === `Headline ${id}`,
      )!;
    const openMenu = (fixture: ComponentFixture<unknown>, id: number): HTMLElement => {
      menuFor.set(`followed-story-${id}`);
      fixture.detectChanges();
      return rowOf(fixture, id).querySelector<HTMLElement>('[role="menu"]')!;
    };
    const digestSwitch = (menu: HTMLElement): HTMLInputElement | null =>
      menu.querySelector<HTMLInputElement>('[role="menuitemcheckbox"]');

    it('marks a story in the digest, and only that one', () => {
      const fixture = mount(stories);
      expand(fixture);

      expect(root(fixture).querySelectorAll('app-digest-marker')).toHaveLength(1);
      expect(rowOf(fixture, 2).querySelector('.nav > app-digest-marker + .count')).not.toBeNull();
    });

    it('offers the digest switch, a rule and the removal in the row menu', () => {
      const fixture = mount(stories);
      expand(fixture);

      const unmarked = openMenu(fixture, 1);
      expect(digestSwitch(unmarked)?.checked).toBe(false);
      expect(unmarked.textContent).toContain('Include in digest');
      expect(unmarked.querySelectorAll('hr')).toHaveLength(1);
      const removal = unmarked.querySelector('[role="menuitem"]');
      expect(removal?.textContent?.trim()).toBe('Unfollow story');
      expect(removal?.classList).toContain('danger');

      expect(digestSwitch(openMenu(fixture, 2))?.checked).toBe(true);
    });

    it('flips the digest from the menu and leaves the menu open', () => {
      const fixture = mount(stories);
      expand(fixture);

      digestSwitch(openMenu(fixture, 2))!.click();
      expect(setIncludeInDigest).toHaveBeenLastCalledWith(2, false);

      digestSwitch(openMenu(fixture, 1))!.click();
      expect(setIncludeInDigest).toHaveBeenLastCalledWith(1, true);
      expect(closeMenu).not.toHaveBeenCalled();
    });

    it('shows neither switch nor marker while the digest is off', () => {
      const fixture = mount(stories, null, false);
      expand(fixture);
      const menu = openMenu(fixture, 2);

      expect(digestSwitch(menu)).toBeNull();
      expect(menu.querySelector('hr')).toBeNull();
      expect(root(fixture).querySelector('app-digest-marker')).toBeNull();
      expect(rowOf(fixture, 2).querySelector('.count')).toBeNull();
      expect(menu.querySelector('[role="menuitem"]')?.textContent?.trim()).toBe('Unfollow story');
    });

    it('keeps an empty count beside the marker of a story with nothing unread', () => {
      const fixture = mount(stories);
      expand(fixture);

      expect(rowOf(fixture, 2).querySelector('.count')?.textContent).toBe('');
    });
  });

  describe('while organising (#3257)', () => {
    const eightNew = Array.from({ length: 8 }, (_, index) =>
      story(index + 1, { unreadCount: 3, newCount: 2 }),
    );
    const organise = (fixture: ComponentFixture<unknown>, organising: boolean): void => {
      fixture.componentRef.setInput('organising', organising);
      fixture.detectChanges();
    };
    const mountOrganising = (
      stories: FollowedStoryDto[],
      activeStoryId: number | null = null,
    ): ComponentFixture<SidebarFollowedStoriesComponent> => {
      const fixture = mount(stories, activeStoryId);
      organise(fixture, true);
      return fixture;
    };
    const click = (fixture: ComponentFixture<unknown>, selector: string): void => {
      root(fixture).querySelector<HTMLElement>(selector)!.click();
      fixture.detectChanges();
    };

    it('starts collapsed under a button title while organising', () => {
      const fixture = mountOrganising([story(1)]);
      const title = root(fixture).querySelector('.section-link')!;

      expect(rowTexts(fixture)).toEqual([]);
      expect(title.tagName).toBe('BUTTON');
      expect(title.getAttribute('aria-expanded')).toBe('false');

      click(fixture, '.section-link');
      expect(rowTexts(fixture)).toEqual(['Headline 1']);

      click(fixture, '.chevzone');
      expect(rowTexts(fixture)).toEqual([]);
    });

    it('lists every row, with no link, count, bubble, highlight or Show more while organising', () => {
      const fixture = mountOrganising(eightNew, 2);
      expect(root(fixture).querySelector('.badge')).toBeNull();
      click(fixture, '.chevzone');

      expect(rowTexts(fixture)).toHaveLength(8);
      expect(
        root(fixture).querySelector(
          'a, .count, .section-count, .badge, .active, app-sidebar-show-more, app-sidebar-row-menu',
        ),
      ).toBeNull();
    });

    it('keeps the quiet badge while organising', () => {
      const fixture = mountOrganising([story(1, { quiet: true })]);
      click(fixture, '.chevzone');

      expect(root(fixture).querySelector('.quiet-badge')?.textContent?.trim()).toBe('quiet');
    });

    it('marks the included rows with the envelope while organising, and none with the digest off', () => {
      const fixture = mountOrganising([story(1), story(2, { includeInDigest: true })]);
      click(fixture, '.chevzone');

      const marked = [...root(fixture).querySelectorAll('.followed-row')]
        .filter((row) => row.querySelector('app-digest-marker') !== null)
        .map((row) => row.querySelector('.name')?.textContent?.trim());
      expect(marked).toEqual(['Headline 2']);

      fixture.componentRef.setInput('digestOn', false);
      fixture.detectChanges();
      expect(root(fixture).querySelector('app-digest-marker')).toBeNull();
    });

    it('opens the sheet of a row from its ⋯', () => {
      const fixture = mountOrganising([story(4, { unreadCount: 3 }), story(5)]);
      click(fixture, '.chevzone');

      const dots = root(fixture).querySelector('.followed-row .dots')!;
      expect(dots.getAttribute('aria-label')).toBe('Manage Headline 4');
      expect(dots.getAttribute('aria-haspopup')).toBe('dialog');
      click(fixture, '.followed-row .dots');

      const [row] = openDigestRowSheet.mock.calls[0];
      expect(row).toMatchObject({
        title: 'Headline 4',
        digestOn: true,
        removeLabel: 'Unfollow story',
      });
      expect(row.isIncluded()).toBe(false);
      fixture.componentRef.setInput('stories', [
        story(4, { includeInDigest: true }),
        story(5, { unreadCount: 3 }),
      ]);
      expect(row.isIncluded()).toBe(true);

      row.setIncluded(true);
      expect(setIncludeInDigest).toHaveBeenCalledWith(4, true);

      expect(unfollow).not.toHaveBeenCalled();
      row.remove();
      expect(unfollow).toHaveBeenCalledWith(4);
    });

    it('leaves the check of an open sheet as it is when its row goes', () => {
      const fixture = mountOrganising([story(4, { includeInDigest: true })]);
      click(fixture, '.chevzone');
      click(fixture, '.followed-row .dots');

      fixture.componentRef.setInput('stories', [story(5)]);

      expect(openDigestRowSheet.mock.calls[0][0].isIncluded()).toBe(true);
    });

    it('names a story without a headline "Followed story" in its row, ⋯ and sheet', () => {
      const fixture = mountOrganising([story(4, { headline: null })]);
      click(fixture, '.chevzone');
      click(fixture, '.followed-row .dots');

      expect(rowTexts(fixture)).toEqual(['Followed story']);
      expect(root(fixture).querySelector('.followed-row .dots')?.getAttribute('aria-label')).toBe(
        'Manage Followed story',
      );
      expect(openDigestRowSheet).toHaveBeenCalledWith(
        expect.objectContaining({ title: 'Followed story' }),
      );
    });

    it('keeps the drawer folder as it was after organising', () => {
      const fixture = mount(eightNew);
      expand(fixture);
      click(fixture, '.show-more');
      expect(rowTexts(fixture)).toHaveLength(8);

      organise(fixture, true);
      expect(rowTexts(fixture)).toEqual([]);
      click(fixture, '.chevzone');

      organise(fixture, false);
      expect(rowTexts(fixture)).toHaveLength(8);

      expand(fixture);
      organise(fixture, true);
      expect(rowTexts(fixture)).toHaveLength(8);
      organise(fixture, false);
      expect(rowTexts(fixture)).toEqual([]);
    });
  });
});
