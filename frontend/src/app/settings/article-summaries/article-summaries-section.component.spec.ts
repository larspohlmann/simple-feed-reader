import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { aiConfig } from '../../../testing/ai-config-testing';
import { summariesState } from '../../../testing/summaries-settings';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { ScopedAiFailure } from '../ai/ai-failure';
import { AiConfig, AiSettingsService } from '../ai/ai-settings.service';
import { ArticleSummariesSectionComponent } from './article-summaries-section.component';

describe('ArticleSummariesSectionComponent', () => {
  let http: HttpTestingController;
  let configs: ReturnType<typeof signal<readonly AiConfig[]>>;
  let load: jest.Mock;
  let loaded: ReturnType<typeof signal<boolean>>;

  function mount(): ComponentFixture<ArticleSummariesSectionComponent> {
    configs = signal<readonly AiConfig[]>([]);
    load = jest.fn();
    loaded = signal(true);
    const stub = {
      configs,
      load,
      loaded,
      failure: signal<ScopedAiFailure | null>(null),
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
    }).overrideComponent(ArticleSummariesSectionComponent, {
      set: { providers: [{ provide: AiSettingsService, useValue: stub }] },
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ArticleSummariesSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  afterEach(() => http.verify());

  it('loads the connections on construction', () => {
    mount();
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('shows the hint and no summaries settings while no connection is ready, and fetches nothing', () => {
    const fixture = mount();
    configs.set([aiConfig({ id: 1, active: true, ready: false })]);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-summaries-section')).toBeNull();
    expect(element.querySelector('.needs-connection')?.textContent).toContain(
      'Article summaries need an AI connection with a chosen model.',
    );
    http.expectNone('/api/me/ai/summaries');
  });

  it('shows the summaries settings once the active connection is ready', () => {
    const fixture = mount();
    configs.set([aiConfig({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    http.expectOne('/api/me/ai/summaries').flush(summariesState());
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-summaries-section')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.needs-connection')).toBeNull();
  });
});
