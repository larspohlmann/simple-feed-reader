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
        { provide: ArticlePageComponent, useValue: { scrollToElement } },
      ],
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
});
