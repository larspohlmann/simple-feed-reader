import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from './api';
import { CurrentUser } from './auth/auth.service';
import { TokenStore } from './auth/token.store';
import { SummaryAvailabilityService } from './summary-availability.service';

describe('SummaryAvailabilityService', () => {
  let ctrl: HttpTestingController;
  let availability: SummaryAvailabilityService;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    ctrl = TestBed.inject(HttpTestingController);
    availability = TestBed.inject(SummaryAvailabilityService);
  });

  afterEach(() => ctrl.verify());

  it('offers no summaries until the account says it can', () => {
    expect(availability.summaries()).toEqual({ available: false, model: null });
  });

  it('adopts what the account says', () => {
    availability.adopt({
      ai: { summaries: { available: true, model: 'qwen3-14b' } },
    } as CurrentUser);

    expect(availability.summaries()).toEqual({ available: true, model: 'qwen3-14b' });
  });

  it('takes what the summaries setting answers now', () => {
    availability.apply({ available: true, model: 'gpt-4o' });
    availability.refresh();
    ctrl.expectOne('https://api.test/api/me/ai/summaries').flush({
      enabled: false,
      connectionId: null,
      connection: null,
      candidates: [],
      availability: { available: false, model: null },
    });

    expect(availability.summaries()).toEqual({ available: false, model: null });
  });

  it('keeps what it had when the setting cannot be read', () => {
    jest.useFakeTimers();
    availability.apply({ available: true, model: 'gpt-4o' });
    availability.refresh();
    ctrl
      .expectOne('https://api.test/api/me/ai/summaries')
      .flush(null, { status: 503, statusText: 'Service Unavailable' });

    expect(() => jest.runOnlyPendingTimers()).not.toThrow();
    expect(availability.summaries()).toEqual({ available: true, model: 'gpt-4o' });
    jest.useRealTimers();
  });

  it('drops what it had with the signed-out account', () => {
    const tokens = TestBed.inject(TokenStore);
    tokens.set('user-a.jwt');
    TestBed.tick();
    availability.apply({ available: true, model: 'gpt-4o' });

    tokens.clear();
    TestBed.tick();

    expect(availability.summaries()).toEqual({ available: false, model: null });
  });
});
