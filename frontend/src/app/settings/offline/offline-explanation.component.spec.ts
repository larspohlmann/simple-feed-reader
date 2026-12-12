import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { OfflineExplanationComponent } from './offline-explanation.component';

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15';
const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15';
const HOME_SCREEN_HINT =
  'On iPhone and iPad, add the app to your home screen: otherwise Safari may delete the saved articles after a few weeks.';

describe('OfflineExplanationComponent', () => {
  afterEach(() => {
    jest.restoreAllMocks();
    Reflect.deleteProperty(navigator, 'standalone');
    Reflect.deleteProperty(navigator, 'maxTouchPoints');
  });

  function device(userAgent: string, maxTouchPoints = 0): void {
    jest.spyOn(navigator, 'userAgent', 'get').mockReturnValue(userAgent);
    Object.defineProperty(navigator, 'maxTouchPoints', {
      value: maxTouchPoints,
      configurable: true,
    });
  }

  function runningStandalone(): void {
    const original = window.matchMedia;
    jest
      .spyOn(window, 'matchMedia')
      .mockImplementation((query) =>
        query === '(display-mode: standalone)'
          ? ({ ...original(query), matches: true } as MediaQueryList)
          : original(query),
      );
  }

  function render(): HTMLElement {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(OfflineExplanationComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  function homeScreenHint(element: HTMLElement): string | undefined {
    return element.querySelector('.home-screen')?.textContent?.trim();
  }

  it('opens with a short paragraph on what is saved', () => {
    device(MAC);
    const first = render().firstElementChild;
    expect(first?.tagName).toBe('P');
    expect(first?.textContent).toContain(
      'or when you tap Sync now, your Kept articles are saved on this device',
    );
  });

  it('lists the three modes as terms with their descriptions', () => {
    device(MAC);
    const modes = render().querySelector('dl');
    const terms = Array.from(modes?.querySelectorAll('dt') ?? []).map((term) =>
      term.textContent?.trim(),
    );
    expect(terms).toEqual(['Automatic', 'On', 'Off']);
    const descriptions = Array.from(modes?.querySelectorAll('dd') ?? []).map(
      (description) => description.textContent?.trim() ?? '',
    );
    expect(descriptions).toHaveLength(3);
    expect(descriptions[0]).toMatch(/^When the server stops answering/);
    expect(descriptions[1]).toMatch(/^The app stays in offline mode/);
    expect(descriptions[2]).toMatch(/^The app never switches to offline mode/);
  });

  it('splits the threshold trade-off of Automatic into two bullets before the skip hint', () => {
    device(MAC);
    const automatic = render().querySelector('dd')!;
    const bullets = Array.from(automatic.querySelectorAll('ul > li')).map((item) =>
      item.textContent?.trim(),
    );
    expect(bullets).toEqual([
      'A shorter time switches sooner on a dead connection, but may trip on a brief dropout.',
      'A longer time rides out dropouts, but you wait longer.',
    ]);
    expect(automatic.lastElementChild?.textContent?.trim()).toBe(
      'Switch to offline mode skips the wait.',
    );
  });

  it('puts the secure-connection need under its own subheading', () => {
    device(MAC);
    const heading = render().querySelector('h3');
    expect(heading?.textContent?.trim()).toBe('Secure connection');
    expect(heading?.nextElementSibling?.textContent).toContain(
      'Offline reading needs a secure connection (HTTPS).',
    );
  });

  it('links to the Tailscale HTTPS guide in a new tab', () => {
    device(MAC);
    const link = render().querySelector('a');
    expect(link?.textContent?.trim()).toBe('Enabling HTTPS in Tailscale');
    expect(link?.getAttribute('href')).toBe('https://tailscale.com/kb/1153/enabling-https');
    expect(link?.getAttribute('target')).toBe('_blank');
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('shows the home-screen hint only on iOS outside the home screen', () => {
    device(IPHONE);
    const element = render();
    expect(homeScreenHint(element)).toBe(HOME_SCREEN_HINT);
    expect(element.lastElementChild?.classList).toContain('home-screen');

    device(MAC, 5);
    expect(homeScreenHint(render())).toBe(HOME_SCREEN_HINT);

    device(MAC);
    expect(homeScreenHint(render())).toBeUndefined();
  });

  it('hides the home-screen hint when the app runs from the home screen', () => {
    device(IPHONE);
    runningStandalone();
    expect(homeScreenHint(render())).toBeUndefined();
  });

  it('hides the home-screen hint when Safari reports a standalone launch', () => {
    device(IPHONE);
    Object.defineProperty(navigator, 'standalone', { value: true, configurable: true });
    expect(homeScreenHint(render())).toBeUndefined();
  });
});
