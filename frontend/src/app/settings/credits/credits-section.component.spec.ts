import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { CreditsSectionComponent } from './credits-section.component';
import { CREDIT_GROUPS } from './credits';

describe('CreditsSectionComponent', () => {
  function mount(): HTMLElement {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(CreditsSectionComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  function links(element: HTMLElement): HTMLAnchorElement[] {
    return Array.from(element.querySelectorAll<HTMLAnchorElement>('a[href^="https://"]'));
  }

  it('renders one external link per credit', () => {
    const urls = CREDIT_GROUPS.flatMap((group) => group.credits.map((credit) => credit.url));

    expect(links(mount()).map((link) => link.getAttribute('href'))).toEqual(urls);
    expect(urls.length).toBe(15);
  });

  it('opens every link in a new tab without an opener', () => {
    for (const link of links(mount())) {
      expect(link.getAttribute('target')).toBe('_blank');
      expect(link.getAttribute('rel')).toBe('noopener noreferrer');
    }
  });

  it('names each link for its project, not its licence', () => {
    const names = CREDIT_GROUPS.flatMap((group) => group.credits.map((credit) => credit.name));

    expect(links(mount()).map((link) => link.firstChild?.textContent?.trim())).toEqual(names);
  });

  it('shows each credit with its licence', () => {
    const text = mount().textContent ?? '';

    for (const expected of [
      'Readability.php',
      'Apache-2.0',
      'Snowball stopwords',
      'tranco-list.eu',
    ]) {
      expect(text).toContain(expected);
    }
  });

  it('titles the four groups', () => {
    const text = mount().textContent ?? '';

    for (const title of ['Libraries', 'Fonts', 'Icons', 'Data']) {
      expect(text).toContain(title);
    }
  });
});
