import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { EVERY_RECOMMENDATION_CAPABILITY } from '../../../testing/recommendation-capabilities';
import { profileRun, profileState } from '../../../testing/profile-settings';
import { API_BASE_URL } from '../../core/api';
import { ScopedAiFailure } from '../ai/ai-failure';
import { AiConfig, AiSettingsService } from '../ai/ai-settings.service';
import { RecommendationSettingsState } from '../recommendations/recommendation-settings.service';
import { ForYouSectionComponent } from './for-you-section.component';

const config = (over: Partial<AiConfig> = {}): AiConfig => ({
  id: 1,
  name: null,
  baseUrl: 'https://api.example.test/v1',
  apiKeyHint: '1234',
  model: null,
  kind: 'llm',
  ready: false,
  active: false,
  suppressReasoning: true,
  suppressionRefused: false,
  batchConcurrency: 1,
  slowModel: false,
  maxBatchSize: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
  ...over,
});

const RECOMMENDATIONS: RecommendationSettingsState = {
  guidancePrompt: null,
  defaultGuidancePrompt: 'Prefer long-form articles.',
  fixedPrompt: { role: 'role', outputContract: 'contract' },
  expertDefaults: {
    guidancePrompt: null,
    favoritesCap: 40,
    candidatePoolSize: 500,
    picksLimit: 50,
    batchSize: 'medium',
    contextWindow: null,
  },
  expertBounds: {
    favoritesCap: { min: 0, max: 500 },
    candidatePoolSize: { min: 10, max: 5000 },
    picksLimit: { min: 1, max: 500 },
    contextWindow: { min: 4096, max: 2097152 },
  },
  favoritesCap: 50,
  candidatePoolSize: 400,
  lookbackDays: 2,
  picksLimit: 20,
  batchSize: 'medium',
  contextWindow: 128000,
  contextWindowOverride: null,
  contextWindowSource: 'provider',
  debugEnabled: false,
  autoGenerateIntervalHours: null,
  workerAlive: true,
  showScoreAndReasons: false,
};

describe('ForYouSectionComponent', () => {
  let http: HttpTestingController;
  let configs: ReturnType<typeof signal<readonly AiConfig[]>>;
  let load: jest.Mock;
  let loaded: ReturnType<typeof signal<boolean>>;
  let failure: ReturnType<typeof signal<ScopedAiFailure | null>>;

  function mount(): ComponentFixture<ForYouSectionComponent> {
    configs = signal<readonly AiConfig[]>([]);
    load = jest.fn();
    loaded = signal(true);
    failure = signal<ScopedAiFailure | null>(null);
    const stub = {
      configs,
      load,
      loaded,
      failure,
      activeReady: () => configs().find((each) => each.active)?.ready ?? false,
    };
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: '' },
      ],
    }).overrideComponent(ForYouSectionComponent, {
      set: { providers: [{ provide: AiSettingsService, useValue: stub }] },
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ForYouSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  const flushProfile = (): void => {
    http.expectOne('/api/me/ai/profile').flush(profileState());
    http.expectOne('/api/me/ai/profile/runs/current').flush(profileRun());
  };

  const flushReady = (): void => {
    flushProfile();
    http.expectOne('/api/me/ai/recommendations').flush(RECOMMENDATIONS);
    http
      .expectOne('/api/recommendations/runs/debug-log')
      .flush({ run: null, runs: [], entries: [] });
    http
      .expectOne((request) => request.url === '/api/recommendations/runs/history')
      .flush({ totalCostNanoCredits: null, months: [], latest: null });
  };

  afterEach(() => http.verify());

  it('loads the connections on construction', () => {
    mount();
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('shows the setup hint linking to AI while no active connection is ready, and fetches nothing', () => {
    const fixture = mount();
    configs.set([config({ id: 1, active: true, ready: false })]);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    const hint = element.querySelector('.for-you-needs-connection') as HTMLElement;

    expect(hint.textContent).toContain('For You needs an AI connection');
    expect(hint.querySelector('a')?.getAttribute('href')).toBe('/settings/ai');
    expect(element.querySelector('app-profile-section')).toBeNull();
    expect(element.querySelector('app-recommendation-settings-card')).toBeNull();
  });

  it('shows neither the hint nor the For You content before the connections have loaded', () => {
    const fixture = mount();
    loaded.set(false);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.for-you-needs-connection')).toBeNull();
    expect(element.querySelector('app-profile-section')).toBeNull();
    expect(element.querySelector('app-recommendation-settings-card')).toBeNull();
  });

  it('shows the load failure instead of a blank page', () => {
    const fixture = mount();
    loaded.set(true);
    failure.set({
      failure: { kind: 'provider', detail: 'The connections could not be read.', fieldErrors: [] },
      scope: { action: 'load' },
    });
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-error-banner')?.textContent).toContain(
      'The connections could not be read.',
    );
    expect(element.querySelector('.for-you-needs-connection')).toBeNull();
  });

  it('shows no banner for a failure scoped to another action', () => {
    const fixture = mount();
    failure.set({
      failure: { kind: 'provider', detail: 'Nope.', fieldErrors: [] },
      scope: { action: 'add' },
    });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-error-banner')).toBeNull();
  });

  it('walks through configuring the recommendations once a connection is ready', () => {
    const fixture = mount();
    expect(fixture.nativeElement.querySelector('.guide')).toBeNull();

    configs.set([config({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();

    const steps = fixture.nativeElement.querySelectorAll('.guide li');
    expect(steps).toHaveLength(5);
    expect(steps[1].textContent).toContain('on the AI page');
    expect(steps[0].textContent).toContain(
      'These are the settings above. They are shown because the active AI connection is ready and has a model chosen.',
    );
  });

  it('shows the recommendation settings card once the active config is ready, and not before', () => {
    const fixture = mount();
    configs.set([config({ id: 1, active: true, ready: false })]);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-recommendation-settings-card')).toBeNull();

    configs.set([config({ id: 1, active: true, ready: true, model: 'gpt-4o' })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-recommendation-settings-card')).not.toBeNull();
  });

  it('shows the profile group before the For You card', () => {
    const fixture = mount();
    configs.set([config({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();
    const html = (fixture.nativeElement as HTMLElement).innerHTML;
    const profileAt = html.indexOf('data-testid="profile-text"');

    expect(profileAt).toBeGreaterThan(-1);
    expect(profileAt).toBeLessThan(html.indexOf('app-recommendation-settings-card'));
  });

  it('renders the diagnostics group after the For You card', () => {
    const fixture = mount();
    configs.set([config({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    const card = element.querySelector('app-recommendation-settings-card') as HTMLElement;
    const history = element.querySelector('app-recommendation-run-history') as HTMLElement;

    expect(card.compareDocumentPosition(history) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });
});
