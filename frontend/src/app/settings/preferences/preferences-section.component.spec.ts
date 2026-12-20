import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { LanguageService } from '../../core/i18n/language.service';
import { ListAutoplayService } from '../../core/preferences/list-autoplay.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { PREFERENCES_WRITER } from '../../core/preferences/preferences-writer';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { PreferencesSectionComponent } from './preferences-section.component';
import en from '../../../../public/i18n/en.json';

describe('PreferencesSectionComponent', () => {
  let saveFailed: ReturnType<typeof signal<boolean>>;
  let preferences: PreferencesService;

  beforeEach(() => localStorage.clear());

  function mount() {
    TestBed.resetTestingModule();
    saveFailed = signal(false);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideAccountIdentity(),
        { provide: LanguageService, useValue: { lang: signal('en'), set: jest.fn(), saveFailed } },
      ],
    });
    preferences = TestBed.inject(PreferencesService);
    const fixture = TestBed.createComponent(PreferencesSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('renders the section as a settings group', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('app-settings-group')).not.toBeNull();
  });

  it('shows the experimental badge beside the scraping row title', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.row-title .badge')?.textContent?.trim()).toBe(
      en.settings.experimental,
    );
  });

  it('offers a segmented choice for the language alone', () => {
    const element = mount().nativeElement as HTMLElement;
    const labels = Array.from(element.querySelectorAll('app-segmented-choice [role="group"]')).map(
      (group) => group.getAttribute('aria-label'),
    );

    expect(labels).toEqual(['Language']);
  });

  it('keeps language, scraping, mark-read confirmation and list autoplay, and no appearance row', () => {
    const element = mount().nativeElement as HTMLElement;
    const toggleIds = Array.from(
      element.querySelectorAll('app-settings-stack > app-settings-group app-toggle input'),
    ).map((input) => input.id);

    expect(toggleIds).toEqual([
      'scrape-fallback-toggle',
      'trending-toggle',
      'confirm-mark-read-toggle',
      'list-autoplay-toggle',
    ]);
    expect(element.querySelector('#reading-focus-toggle')).toBeNull();
    expect(element.querySelector('#sidebar-counts-toggle')).toBeNull();
    expect(element.querySelector('app-sharing-settings')).not.toBeNull();
  });

  it('shows no banner while the language write has not failed', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('app-error-banner')).toBeNull();
  });

  it('surfaces a banner when the language write failed', () => {
    const fixture = mount();
    saveFailed.set(true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    const banner = element.querySelector('app-error-banner');
    expect(banner).not.toBeNull();
    expect(banner?.textContent).toContain('could not be saved to your account');
  });

  it('renders the scraping toggle marked experimental', () => {
    const fixture = mount();
    const text = fixture.nativeElement.textContent as string;

    expect(text).toContain('Experimental');
    expect(fixture.nativeElement.querySelector('app-toggle')).not.toBeNull();
  });

  it('writes the preference when toggled', () => {
    const fixture = mount();
    const input = fixture.nativeElement.querySelector(
      'app-toggle input[type="checkbox"]',
    ) as HTMLInputElement;

    input.click();
    fixture.detectChanges();

    expect(preferences.scrapeFallbackEnabled()).toBe(true);
  });

  it('toggles the control when the visible label text is clicked, not only the switch', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    const label = element.querySelector('.row-title label') as HTMLLabelElement;
    const input = element.querySelector('app-toggle input[type="checkbox"]') as HTMLInputElement;

    expect(label.htmlFor).toBe(input.id);
    label.click();
    fixture.detectChanges();

    expect(preferences.scrapeFallbackEnabled()).toBe(true);
  });

  it('offers Trending, shown by default', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    const toggle = element.querySelector('#trending-toggle') as HTMLInputElement;

    expect(element.textContent).toContain(en.settings.trendingHint);
    expect(toggle.checked).toBe(true);
  });

  it('writes the Trending preference when toggled', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const toggle = fixture.nativeElement.querySelector('#trending-toggle') as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(preferences.trendingEnabled()).toBe(false);
    expect(write).toHaveBeenCalledWith({ trendingEnabled: false });
  });

  it('surfaces a banner when the Trending write failed', () => {
    const fixture = mount();
    preferences.trendingSaveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.trendingSaveFailed);
  });

  it('surfaces a banner when the mark-read confirmation write failed', () => {
    const fixture = mount();
    preferences.confirmMarkReadSaveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.confirmMarkReadSaveFailed);
  });

  it('writes the mark-read confirmation preference when toggled', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const toggle = fixture.nativeElement.querySelector(
      '#confirm-mark-read-toggle',
    ) as HTMLInputElement;

    expect(toggle.checked).toBe(true);
    toggle.click();
    fixture.detectChanges();

    expect(preferences.confirmMarkRead()).toBe(false);
    expect(write).toHaveBeenCalledWith({ confirmMarkRead: false });
  });

  it('offers list autoplay, switched on by default', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector('#list-autoplay-toggle') as HTMLInputElement;

    expect(fixture.nativeElement.textContent).toContain(en.settings.listAutoplay);
    expect(toggle.checked).toBe(true);
  });

  it('switches list autoplay off through its toggle', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector('#list-autoplay-toggle') as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(TestBed.inject(ListAutoplayService).enabled()).toBe(false);
  });
});
