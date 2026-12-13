import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { FakeRelatedArticles } from '../../../../testing/related-articles-testing';
import { RelatedArticles } from './related-articles';
import { RelatedArticlesLinkComponent } from './related-articles-link.component';

describe('RelatedArticlesLinkComponent', () => {
  let related: FakeRelatedArticles;

  function mount(memberCount: number) {
    related = new FakeRelatedArticles();
    related.memberCount.set(memberCount);
    TestBed.configureTestingModule({
      imports: [RelatedArticlesLinkComponent, provideTranslocoTesting()],
      providers: [{ provide: RelatedArticles, useValue: related }],
    });
    const fixture = TestBed.createComponent(RelatedArticlesLinkComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('renders nothing without related articles', () => {
    expect((mount(0).nativeElement as HTMLElement).querySelector('a')).toBeNull();
  });

  it('names the count', () => {
    const link = (mount(3).nativeElement as HTMLElement).querySelector('a.related-link')!;

    expect(link.textContent).toContain('Related articles (3)');
    expect(link.getAttribute('href')).toBe('#related');
  });

  it('expands the section and asks for the jump once', () => {
    const fixture = mount(3);
    const jumps = jest.fn();
    fixture.componentInstance.jump.subscribe(jumps);
    const click = new MouseEvent('click', { cancelable: true });

    (fixture.nativeElement as HTMLElement).querySelector('a.related-link')!.dispatchEvent(click);

    expect(click.defaultPrevented).toBe(true);
    expect(related.expanded()).toBe(true);
    expect(jumps).toHaveBeenCalledTimes(1);
  });
});
