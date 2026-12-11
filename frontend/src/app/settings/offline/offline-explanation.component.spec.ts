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

  it('explains the three modes and the secure-connection need', () => {
    device(MAC);
    const text = render().textContent ?? '';
    expect(text).toContain('Your Kept articles are saved on this device');
    expect(text).toContain('Automatic: when the server stops answering');
    expect(text).toContain('On: the app stays in offline mode');
    expect(text).toContain('Off: the app never switches to offline mode');
    expect(text).toContain('Offline reading needs a secure connection (HTTPS).');
  });

  it('links to the Tailscale HTTPS guide in a new tab', () => {
    device(MAC);
    const link = render().querySelector('a');
    expect(link?.textContent?.trim()).toBe('Enabling HTTPS in Tailscale');
    expect(link?.getAttribute('href')).toBe('https://tailscale.com/kb/1153/enabling-https');
    expect(link?.getAttribute('target')).toBe('_blank');
    expect(link?.getAttribute('rel')).toBe('noopener');
  });

  it('shows the home-screen hint only on iOS outside the home screen', () => {
    device(IPHONE);
    expect(homeScreenHint(render())).toBe(HOME_SCREEN_HINT);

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
