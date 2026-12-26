import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { Subject, of } from 'rxjs';
import { LanguageService } from '../../core/i18n/language.service';
import { EntryTrait } from '../../core/preferences/entry-trait';
import { ListAutoplayService } from '../../core/preferences/list-autoplay.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { PREFERENCES_WRITER } from '../../core/preferences/preferences-writer';
import { HiddenEntriesReload } from '../../reader/state/hidden-entries-reload.service';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { PreferencesSectionComponent } from './preferences-section.component';
import en from '../../../../public/i18n/en.json';

describe('PreferencesSectionComponent', () => {
  let saveFailed: ReturnType<typeof signal<boolean>>;
  let preferences: PreferencesService;
  const hiddenEntriesReload = { reload: jest.fn() };

  beforeEach(() => {
    jest.clearAllMocks();
    localStorage.clear();
  });

  function mount() {
    TestBed.resetTestingModule();
    saveFailed = signal(false);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideAccountIdentity(),
        { provide: LanguageService, useValue: { lang: signal('en'), set: jest.fn(), saveFailed } },
        { provide: HiddenEntriesReload, useValue: hiddenEntriesReload },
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

  it('keeps language, mark-read confirmation, list autoplay, Shorts and scraping, in order, and no Trending or appearance row', () => {
    const element = mount().nativeElement as HTMLElement;
    const toggleIds = Array.from(
      element.querySelectorAll('app-settings-stack > app-settings-group app-toggle input'),
    ).map((input) => input.id);

    expect(toggleIds).toEqual([
      'confirm-mark-read-toggle',
      'article-link-menu-toggle',
      'list-autoplay-toggle',
      'hide-shorts-toggle',
      'scrape-fallback-toggle',
    ]);
    expect(element.querySelector('#trending-toggle')).toBeNull();
    expect(element.querySelector('#reading-focus-toggle')).toBeNull();
    expect(element.querySelector('#sidebar-counts-toggle')).toBeNull();
    expect(element.querySelector('app-sharing-section')).toBeNull();
    expect(element.querySelector('#sharing-toggle')).toBeNull();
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

  it('marks the scraping and link menu settings as experimental, and no others', () => {
    const rows = [...(mount().nativeElement as HTMLElement).querySelectorAll('app-settings-row')];
    const marked = rows.filter((row) => row.querySelector('.badge') !== null);

    expect(marked.map((row) => row.querySelector('app-toggle input')?.id)).toEqual([
      'article-link-menu-toggle',
      'scrape-fallback-toggle',
    ]);
    for (const row of marked) {
      expect(row.querySelector('.badge')?.textContent).toBe(en.settings.experimental);
    }
  });

  it('writes the preference when toggled', () => {
    const fixture = mount();
    const input = fixture.nativeElement.querySelector(
      '#scrape-fallback-toggle',
    ) as HTMLInputElement;

    input.click();
    fixture.detectChanges();

    expect(preferences.scrapeFallbackEnabled()).toBe(true);
  });

  it('toggles the control when the visible label text is clicked, not only the switch', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    const label = element.querySelector('label[for="scrape-fallback-toggle"]') as HTMLLabelElement;
    const input = element.querySelector('#scrape-fallback-toggle') as HTMLInputElement;

    expect(label.htmlFor).toBe(input.id);
    label.click();
    fixture.detectChanges();

    expect(preferences.scrapeFallbackEnabled()).toBe(true);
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

  it('offers the article link menu, switched off by default, with its description', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector(
      '#article-link-menu-toggle',
    ) as HTMLInputElement;

    expect(fixture.nativeElement.textContent).toContain(en.settings.articleLinkMenuHint);
    expect(toggle.checked).toBe(false);
  });

  it('writes the article link menu preference when toggled', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const toggle = fixture.nativeElement.querySelector(
      '#article-link-menu-toggle',
    ) as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(preferences.articleLinkMenu()).toBe(true);
    expect(write).toHaveBeenCalledWith({ articleLinkMenu: true });
  });

  it('surfaces a banner when the article link menu write failed', () => {
    const fixture = mount();
    preferences.articleLinkMenuSaveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.articleLinkMenuSaveFailed);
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

  it('offers to hide YouTube Shorts, switched off by default, with its description', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector('#hide-shorts-toggle') as HTMLInputElement;

    expect(fixture.nativeElement.textContent).toContain(en.settings.hideShortsHint);
    expect(toggle.checked).toBe(false);
  });

  it('reloads the lists once the Shorts choice is saved, and not before', () => {
    const fixture = mount();
    const answer = new Subject<boolean>();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write').mockReturnValue(answer);

    (fixture.nativeElement.querySelector('#hide-shorts-toggle') as HTMLInputElement).click();

    expect(write).toHaveBeenCalledWith({ hiddenTraits: { youtube_short: true } });
    expect(hiddenEntriesReload.reload).not.toHaveBeenCalled();

    fixture.destroy();
    answer.next(true);

    expect(hiddenEntriesReload.reload).toHaveBeenCalledTimes(1);
  });

  it('shows a banner and keeps the lists when the Shorts choice could not be saved', () => {
    const fixture = mount();
    const answer = new Subject<boolean>();
    jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write').mockReturnValue(answer);

    (fixture.nativeElement.querySelector('#hide-shorts-toggle') as HTMLInputElement).click();
    answer.next(false);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.hideShortsSaveFailed);
    expect(hiddenEntriesReload.reload).not.toHaveBeenCalled();
  });

  it('leaves the Shorts row without a banner when another trait could not be saved', () => {
    const fixture = mount();
    jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write').mockReturnValue(of(false));

    preferences.setTraitHidden('podcast' as EntryTrait, true, jest.fn());
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).not.toContain(en.settings.hideShortsSaveFailed);
  });
});
