import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { aiConfig } from '../../../testing/ai-config-testing';
import { storiesState } from '../../../testing/stories-settings';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { PREFERENCES_WRITER } from '../../core/preferences/preferences-writer';
import { AiConfig, AiSettingsService } from '../ai/ai-settings.service';
import { TrendingSectionComponent } from './trending-section.component';
import en from '../../../../public/i18n/en.json';

describe('TrendingSectionComponent', () => {
  let http: HttpTestingController;
  let preferences: PreferencesService;
  let configs: ReturnType<typeof signal<readonly AiConfig[]>>;
  let load: jest.Mock;

  function mount(): ComponentFixture<TrendingSectionComponent> {
    configs = signal<readonly AiConfig[]>([]);
    load = jest.fn();
    const stub = {
      configs,
      load,
      activeReady: () => configs().find((each) => each.active)?.ready ?? false,
    };
    localStorage.clear();
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideAccountIdentity(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    }).overrideComponent(TrendingSectionComponent, {
      set: { providers: [{ provide: AiSettingsService, useValue: stub }] },
    });
    http = TestBed.inject(HttpTestingController);
    preferences = TestBed.inject(PreferencesService);
    const fixture = TestBed.createComponent(TrendingSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  afterEach(() => http.verify());

  it('offers the Trending switch, shown by default, with or without an AI connection', () => {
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

  it('shows the Trending stories settings only while an AI connection is ready', () => {
    const fixture = mount();
    configs.set([aiConfig({ id: 1, active: true, ready: false })]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-stories-section')).toBeNull();
    http.expectNone('/api/me/ai/stories');

    configs.set([aiConfig({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    http.expectOne('/api/me/ai/stories').flush(storiesState());
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="story-titles"]')).not.toBeNull();
  });

  it('loads the connections on construction', () => {
    mount();
    expect(load).toHaveBeenCalledTimes(1);
  });
});
