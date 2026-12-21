import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { recommendationState } from '../../../testing/recommendation-settings';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { RecommendationDebugToggleComponent } from './recommendation-debug-toggle.component';

const ENDPOINT = '/api/me/ai/recommendations';
const STATE = recommendationState({ autoGenerateIntervalHours: 6, showScoreAndReasons: true });

describe('RecommendationDebugToggleComponent', () => {
  let http: HttpTestingController;
  const toastStub = { show: jest.fn() };

  function mount(): ComponentFixture<RecommendationDebugToggleComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: ToastService, useValue: toastStub },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(RecommendationDebugToggleComponent);
    fixture.detectChanges();
    return fixture;
  }

  const switchOf = (fixture: ComponentFixture<RecommendationDebugToggleComponent>) =>
    fixture.nativeElement.querySelector('#rec-debug-toggle') as HTMLInputElement | null;

  const banner = (fixture: ComponentFixture<RecommendationDebugToggleComponent>) =>
    fixture.nativeElement.querySelector('app-error-banner') as HTMLElement | null;

  function click(fixture: ComponentFixture<RecommendationDebugToggleComponent>): void {
    const toggle = switchOf(fixture)!;
    toggle.checked = !toggle.checked;
    toggle.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  }

  beforeEach(() => toastStub.show.mockReset());
  afterEach(() => http.verify());

  it('loads once and shows no switch until the state is there', () => {
    const fixture = mount();

    expect(switchOf(fixture)).toBeNull();
    http.expectOne(ENDPOINT).flush({ ...STATE, debugEnabled: true });
    fixture.detectChanges();

    expect(switchOf(fixture)!.checked).toBe(true);
  });

  it('sends one PUT with the loaded writable fields and debugEnabled on', () => {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush(STATE);
    fixture.detectChanges();

    click(fixture);

    const request = http.expectOne(ENDPOINT);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({
      guidancePrompt: null,
      favoritesCap: 50,
      candidatePoolSize: 400,
      picksLimit: 20,
      batchSize: 'medium',
      contextWindow: null,
      debugEnabled: true,
      autoGenerateIntervalHours: 6,
      lookbackDays: 2,
      showScoreAndReasons: true,
    });
    request.flush({ ...STATE, debugEnabled: true });
    fixture.detectChanges();

    expect(switchOf(fixture)!.checked).toBe(true);
    expect(toastStub.show).toHaveBeenCalledWith(
      expect.objectContaining({ durationMs: CONFIRMATION_DURATION_MS }),
    );
  });

  it('does not start a second write while one is in flight', () => {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush(STATE);
    fixture.detectChanges();

    click(fixture);

    expect(switchOf(fixture)!.disabled).toBe(true);
    const request = http.expectOne(ENDPOINT);
    http.expectNone(ENDPOINT);
    request.flush({ ...STATE, debugEnabled: true });
  });

  it('shows the failure and turns the switch off again after a failed save', () => {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush(STATE);
    fixture.detectChanges();

    click(fixture);
    expect(switchOf(fixture)!.checked).toBe(true);
    http
      .expectOne(ENDPOINT)
      .flush(
        { type: 'about:blank', title: 'Nope', detail: 'The server said no.' },
        { status: 500, statusText: 'x' },
      );
    fixture.detectChanges();

    expect(banner(fixture)!.textContent).toContain('The server said no.');
    expect(switchOf(fixture)!.checked).toBe(false);
    expect(switchOf(fixture)!.disabled).toBe(false);
    expect(toastStub.show).not.toHaveBeenCalled();
  });

  it('shows the failure and no switch when the load fails', () => {
    const fixture = mount();
    http
      .expectOne(ENDPOINT)
      .flush(
        { type: 'about:blank', title: 'Nope', detail: 'Could not load.' },
        { status: 500, statusText: 'x' },
      );
    fixture.detectChanges();

    expect(banner(fixture)!.textContent).toContain('Could not load.');
    expect(switchOf(fixture)).toBeNull();
  });
});
