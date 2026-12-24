import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { RuleDraft, RulesApi } from './rules-api';

describe('RulesApi', () => {
  let api: RulesApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    api = TestBed.inject(RulesApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('lists the rules', () => {
    api.list().subscribe();
    const request = http.expectOne('/api/me/rules');
    expect(request.request.method).toBe('GET');
    request.flush({ rules: [] });
  });

  it('posts the condition, the feeds and the action of a new rule', () => {
    const draft: RuleDraft = {
      kind: 'words',
      term: '(g+)',
      allFeeds: false,
      subscriptionIds: [4],
      action: { type: 'label', labelId: 2 },
    };
    api.add(draft).subscribe();
    const request = http.expectOne('/api/me/rules');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual(draft);
    request.flush({ rule: {} });
  });

  it('puts the whole rule when it changes', () => {
    const draft: RuleDraft = {
      kind: 'title',
      term: 'Weekly roundup',
      allFeeds: true,
      subscriptionIds: [],
      action: { type: 'mute' },
    };
    api.change(7, draft).subscribe();
    const request = http.expectOne('/api/me/rules/7');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual(draft);
    request.flush({ rule: {} });
  });

  it('deletes one rule by id', () => {
    api.remove(7).subscribe();
    const request = http.expectOne('/api/me/rules/7');
    expect(request.request.method).toBe('DELETE');
    request.flush(null);
  });
});
