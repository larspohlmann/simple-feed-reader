import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { AiAvailabilityService } from './ai-availability.service';
import { API_BASE_URL } from './api';
import { SummaryAvailabilityService, summaryAvailability } from './summary-availability.service';

describe('SummaryAvailabilityService', () => {
  let ctrl: HttpTestingController;
  let availability: AiAvailabilityService;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    ctrl = TestBed.inject(HttpTestingController);
    availability = TestBed.inject(AiAvailabilityService);
    availability.applySummaries({ available: true, model: 'gpt-4o' });
  });

  afterEach(() => ctrl.verify());

  it('takes what the summaries setting says now', () => {
    TestBed.inject(SummaryAvailabilityService).refresh();
    ctrl
      .expectOne('https://api.test/api/me/ai/summaries')
      .flush({ enabled: false, connectionId: null, connection: null, candidates: [] });

    expect(availability.summaries()).toEqual({ available: false, model: null });
  });

  it('keeps what it had when the setting cannot be read', () => {
    jest.useFakeTimers();
    TestBed.inject(SummaryAvailabilityService).refresh();
    ctrl
      .expectOne('https://api.test/api/me/ai/summaries')
      .flush(null, { status: 503, statusText: 'Service Unavailable' });

    expect(() => jest.runOnlyPendingTimers()).not.toThrow();
    expect(availability.summaries()).toEqual({ available: true, model: 'gpt-4o' });
    jest.useRealTimers();
  });

  it('offers summaries only while they are on and a connection can write them', () => {
    const connection = { model: 'Mistral Small' };

    expect(summaryAvailability({ enabled: true, connection })).toEqual({
      available: true,
      model: 'Mistral Small',
    });
    expect(summaryAvailability({ enabled: false, connection })).toEqual({
      available: false,
      model: null,
    });
    expect(summaryAvailability({ enabled: true, connection: null })).toEqual({
      available: false,
      model: null,
    });
  });
});
