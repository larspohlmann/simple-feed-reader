import { TestBed } from '@angular/core/testing';
import { HandednessService } from '../../core/preferences/handedness.service';
import { ReadingWidthService } from '../../core/preferences/reading-width.service';
import { SidebarCountsService } from '../../core/preferences/sidebar-counts.service';
import { SidebarStyleService } from '../../core/preferences/sidebar-style.service';
import { ThemeNameService } from '../../core/preferences/theme-name.service';
import { PREFERENCES_WRITER } from '../../core/preferences/preferences-writer';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AppearanceSectionComponent } from './appearance-section.component';
import en from '../../../../public/i18n/en.json';

describe('AppearanceSectionComponent', () => {
  beforeEach(() => localStorage.clear());

  function mount() {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [provideAccountIdentity()],
    });
    const fixture = TestBed.createComponent(AppearanceSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('renders the appearance rows in one settings group, in order', () => {
    const element = mount().nativeElement as HTMLElement;
    const titles = Array.from(element.querySelectorAll('.row-title')).map((title) =>
      title.textContent?.replace(en.settings.experimental, '').trim(),
    );

    expect(element.querySelectorAll('app-settings-group')).toHaveLength(1);
    expect(titles).toEqual([
      'Theme',
      'Article width',
      'Magazine style',
      'Sidebar style',
      'Unread counts in the sidebar',
      'Handedness',
      'Reading focus',
    ]);
  });

  it('offers a segmented choice for the magazine style, the sidebar style, the theme, the handedness and the article width', () => {
    const element = mount().nativeElement as HTMLElement;
    const labels = Array.from(element.querySelectorAll('app-segmented-choice [role="group"]')).map(
      (group) => group.getAttribute('aria-label'),
    );

    expect(labels).toEqual([
      'Theme',
      'Article width',
      'Magazine style',
      'Sidebar style',
      'Handedness',
    ]);
  });

  it('writes the sidebar style picked in its segmented choice', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const boxed = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLButtonElement>(
        '[aria-label="Sidebar style"] button',
      ),
    ).find((button) => button.textContent?.trim() === en.settings.sidebarStyleOption.boxed)!;

    boxed.click();
    fixture.detectChanges();

    expect(TestBed.inject(SidebarStyleService).style()).toBe('boxed');
    expect(write).toHaveBeenCalledWith({ sidebarStyle: 'boxed' });
  });

  it('surfaces a banner when the sidebar style write failed', () => {
    const fixture = mount();
    TestBed.inject(SidebarStyleService).saveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.sidebarStyleSaveFailed);
  });

  it('writes the theme picked in its segmented choice', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const classic = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLButtonElement>(
        '[aria-label="Theme"] button',
      ),
    ).find((button) => button.textContent?.trim() === en.settings.themeOption.classic)!;

    classic.click();
    fixture.detectChanges();

    expect(TestBed.inject(ThemeNameService).name()).toBe('classic');
    expect(write).toHaveBeenCalledWith({ theme: 'classic' });
  });

  it('surfaces a banner when the theme write failed', () => {
    const fixture = mount();
    TestBed.inject(ThemeNameService).saveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.themeSaveFailed);
  });

  it('writes the handedness picked in its segmented choice', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const left = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLButtonElement>(
        '[aria-label="Handedness"] button',
      ),
    ).find((button) => button.textContent?.trim() === en.settings.handednessOption.left)!;

    left.click();
    fixture.detectChanges();

    expect(TestBed.inject(HandednessService).hand()).toBe('left');
    expect(write).toHaveBeenCalledWith({ handedness: 'left' });
  });

  it('surfaces a banner when the handedness write failed', () => {
    const fixture = mount();
    TestBed.inject(HandednessService).saveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.handednessSaveFailed);
  });

  it('writes the article width picked in its segmented choice', () => {
    const fixture = mount();
    const write = jest.spyOn(TestBed.inject(PREFERENCES_WRITER), 'write');
    const options = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLButtonElement>(
        '[role="group"][aria-label="Article width"] button',
      ),
    );

    expect(options).toHaveLength(3);
    const wide = options.find(
      (button) => button.textContent?.trim() === en.settings.readingWidthOption.wide,
    )!;

    wide.click();
    fixture.detectChanges();

    expect(TestBed.inject(ReadingWidthService).width()).toBe('wide');
    expect(write).toHaveBeenCalledWith({ readingWidth: 'wide' });
  });

  it('surfaces a banner when the article width write failed', () => {
    const fixture = mount();
    TestBed.inject(ReadingWidthService).saveFailed.set(true);
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain(en.settings.readingWidthSaveFailed);
  });

  it('marks only reading focus as experimental', () => {
    const badges = mount().nativeElement.querySelectorAll('.row-title .badge');

    expect(badges).toHaveLength(1);
    expect(badges[0].textContent.trim()).toBe(en.settings.experimental);
    expect(
      badges[0].closest('app-settings-row').querySelector('#reading-focus-toggle'),
    ).not.toBeNull();
  });

  it('offers reading focus disabled by default (#2602)', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector('#reading-focus-toggle') as HTMLInputElement;

    expect(fixture.nativeElement.textContent).toContain('Reading focus');
    expect(toggle.checked).toBe(false);
  });

  it('stores the reading focus setting when toggled', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector('#reading-focus-toggle') as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(toggle.checked).toBe(true);
    expect(localStorage.getItem('sfr.readingFocus')).toBe('true');
  });

  it('offers sidebar counts, shown by default', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector(
      '#sidebar-counts-toggle',
    ) as HTMLInputElement;

    expect(fixture.nativeElement.textContent).toContain(en.settings.sidebarCounts);
    expect(toggle.checked).toBe(true);
  });

  it('hides sidebar counts through its toggle', () => {
    const fixture = mount();
    const toggle = fixture.nativeElement.querySelector(
      '#sidebar-counts-toggle',
    ) as HTMLInputElement;

    toggle.click();
    fixture.detectChanges();

    expect(TestBed.inject(SidebarCountsService).visible()).toBe(false);
  });
});
