import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { EntryPillsComponent } from './entry-pills.component';
import { SubscriptionRows } from '../../state/subscription-rows';
import { makeSubscription } from '../../testing/subscription.factory';
import { EntryStoryDto, SavedSearchMembershipDto, SubscriptionTagDto } from '../../models';
import { INCLUDED_EVERYWHERE } from '../../tag-inclusion';
import { Component, Signal, signal } from '@angular/core';
import { LabelsStore } from '../../labels/labels.store';
import { anEntry } from '../../../../testing/entry-testing';
import { LabelMenu } from '../../labels/label-menu.service';
import { ListContext } from '../../state/list-context';
import { Selection } from '../../query/query';
import { readerMatcher } from '../../query/reader-matcher';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import { EntryDto } from '../../models';

@Component({
  imports: [EntryPillsComponent],
  template: '<app-entry-pills [story]="{ id: 7, entryCount: 12 }" />',
})
class ReaderStubComponent {}

const tag = (id: number, name: string): SubscriptionTagDto => ({
  id,
  name,
  color: null,
  icon: null,
  position: 0,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
});

const savedSearch = (id: number, term: string): SavedSearchMembershipDto => ({
  id,
  slug: `${id}-${term}`,
  term,
});

function mount(
  tags: SubscriptionTagDto[],
  savedSearches: SavedSearchMembershipDto[] = [],
  short = false,
) {
  TestBed.configureTestingModule({
    imports: [EntryPillsComponent, provideTranslocoTesting()],
    providers: [provideRouter([{ path: '**', children: [] }]), ...provideEntryActionsContext()],
  });
  const fixture = TestBed.createComponent(EntryPillsComponent);
  fixture.componentRef.setInput('tags', tags);
  fixture.componentRef.setInput('savedSearches', savedSearches);
  fixture.componentRef.setInput('short', short);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

const pillNames = (element: HTMLElement) =>
  [...element.querySelectorAll('.pill .name')].map((name) => name.textContent);

describe('EntryPillsComponent', () => {
  it('lists the tag pills first, then the saved-search pills', () => {
    const element = mount([tag(1, 'Tech'), tag(2, 'News')], [savedSearch(5, 'climate')]);
    expect(pillNames(element)).toEqual(['Tech', 'News', 'climate']);
  });

  it('leads with a Short pill, as plain text rather than a link, when asked to', () => {
    const element = mount([tag(1, 'Tech')], [], true);
    const first = element.querySelector('.pill')!;

    expect(first.classList).toContain('short');
    expect(first.tagName).toBe('SPAN');
    expect(first.textContent?.trim()).toBe('Short');
  });

  it('shows no Short pill by default', () => {
    expect(mount([tag(1, 'Tech')]).querySelector('.pill.short')).toBeNull();
  });

  it('renders a lone Short pill without being given tags', () => {
    TestBed.configureTestingModule({
      imports: [EntryPillsComponent, provideTranslocoTesting()],
      providers: [provideRouter([]), ...provideEntryActionsContext()],
    });
    const fixture = TestBed.createComponent(EntryPillsComponent);
    fixture.componentRef.setInput('short', true);
    fixture.detectChanges();

    const pills = (fixture.nativeElement as HTMLElement).querySelectorAll('.pill');
    expect(pills).toHaveLength(1);
    expect(pills[0].classList).toContain('short');
  });

  it('renders no pill when there are neither tags nor saved searches', () => {
    expect(mount([], []).querySelector('.pill')).toBeNull();
  });

  it('links each tag pill to its tag filter', () => {
    const href = mount([tag(5, 'News')])
      .querySelector('a.pill')!
      .getAttribute('href');
    expect(href).toContain('tag=5');
  });

  it('links each saved-search pill to its slug path', () => {
    const pill = mount([], [savedSearch(2, 'climate')]).querySelector('a.pill.saved-search')!;
    expect(pill.getAttribute('href')).toContain('/searches/saved/2-climate');
  });

  it('stops a pill click from bubbling so the parent entry does not open', () => {
    const element = mount([tag(1, 'News')], [savedSearch(2, 'climate')]);
    const parentClick = jest.fn();
    element.addEventListener('click', parentClick);
    for (const pill of element.querySelectorAll('a.pill')) {
      pill.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    }
    expect(parentClick).not.toHaveBeenCalled();
  });

  describe('social feed pill', () => {
    interface SocialFeedFixture {
      id: number;
      network: 'bluesky' | 'mastodon';
      customTitle?: string;
    }

    function mountFor(subscriptionId: number | null, feeds: SocialFeedFixture[]) {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [EntryPillsComponent, provideTranslocoTesting()],
        providers: [provideRouter([{ path: '**', children: [] }]), ...provideEntryActionsContext()],
      });
      TestBed.inject(SubscriptionRows).stored.set(
        feeds.map(({ id, network, customTitle }) =>
          makeSubscription({
            id,
            title: customTitle ?? 'stored title',
            customTitle: customTitle ?? null,
            social: { network, accountId: 1, kind: 'home' },
          }),
        ),
      );
      const fixture = TestBed.createComponent(EntryPillsComponent);
      fixture.componentRef.setInput('tags', [tag(1, 'Tech')]);
      fixture.componentRef.setInput('subscriptionId', subscriptionId);
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    }

    it("leads with the feed's name and its network logo, before the tags", () => {
      const element = mountFor(5, [{ id: 5, network: 'bluesky', customTitle: 'Friends' }]);
      const first = element.querySelector('.pill')!;

      expect(first.textContent?.trim()).toBe('Friends');
      expect(first.getAttribute('title')).toBe('Friends');
      expect(first.querySelector('app-network-logo svg.bluesky')).not.toBeNull();
      expect(element.querySelectorAll('.pill')[1].textContent).toContain('Tech');
    });

    it('names an unrenamed home feed by its localised label', () => {
      const pill = mountFor(5, [{ id: 5, network: 'mastodon' }]).querySelector('.pill')!;

      expect(pill.querySelector('.name')?.textContent).toBe(
        TestBed.inject(TranslocoService).translate('reader.socialHome', { network: 'mastodon' }),
      );
      expect(pill.querySelector('app-network-logo svg.mastodon')).not.toBeNull();
    });

    it('links to the feed', () => {
      const pill = mountFor(5, [{ id: 5, network: 'mastodon' }]).querySelector('a.pill.feed')!;

      expect(pill.getAttribute('href')).toContain('subscription=5');
      expect(pill.getAttribute('href')).not.toContain('network=');
    });

    it('stops its click from bubbling so the parent entry does not open', () => {
      const element = mountFor(5, [{ id: 5, network: 'bluesky' }]);
      const parentClick = jest.fn();
      element.addEventListener('click', parentClick);

      element
        .querySelector('a.pill.feed')!
        .dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

      expect(parentClick).not.toHaveBeenCalled();
    });

    it('shows nothing for an ordinary feed or no subscription', () => {
      const feeds: SocialFeedFixture[] = [{ id: 5, network: 'bluesky' }];

      expect(mountFor(6, feeds).querySelectorAll('.pill').length).toBe(1);
      expect(mountFor(null, feeds).querySelectorAll('.pill').length).toBe(1);
    });
  });

  describe('story pill (#3205)', () => {
    function mountInStory(story: EntryStoryDto | null) {
      TestBed.configureTestingModule({
        imports: [EntryPillsComponent, provideTranslocoTesting()],
        providers: [provideRouter([{ path: '**', children: [] }]), ...provideEntryActionsContext()],
      });
      const fixture = TestBed.createComponent(EntryPillsComponent);
      fixture.componentRef.setInput('tags', [tag(1, 'Tech')]);
      fixture.componentRef.setInput('savedSearches', [savedSearch(5, 'climate')]);
      fixture.componentRef.setInput('story', story);
      fixture.componentRef.setInput(
        'labelled',
        anEntry({ isFavorite: true, labels: [{ id: 3, name: 'Work', color: null, icon: null }] }),
      );
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    }

    it('names the size of the story, with the Trending icon', () => {
      const pill = mountInStory({ id: 7, entryCount: 12 }).querySelector('a.pill.story')!;

      expect(pill.querySelector('.name')?.textContent).toBe('Story (12)');
      expect(pill.querySelector('app-icon')?.textContent?.trim()).toBe('trending_up');
    });

    it('links to the story over the current list but closes the open article', async () => {
      const pill = mountInStory({ id: 7, entryCount: 12 }).querySelector('a.pill.story')!;

      await TestBed.inject(Router).navigateByUrl('/?tag=56&entry=12-an-article');
      TestBed.tick();

      expect(pill.getAttribute('href')).toBe('/trending/stories/7?tag=56');
    });

    describe('on a reader route', () => {
      async function openReaderAt(url: string): Promise<RouterTestingHarness> {
        TestBed.configureTestingModule({
          imports: [provideTranslocoTesting()],
          providers: [
            provideRouter([{ matcher: readerMatcher, component: ReaderStubComponent }]),
            ...provideEntryActionsContext(),
          ],
        });
        return RouterTestingHarness.create(url);
      }

      const storyHref = (harness: RouterTestingHarness) =>
        harness.routeNativeElement?.querySelector('a.pill.story')?.getAttribute('href');

      it.each([
        ['/?tag=56', '/trending/stories/7?tag=56'],
        ['/searches/saved/5-climate', '/trending/stories/7?savedSearch=5-climate'],
        ['/searches/saved/all?entry=9', '/trending/stories/7?savedSearch=all'],
        ['/trending/stories/3?savedSearch=5-climate', '/trending/stories/7?savedSearch=5-climate'],
      ])('links from %s to %s', async (url, href) => {
        expect(storyHref(await openReaderAt(url))).toBe(href);
      });

      it('follows the reader to another saved search', async () => {
        const harness = await openReaderAt('/searches/saved/5-climate');

        await harness.navigateByUrl('/searches/saved/6-ports');

        expect(storyHref(harness)).toBe('/trending/stories/7?savedSearch=6-ports');
      });
    });

    it('stands after the saved searches and before the labels', () => {
      expect(pillNames(mountInStory({ id: 7, entryCount: 12 }))).toEqual([
        'Tech',
        'climate',
        'Story (12)',
        'Work',
      ]);
    });

    it('stops its click from bubbling so the parent entry does not open', () => {
      const element = mountInStory({ id: 7, entryCount: 12 });
      const parentClick = jest.fn();
      element.addEventListener('click', parentClick);

      element
        .querySelector('a.pill.story')!
        .dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

      expect(parentClick).not.toHaveBeenCalled();
    });

    it('shows nothing for an entry outside any story', () => {
      expect(pillNames(mountInStory(null))).toEqual(['Tech', 'climate', 'Work']);
    });
  });

  describe('label pills', () => {
    const labels = (count: number) =>
      ['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'].slice(0, count).map((name, index) => ({
        id: index + 1,
        name,
        color: null,
        icon: null,
      }));

    function mountLabelled(
      entry: EntryDto,
      selection: Selection | null = null,
      order: Signal<ReadonlyMap<number, number>> | string[] = [],
    ) {
      const orderSignal = Array.isArray(order)
        ? signal(
            new Map(
              order.map((name, index) => [
                labels(5).find((label) => label.name === name)!.id,
                index,
              ]),
            ),
          )
        : order;
      TestBed.resetTestingModule();
      const open = jest.fn();
      const actions = { open: jest.fn() } as unknown as EntryActionHandler;
      TestBed.configureTestingModule({
        imports: [EntryPillsComponent, provideTranslocoTesting()],
        providers: [
          provideRouter([{ path: '**', children: [] }]),
          { provide: LabelMenu, useValue: { open, isOpenAt: () => false } },
          { provide: EntryActionHandler, useValue: actions },
          { provide: LabelsStore, useValue: { order: orderSignal } },
          ...(selection === null
            ? []
            : [{ provide: ListContext, useValue: { selection: signal(selection) } }]),
        ],
      });
      const fixture = TestBed.createComponent(EntryPillsComponent);
      fixture.componentRef.setInput('labelled', entry);
      fixture.detectChanges();
      return { element: fixture.nativeElement as HTMLElement, open, actions, fixture };
    }

    const labelPills = (element: HTMLElement) => [...element.querySelectorAll('a.pill.label')];

    it('shows the first three labels by name and a +1 button for a fourth', () => {
      const { element } = mountLabelled(anEntry({ isFavorite: true, labels: labels(4) }));

      expect(labelPills(element).map((pill) => pill.querySelector('.name')?.textContent)).toEqual([
        'Alpha',
        'Beta',
        'Gamma',
      ]);
      expect(element.querySelector('button.more')?.textContent?.trim()).toBe('+1');
    });

    it('draws each pill with its label glyph and colour, the plain label icon when unstyled', () => {
      const styled = { id: 7, name: 'Dinner', color: '#ff8800', icon: 'restaurant' };
      const { element } = mountLabelled(
        anEntry({ isFavorite: true, labels: [styled, ...labels(1)] }),
      );

      const glyphs = labelPills(element).map((pill) => pill.querySelector<HTMLElement>('app-icon'));
      expect(glyphs.map((glyph) => glyph?.textContent?.trim())).toEqual(['label', 'restaurant']);
      expect(glyphs[1]?.style.color).toBe('var(--glyph-tint, #ff8800)');
      expect(glyphs[0]?.style.color).toBe('');
      expect(glyphs[0]?.classList.contains('user-colour')).toBe(false);
      expect(element.querySelector('.pill.label .dot')).toBeNull();
    });

    it('shows no +N button for three labels', () => {
      const { element } = mountLabelled(anEntry({ isFavorite: true, labels: labels(3) }));

      expect(element.querySelector('button.more')).toBeNull();
    });

    it('orders the labels as the reader does in the sidebar, whatever order the entry delivers', () => {
      const entry = anEntry({ isFavorite: true, labels: labels(2) });

      const { element } = mountLabelled(entry, null, ['Beta', 'Alpha']);

      expect(labelPills(element).map((pill) => pill.querySelector('.name')?.textContent)).toEqual([
        'Beta',
        'Alpha',
      ]);
    });

    it('re-sorts when the store order changes', () => {
      const order = signal(
        new Map([
          [1, 0],
          [2, 1],
        ]),
      );
      const { element, fixture } = mountLabelled(
        anEntry({ isFavorite: true, labels: labels(2) }),
        null,
        order,
      );

      order.set(
        new Map([
          [2, 0],
          [1, 1],
        ]),
      );
      fixture.detectChanges();

      expect(labelPills(element).map((pill) => pill.querySelector('.name')?.textContent)).toEqual([
        'Beta',
        'Alpha',
      ]);
    });

    it('links to the kept list of the label inside Kept', () => {
      const { element } = mountLabelled(
        anEntry({ isFavorite: true, isKept: true, labels: labels(1) }),
        {
          kind: 'kept',
        },
      );

      const href = labelPills(element)[0].getAttribute('href')!;
      expect(href).toContain('view=kept');
      expect(href).toContain('label=1');
    });

    it('links to Favorites outside both lists when the entry is a favorite', () => {
      const { element } = mountLabelled(
        anEntry({ isFavorite: true, isKept: true, labels: labels(1) }),
        { kind: 'all', unread: false },
      );

      expect(labelPills(element)[0].getAttribute('href')).toContain('view=favorites');
    });

    it('links to Kept without a list context when the entry is only kept', () => {
      const { element } = mountLabelled(anEntry({ isKept: true, labels: labels(1) }));

      expect(labelPills(element)[0].getAttribute('href')).toContain('view=kept');
    });

    it('shows no label pill on an entry that is neither favorite nor kept', () => {
      const { element } = mountLabelled(anEntry({ labels: labels(2) }));

      expect(labelPills(element)).toEqual([]);
      expect(element.querySelector('button.more')).toBeNull();
    });

    it('opens the label menu from the +N button with the entry, the button and its handler', () => {
      const entry = anEntry({ isFavorite: true, labels: labels(4) });
      const { element, open, actions } = mountLabelled(entry);
      const button = element.querySelector<HTMLButtonElement>('button.more')!;
      const parentClick = jest.fn();
      element.addEventListener('click', parentClick);

      button.click();

      expect(open).toHaveBeenCalledWith(entry, button, actions);
      expect(button.getAttribute('aria-haspopup')).toBe('menu');
      expect(parentClick).not.toHaveBeenCalled();
    });

    it('stops a label pill click from bubbling', () => {
      const { element } = mountLabelled(anEntry({ isFavorite: true, labels: labels(1) }));
      const parentClick = jest.fn();
      element.addEventListener('click', parentClick);

      labelPills(element)[0].dispatchEvent(
        new MouseEvent('click', { bubbles: true, cancelable: true }),
      );

      expect(parentClick).not.toHaveBeenCalled();
    });
  });
});
