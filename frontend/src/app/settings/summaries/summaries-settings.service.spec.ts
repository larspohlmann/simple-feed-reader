import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { summariesState } from '../../../testing/summaries-settings';
import { SummariesSettingsService } from './summaries-settings.service';

const ENDPOINT = '/api/me/ai/summaries';

describe('SummariesSettingsService', () => {
  let service: SummariesSettingsService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        SummariesSettingsService,
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    service = TestBed.inject(SummariesSettingsService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('loads the state from /api/me/ai/summaries', () => {
    service.load();
    http.expectOne(ENDPOINT).flush(summariesState({ enabled: true }));

    expect(service.state()?.enabled).toBe(true);
  });

  it('saves a change over the last-saved state', () => {
    service.load();
    http.expectOne(ENDPOINT).flush(summariesState({ connectionId: 7 }));

    service.saveInstant({ enabled: false });

    const request = http.expectOne((each) => each.method === 'PUT' && each.url === ENDPOINT);
    expect(request.request.body).toEqual({ connectionId: 7, enabled: false });
    request.flush(summariesState({ connectionId: 7, enabled: false }));
    expect(service.state()?.enabled).toBe(false);
  });
});
