import { TestBed } from '@angular/core/testing';
import { OwnInstanceLinks } from '../../own-instance/own-instance-links.service';
import { ArticleSiteComponent } from './article-site.component';

beforeEach(() =>
  TestBed.configureTestingModule({
    providers: [{ provide: OwnInstanceLinks, useValue: { open: (address: string) => address } }],
  }),
);

function render(site: { name: string; url: string; iconUrl: string | null }): HTMLElement {
  const fixture = TestBed.createComponent(ArticleSiteComponent);
  fixture.componentRef.setInput('site', site);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('ArticleSiteComponent', () => {
  it("shows the site's icon and a link to the site", () => {
    const element = render({
      name: 'Models and Risk - Blog',
      url: 'https://blog.test/',
      iconUrl: 'https://blog.test/icon.png',
    });

    expect(element.querySelector('app-favicon img')?.getAttribute('src')).toBe(
      'https://blog.test/icon.png',
    );
    const link = element.querySelector('a')!;
    expect(link.textContent?.trim()).toBe('Models and Risk - Blog');
    expect(link.getAttribute('href')).toBe('https://blog.test/');
    expect(link.getAttribute('target')).toBe('_blank');
    expect(link.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('renders no icon element without an icon url', () => {
    const element = render({ name: 'Blog', url: 'https://blog.test/', iconUrl: null });

    expect(element.querySelector('app-favicon')).toBeNull();
    expect(element.querySelector('a')?.textContent?.trim()).toBe('Blog');
  });
});
