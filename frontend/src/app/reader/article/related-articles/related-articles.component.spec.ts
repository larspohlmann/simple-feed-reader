import { WritableSignal, computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { neverRecoveringImageProxy } from '../../../../testing/image-proxy-testing';
import { anEntry } from '../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import { provideSocialAccounts } from '../../../../testing/social-accounts-testing';
import { FakeRelatedArticles } from '../../../../testing/related-articles-testing';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { planMagazine } from '../../list/magazine/magazine-planner';
import { MagazineStyleService } from '../../../core/preferences/magazine-style.service';
import { MagazineStyle } from '../../../core/preferences/magazine-style';
import { ArticlePageComponent } from '../article-page/article-page.component';
import { RelatedArticles } from './related-articles';
import { RelatedArticlesComponent } from './related-articles.component';
import { RelatedEntryActions } from './related-entry-actions';
import { RelatedLinkNavigation } from './related-link-navigation';
import { RelatedTrail } from './related-trail';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { TrendingFollowAction } from '../../trending/trending-follow-action';
import { RelatedStoryFollowComponent } from './related-story-follow.component';

describe('RelatedArticlesComponent', () => {
  let related: FakeRelatedArticles;
  let magazineStyle: WritableSignal<MagazineStyle>;
  let scrollToElement: jest.Mock;

  function mount() {
    magazineStyle = signal<MagazineStyle>('boxed');
    related = new FakeRelatedArticles();
    scrollToElement = jest.fn();
    TestBed.configureTestingModule({
      imports: [RelatedArticlesComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: { open: jest.fn() } },
        { provide: ImageProxyService, useValue: neverRecoveringImageProxy() },
        { provide: LinkReaderNavigation, useValue: { openAlone: jest.fn() } },
        provideRouter([]),
        { provide: RelatedArticles, useValue: related },
        { provide: RelatedTrail, useValue: { record: jest.fn() } },
        {
          provide: MagazineStyleService,
          useValue: { airy: computed(() => magazineStyle() === 'airy') },
        },
        { provide: FollowedStoriesStore, useValue: { isFollowed: () => false } },
        { provide: ArticlePageComponent, useValue: { scrollToElement } },
      ],
    });
    TestBed.overrideComponent(RelatedStoryFollowComponent, {
      set: { providers: [{ provide: TrendingFollowAction, useValue: { toggle: jest.fn() } }] },
    });
    return TestBed.createComponent(RelatedArticlesComponent);
  }

  function withArticles(fixture: ReturnType<typeof mount>, count = 3): HTMLElement {
    related.items.set(
      Array.from({ length: count }, (_, index) =>
        anEntry({ id: index + 1, subscriptionId: index + 1, title: `Story ${index + 1}` }),
      ),
    );
    related.memberCount.set(count);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  it('opens its cards through the actions that remember the trail (#2919)', () => {
    const fixture = mount();

    expect(fixture.debugElement.injector.get(EntryActionHandler)).toBeInstanceOf(
      RelatedEntryActions,
    );
  });

  it('opens its link cards in the reader through the navigation that remembers the trail (#2965)', () => {
    const fixture = mount();

    expect(fixture.debugElement.injector.get(LinkReaderNavigation)).toBeInstanceOf(
      RelatedLinkNavigation,
    );
  });

  it('renders nothing without related articles', () => {
    const fixture = mount();
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('.related-toggle')).toBeNull();
  });

  it('starts collapsed, naming the count', () => {
    const element = withArticles(mount());

    const toggle = element.querySelector('button.related-toggle')!;
    expect(toggle.textContent).toContain('Related articles · 3');
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    expect(element.querySelector('app-magazine-block')).toBeNull();
  });

  it('expands into one magazine block per planned block', () => {
    const fixture = mount();
    const element = withArticles(fixture);

    element.querySelector<HTMLButtonElement>('button.related-toggle')!.click();
    fixture.detectChanges();

    const planned = planMagazine({ items: related.items(), grouping: true, complete: true });
    expect(element.querySelectorAll('app-magazine-block').length).toBe(planned.length);
    expect(element.querySelector('.related-toggle')!.getAttribute('aria-expanded')).toBe('true');
  });

  it('shows no story pill on its cards, which are all of the story (#3205)', () => {
    const fixture = mount();
    related.expanded.set(true);
    related.items.set([anEntry({ story: { id: 7, entryCount: 12 } })]);
    related.memberCount.set(1);
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-entry-meta')).not.toBeNull();
    expect(element.querySelector('.pill.story')).toBeNull();
  });

  it('loads the next page from its foot while there is more', () => {
    const fixture = mount();
    related.hasMore.set(true);
    related.expanded.set(true);
    const element = withArticles(fixture);

    const button = element.querySelector<HTMLButtonElement>('button.load-more')!;
    expect(button.textContent).toContain('Load more');
    button.click();

    expect(related.loadMore).toHaveBeenCalledTimes(1);
  });

  it('shows no foot on the last page', () => {
    const fixture = mount();
    related.expanded.set(true);

    expect(withArticles(fixture).querySelector('button.load-more')).toBeNull();
  });

  it('lays the cards out in the reader’s magazine style', () => {
    const fixture = mount();
    related.expanded.set(true);
    const element = withArticles(fixture);
    expect(element.querySelector('.blocks')!.classList).not.toContain('airy');

    magazineStyle.set('airy');
    fixture.detectChanges();

    expect(element.querySelector('.blocks')!.classList).toContain('airy');
  });

  it('keeps room for its first page while that loads', () => {
    const fixture = mount();
    related.expanded.set(true);
    related.loadingFirstPage.set(true);
    const element = withArticles(fixture, 0);
    related.memberCount.set(2);
    fixture.detectChanges();

    expect(element.querySelector('.blocks.loading app-skeleton')).not.toBeNull();

    related.loadingFirstPage.set(false);
    fixture.detectChanges();
    expect(element.querySelector('.blocks.loading, app-skeleton')).toBeNull();
  });

  it('scrolls the page to itself once a reveal has rendered it expanded', () => {
    const fixture = mount();
    const element = withArticles(fixture);
    let expandedAtScroll = false;
    scrollToElement.mockImplementation((target: HTMLElement) => {
      expandedAtScroll = target.querySelector('.blocks') !== null;
    });

    related.reveal();
    expect(scrollToElement).not.toHaveBeenCalled();
    fixture.detectChanges();

    expect(scrollToElement).toHaveBeenCalledWith(element);
    expect(expandedAtScroll).toBe(true);
  });

  describe('following the story (#2975)', () => {
    const bell = (element: HTMLElement) =>
      element.querySelector<HTMLButtonElement>('app-related-story-follow button');

    function mountInStory() {
      const fixture = mount();
      related.story.set({ id: 12, followed: false });
      return fixture;
    }

    it('shows the bell beside the heading, collapsed', () => {
      const element = withArticles(mountInStory());

      expect(bell(element)!.textContent).toContain('Follow story');
      expect(element.querySelector('h2 app-related-story-follow')).toBeNull();
    });

    it('shows no bell without a story', () => {
      expect(bell(withArticles(mount()))).toBeNull();
    });

    it('shows no bell while the section shows nothing', () => {
      const fixture = mountInStory();
      fixture.detectChanges();

      expect(bell(fixture.nativeElement as HTMLElement)).toBeNull();
    });

    it.each([false, true])(
      'leaves the section as it was when clicked, expanded: %s',
      (expanded) => {
        const fixture = mountInStory();
        related.expanded.set(expanded);
        const element = withArticles(fixture);

        bell(element)!.click();
        fixture.detectChanges();

        expect(related.expanded()).toBe(expanded);
      },
    );

    it('drops the bell when the story goes with the target', () => {
      const fixture = mountInStory();
      const element = withArticles(fixture);

      related.story.set(null);
      fixture.detectChanges();

      expect(bell(element)).toBeNull();
    });
  });
});
