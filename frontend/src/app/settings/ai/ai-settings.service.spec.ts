import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import {
  AiAvailabilityService,
  NO_RECOMMENDATION_CAPABILITIES,
  RecommendationCapabilities,
} from '../../core/ai-availability.service';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../../core/summary-availability.service';
import { API_BASE_URL } from '../../core/api';
import { AiConfigList, AiSettingsService } from './ai-settings.service';
import { aiConfig, offeredModel, usableAiConfig } from '../../../testing/ai-config-testing';

const base = 'https://api.test';

describe('AiSettingsService', () => {
  let service: AiSettingsService;
  let ctrl: HttpTestingController;
  let availability: AiAvailabilityService;
  let summaryAvailability: SummaryAvailabilityService;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: base },
        AiSettingsService,
      ],
    });
    service = TestBed.inject(AiSettingsService);
    ctrl = TestBed.inject(HttpTestingController);
    availability = TestBed.inject(AiAvailabilityService);
    summaryAvailability = TestBed.inject(SummaryAvailabilityService);
  });

  afterEach(() => {
    ctrl
      .match(`${base}/api/me/ai/summaries`)
      .forEach((request) => request.flush({ availability: NO_SUMMARY_AVAILABILITY }));
    ctrl.verify();
    jest.useRealTimers();
  });

  it('loads the list and follows the active configuration', () => {
    service.load();
    const request = ctrl.expectOne(`${base}/api/me/ai`);
    expect(request.request.method).toBe('GET');

    const list: AiConfigList = {
      configs: [
        aiConfig({ id: 1 }),
        aiConfig({ id: 2, active: true, ready: true, model: 'gpt-4o' }),
      ],
      activeId: 2,
      defaultMaxBatchSize: 140,
    };
    request.flush(list);

    expect(service.configs()).toEqual(list.configs);
    expect(service.defaultMaxBatchSize()).toBe(140);
    expect(availability.ready()).toBe(true);
    expect(availability.model()).toBe('gpt-4o');
  });

  it("hands the active configuration's capabilities to the availability, and none once it is gone", () => {
    const capabilities: RecommendationCapabilities = {
      ...NO_RECOMMENDATION_CAPABILITIES,
      tuningFields: ['batchSize'],
    };
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o', capabilities })],
      activeId: 1,
      defaultMaxBatchSize: 140,
    });
    expect(availability.capabilities()).toEqual(capabilities);

    service.remove(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1`).flush(null);
    expect(availability.capabilities()).toEqual(NO_RECOMMENDATION_CAPABILITIES);
  });

  it('reports no availability when nothing is active', () => {
    service.load();
    ctrl
      .expectOne(`${base}/api/me/ai`)
      .flush({ configs: [aiConfig()], activeId: null, defaultMaxBatchSize: 100 });

    expect(availability.ready()).toBe(false);
    expect(availability.model()).toBeNull();
  });

  it('adds a configuration, stores its models and opens the model picker for it', () => {
    service.add(DRAFT, jest.fn());
    const request = ctrl.expectOne(`${base}/api/me/ai/configs`);
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      name: 'My provider',
      baseUrl: 'https://api.example.test/v1',
      apiKey: 'sk-secret',
    });

    request.flush({
      ...aiConfig({ id: 7, name: 'My provider' }),
      models: [offeredModel('gpt-4o'), offeredModel('gpt-4o-mini')],
    });

    expect(service.configs()).toEqual([aiConfig({ id: 7, name: 'My provider' })]);
    expect(service.models()).toEqual([offeredModel('gpt-4o'), offeredModel('gpt-4o-mini')]);
    expect(service.picking()).toEqual({ purpose: 'choose', configId: 7 });
  });

  // A second, non-active configuration must not disturb the availability the
  // account already relies on for recommendations.
  it('does not change availability when a second, non-active config is added', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' })],
      activeId: 1,
    });

    service.add({ name: null, baseUrl: 'https://other.test/v1', apiKey: 'sk-other' }, jest.fn());
    ctrl
      .expectOne(`${base}/api/me/ai/configs`)
      .flush({ ...aiConfig({ id: 2 }), models: [offeredModel('claude')] });

    expect(availability.ready()).toBe(true);
    expect(availability.model()).toBe('gpt-4o');
  });

  it('loads models for a configuration and opens its picker', () => {
    service.loadModels(3);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/3/models`);
    expect(request.request.method).toBe('GET');

    request.flush({ models: [offeredModel('gpt-4o')] });

    expect(service.models()).toEqual([offeredModel('gpt-4o')]);
    expect(service.picking()).toEqual({ purpose: 'choose', configId: 3 });
  });

  it('drops a model list still on its way once another one is asked for', () => {
    service.loadModels(3);
    const slow = ctrl.expectOne(`${base}/api/me/ai/configs/3/models`);
    service.loadModels(4);

    expect(slow.cancelled).toBe(true);
    expect(service.busy()).toBe(true);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/4/models`)
      .flush({ models: [offeredModel('gpt-4o')] });
    expect(service.picking()).toEqual({ purpose: 'choose', configId: 4 });
    expect(service.busy()).toBe(false);
  });

  it('drops a model list still on its way once an added configuration brings its own', () => {
    service.add({ name: null, baseUrl: 'https://api.example.test/v1', apiKey: '' }, jest.fn());
    const add = ctrl.expectOne(`${base}/api/me/ai/configs`);
    service.loadModels(3);
    const slow = ctrl.expectOne(`${base}/api/me/ai/configs/3/models`);

    add.flush({ ...aiConfig({ id: 8 }), models: [offeredModel('gpt-4o')] });

    expect(slow.cancelled).toBe(true);
    expect(service.picking()).toEqual({ purpose: 'choose', configId: 8 });
    expect(service.busy()).toBe(false);
  });

  it('chooses a model and upserts the returned configuration', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 5 })], activeId: null });

    service.chooseModel(5, 'gpt-4o');
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/model`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ model: 'gpt-4o' });

    request.flush(aiConfig({ id: 5, model: 'gpt-4o', ready: true, active: true }));

    expect(service.configs()).toEqual([
      aiConfig({ id: 5, model: 'gpt-4o', ready: true, active: true }),
    ]);
    expect(availability.ready()).toBe(true);
    expect(availability.model()).toBe('gpt-4o');
  });

  it('renames a configuration in place', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 5 })], activeId: null });

    service.rename(5, 'New name');
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/name`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ name: 'New name' });

    request.flush(aiConfig({ id: 5, name: 'New name' }));

    expect(service.configs()).toEqual([aiConfig({ id: 5, name: 'New name' })]);
  });

  it('sets the reasoning preference in place', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 5 })], activeId: null });

    service.setReasoning(5, false);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/reasoning`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ suppressReasoning: false });
    request.flush(aiConfig({ id: 5, suppressReasoning: false }));

    expect(service.configs()[0].suppressReasoning).toBe(false);
  });

  it('sets the slow-model preference in place', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 5 })], activeId: null });

    service.setSlowModel(5, true);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/slow-model`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ slowModel: true });
    request.flush(aiConfig({ id: 5, slowModel: true }));

    expect(service.configs()[0].slowModel).toBe(true);
  });

  it('sets the batch cap in place', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 5 })], activeId: null });

    service.setMaxBatchSize(5, 30);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/max-batch-size`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ maxBatchSize: 30 });
    request.flush(aiConfig({ id: 5, maxBatchSize: 30 }));

    expect(service.configs()[0].maxBatchSize).toBe(30);
  });

  it('clears the batch cap by sending null', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [aiConfig({ id: 5, maxBatchSize: 30 })],
      activeId: null,
    });

    service.setMaxBatchSize(5, null);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/5/max-batch-size`);
    expect(request.request.body).toEqual({ maxBatchSize: null });
    request.flush(aiConfig({ id: 5, maxBatchSize: null }));

    expect(service.configs()[0].maxBatchSize).toBeNull();
  });

  it('posts batch concurrency and upserts the returned config', () => {
    service.setBatchConcurrency(7, 3);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/7/batch-concurrency`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ batchConcurrency: 3 });
    request.flush(aiConfig({ id: 7, batchConcurrency: 3 }));

    expect(service.configs().find((each) => each.id === 7)?.batchConcurrency).toBe(3);
  });

  it('marks the saved row on a successful concurrency save, then clears it after 2.5s', () => {
    jest.useFakeTimers();

    service.setBatchConcurrency(7, 3);
    expect(service.savedConcurrencyId()).toBeNull();

    ctrl
      .expectOne(`${base}/api/me/ai/configs/7/batch-concurrency`)
      .flush(aiConfig({ id: 7, batchConcurrency: 3 }));
    expect(service.savedConcurrencyId()).toBe(7);

    jest.advanceTimersByTime(2500);
    expect(service.savedConcurrencyId()).toBeNull();
  });

  it('cancels the previous row-save timer so it cannot clobber a later row', () => {
    jest.useFakeTimers();

    // Row 7 saves at t=0; its auto-clear is scheduled for t=2500.
    service.setBatchConcurrency(7, 3);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/7/batch-concurrency`)
      .flush(aiConfig({ id: 7, batchConcurrency: 3 }));
    expect(service.savedConcurrencyId()).toBe(7);

    // Row 8 saves at t=2000, well before row 7's timer would fire. Its own
    // auto-clear lands at t=4500.
    jest.advanceTimersByTime(2000);
    service.setBatchConcurrency(8, 2);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/8/batch-concurrency`)
      .flush(aiConfig({ id: 8, batchConcurrency: 2 }));
    expect(service.savedConcurrencyId()).toBe(8);

    // t=2500: row 7's original timer would fire here if it survived —
    // proving it was cancelled rather than merely superseded.
    jest.advanceTimersByTime(500);
    expect(service.savedConcurrencyId()).toBe(8);

    // t=4500: row 8's own timer fires.
    jest.advanceTimersByTime(2000);
    expect(service.savedConcurrencyId()).toBeNull();
  });

  it('does not mark a save as done when the request fails', () => {
    service.setBatchConcurrency(7, 3);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/7/batch-concurrency`)
      .flush({ title: 'Bad request' }, { status: 400, statusText: 'Bad Request' });

    expect(service.savedConcurrencyId()).toBeNull();
  });

  it('activates a configuration and clears the active flag on the others', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [
        aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' }),
        aiConfig({ id: 2, ready: true, model: 'claude' }),
      ],
      activeId: 1,
    });

    service.activate(2);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/2/active`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({});

    request.flush(aiConfig({ id: 2, active: true, ready: true, model: 'claude' }));

    expect(service.configs()).toEqual([
      aiConfig({ id: 1, active: false, ready: true, model: 'gpt-4o' }),
      aiConfig({ id: 2, active: true, ready: true, model: 'claude' }),
    ]);
    expect(availability.model()).toBe('claude');
  });

  it('drops a configuration and resets availability when the active one is removed', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' })],
      activeId: 1,
    });

    service.remove(1);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/1`);
    expect(request.request.method).toBe('DELETE');
    request.flush(null, { status: 204, statusText: 'No Content' });
    ctrl.expectOne(`${base}/api/me/ai/summaries`).flush({
      enabled: true,
      connectionId: null,
      connection: null,
      candidates: [],
      availability: { available: false, model: null },
    });

    expect(summaryAvailability.summaries()).toEqual({ available: false, model: null });
    expect(service.configs()).toEqual([]);
    expect(availability.ready()).toBe(false);
    expect(availability.model()).toBeNull();
  });

  it('keeps the summary availability it had when refreshing it fails', () => {
    jest.useFakeTimers();
    summaryAvailability.apply({ available: true, model: 'gpt-4o' });
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' })],
      activeId: 1,
    });

    service.remove(1);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/1`)
      .flush(null, { status: 204, statusText: 'No Content' });
    ctrl
      .expectOne(`${base}/api/me/ai/summaries`)
      .flush(null, { status: 503, statusText: 'Service Unavailable' });

    expect(() => jest.runOnlyPendingTimers()).not.toThrow();
    expect(summaryAvailability.summaries()).toEqual({ available: true, model: 'gpt-4o' });
  });

  it('drops a non-active configuration without disturbing availability', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({
      configs: [
        aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' }),
        aiConfig({ id: 2, ready: true, model: 'claude' }),
      ],
      activeId: 1,
    });

    service.remove(2);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/2`)
      .flush(null, { status: 204, statusText: 'No Content' });

    expect(service.configs()).toEqual([
      aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' }),
    ]);
    expect(availability.ready()).toBe(true);
  });

  it('maps a 429 to the rate-limited failure', () => {
    service.load();
    ctrl
      .expectOne(`${base}/api/me/ai`)
      .flush(
        { type: 'rate_limited', title: 'Too many requests', status: 429, detail: 'Wait.' },
        { status: 429, statusText: 'Too Many Requests' },
      );

    expect(service.failure()?.failure.kind).toBe('rateLimited');
    expect(service.busy()).toBe(false);
  });

  it('maps a 409 ai_configuration_limit to the limit failure', () => {
    service.add(
      { name: null, baseUrl: 'https://api.example.test/v1', apiKey: 'sk-secret' },
      jest.fn(),
    );
    ctrl.expectOne(`${base}/api/me/ai/configs`).flush(
      {
        type: 'ai_configuration_limit',
        title: 'Too many AI configurations',
        status: 409,
        detail: 'This account already holds the maximum number of AI configurations.',
      },
      { status: 409, statusText: 'Conflict' },
    );

    expect(service.failure()?.failure.kind).toBe('limit');
  });

  const DRAFT = {
    name: 'My provider',
    baseUrl: 'https://api.example.test/v1',
    apiKey: 'sk-secret',
  };

  const reject = (request: TestRequest, body: Record<string, unknown> | null, status = 422): void =>
    request.flush(body, { status, statusText: 'Unprocessable Content' });

  it('scopes a failed add to the add form', () => {
    const onAdded = jest.fn();
    service.add(DRAFT, onAdded);

    reject(ctrl.expectOne(`${base}/api/me/ai/configs`), {
      type: 'validation_error',
      title: 'Validation failed',
      status: 422,
      detail: 'One or more fields are invalid.',
      errors: { apiKey: ['This value is too short.'] },
    });

    expect(service.failure()?.scope).toEqual({ action: 'add' });
    expect(service.failure()?.failure.kind).toBe('validation');
    expect(onAdded).not.toHaveBeenCalled();
  });

  it('tells the caller the add landed, so the draft is cleared only then', () => {
    const onAdded = jest.fn();
    service.add(DRAFT, onAdded);

    ctrl
      .expectOne(`${base}/api/me/ai/configs`)
      .flush({ ...aiConfig({ id: 4 }), models: [offeredModel('gpt-4o')] });

    expect(onAdded).toHaveBeenCalledTimes(1);
    expect(service.failure()).toBeNull();
  });

  it('scopes a failed row write to that row', () => {
    service.load();
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig({ id: 9 })], activeId: null });

    service.loadModels(9);
    reject(ctrl.expectOne(`${base}/api/me/ai/configs/9/models`), {
      type: 'ai_provider_rejected',
      title: 'The AI provider could not be used',
      status: 422,
      detail: 'That address did not answer.',
    });

    expect(service.failure()?.scope).toEqual({ action: 'row', configId: 9 });
    expect(service.failure()?.failure.detail).toBe('That address did not answer.');
  });

  it('scopes a failed list load to the list', () => {
    service.load();
    reject(ctrl.expectOne(`${base}/api/me/ai`), null, 500);

    expect(service.failure()?.scope).toEqual({ action: 'load' });
  });

  it('clears the previous failure when the next write starts', () => {
    service.load();
    reject(ctrl.expectOne(`${base}/api/me/ai`), null, 500);
    expect(service.failure()).not.toBeNull();

    service.activate(3);
    expect(service.failure()).toBeNull();
    ctrl.expectOne(`${base}/api/me/ai/configs/3/active`).flush(aiConfig({ id: 3, active: true }));
  });

  const serverError = { status: 500, statusText: 'Server Error' };
  const unfinishedCopy = aiConfig({ id: 9, name: 'Copy' });

  const startAdding = (): void => {
    service.configs.set([usableAiConfig({ id: 1 })]);
    service.loadModelsToAdd(1);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/1/models`)
      .flush({ models: [offeredModel('acme/new')] });
  };

  it('adds a model with three calls in order', () => {
    const onAdded = jest.fn();
    startAdding();

    service.addModel({ sourceId: 1, spare: null }, 'acme/new', onAdded);
    const copy = ctrl.expectOne(`${base}/api/me/ai/configs/1/duplicate`);
    expect(copy.request.method).toBe('POST');
    expect(copy.request.body).toEqual({});
    copy.flush(unfinishedCopy);
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 })]);

    const rename = ctrl.expectOne(`${base}/api/me/ai/configs/9/name`);
    expect(rename.request.method).toBe('PUT');
    expect(rename.request.body).toEqual({ name: null });
    rename.flush(aiConfig({ id: 9 }));
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 })]);

    const choice = ctrl.expectOne(`${base}/api/me/ai/configs/9/model`);
    expect(choice.request.method).toBe('PUT');
    expect(choice.request.body).toEqual({ model: 'acme/new' });
    expect(service.busy()).toBe(true);
    const added = usableAiConfig({ id: 9, model: 'acme/new' });
    choice.flush(added);

    expect(onAdded.mock.calls).toEqual([[added]]);
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 }), added]);
    expect(service.picking()).toBeNull();
    expect(service.busy()).toBe(false);
  });

  it('writes nothing after a refused copy', () => {
    const onAdded = jest.fn();
    startAdding();

    service.addModel({ sourceId: 1, spare: null }, 'acme/new', onAdded);
    ctrl.expectOne(`${base}/api/me/ai/configs/1/duplicate`).flush(null, serverError);

    expect(service.configs()).toEqual([usableAiConfig({ id: 1 })]);
    expect(service.failure()?.scope).toEqual({ action: 'addModel', configId: 1 });
    expect(service.picking()).toEqual({ purpose: 'add', configId: 1 });
    expect(service.busy()).toBe(false);
    expect(onAdded).not.toHaveBeenCalled();
  });

  it('keeps the copy and the picker when its model is refused', () => {
    const onAdded = jest.fn();
    startAdding();

    service.addModel({ sourceId: 1, spare: null }, 'acme/new', onAdded);
    ctrl.expectOne(`${base}/api/me/ai/configs/1/duplicate`).flush(unfinishedCopy);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/name`).flush(aiConfig({ id: 9 }));
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 })]);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/model`).flush(null, serverError);

    expect(service.configs()).toEqual([usableAiConfig({ id: 1 }), aiConfig({ id: 9 })]);
    expect(service.failure()?.scope).toEqual({ action: 'addModel', configId: 1 });
    expect(service.picking()).toEqual({ purpose: 'add', configId: 1 });
    expect(service.busy()).toBe(false);
    expect(onAdded).not.toHaveBeenCalled();
  });

  it('stops after a refused name, keeping the copy and the picker', () => {
    startAdding();

    service.addModel({ sourceId: 1, spare: null }, 'acme/new', jest.fn());
    ctrl.expectOne(`${base}/api/me/ai/configs/1/duplicate`).flush(unfinishedCopy);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/name`).flush(null, serverError);

    ctrl.expectNone(`${base}/api/me/ai/configs/9/model`);
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 }), unfinishedCopy]);
    expect(service.failure()?.scope).toEqual({ action: 'addModel', configId: 1 });
    expect(service.picking()).toEqual({ purpose: 'add', configId: 1 });
  });

  it('fills a spare configuration instead of copying', () => {
    const onAdded = jest.fn();
    startAdding();
    service.configs.set([usableAiConfig({ id: 1 }), unfinishedCopy]);

    service.addModel({ sourceId: 1, spare: unfinishedCopy }, 'acme/new', onAdded);
    ctrl.expectNone(`${base}/api/me/ai/configs/1/duplicate`);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/name`).flush(aiConfig({ id: 9 }));
    const added = usableAiConfig({ id: 9, model: 'acme/new' });
    ctrl.expectOne(`${base}/api/me/ai/configs/9/model`).flush(added);

    expect(onAdded.mock.calls).toEqual([[added]]);
    expect(service.configs()).toEqual([usableAiConfig({ id: 1 }), added]);
    expect(service.picking()).toBeNull();
  });

  it('leaves the name of an unnamed spare alone', () => {
    startAdding();

    service.addModel({ sourceId: 1, spare: aiConfig({ id: 9 }) }, 'acme/new', jest.fn());

    ctrl.expectNone(`${base}/api/me/ai/configs/9/name`);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/model`).flush(usableAiConfig({ id: 9 }));
  });

  it('opens the picker while the list loads', () => {
    service.loadModels(3);
    ctrl.expectOne(`${base}/api/me/ai/configs/3/models`).flush({ models: [offeredModel('old')] });

    service.loadModelsToAdd(1);
    expect(service.picking()).toEqual({ purpose: 'add', configId: 1 });
    expect(service.isPicking('add', 1)).toBe(true);
    expect(service.isPicking('choose', 1)).toBe(false);
    expect(service.models()).toEqual([]);

    ctrl
      .expectOne(`${base}/api/me/ai/configs/1/models`)
      .flush({ models: [offeredModel('gpt-4o')] });
    expect(service.models()).toEqual([offeredModel('gpt-4o')]);
  });

  it('keeps the picker on a failed list, scoped by its purpose', () => {
    service.loadModelsToAdd(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1/models`).flush(null, serverError);

    expect(service.picking()).toEqual({ purpose: 'add', configId: 1 });
    expect(service.failure()?.scope).toEqual({ action: 'addModel', configId: 1 });

    service.loadModels(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1/models`).flush(null, serverError);

    expect(service.picking()).toEqual({ purpose: 'choose', configId: 1 });
    expect(service.failure()?.scope).toEqual({ action: 'row', configId: 1 });
  });

  it('forgets a cancelled list', () => {
    service.loadModels(1);
    const request = ctrl.expectOne(`${base}/api/me/ai/configs/1/models`);

    service.stopPicking();

    expect(request.cancelled).toBe(true);
    expect(service.busy()).toBe(false);
    expect(service.picking()).toBeNull();
    expect(service.models()).toEqual([]);
  });

  it('stays busy with another write when a finished list is put away', () => {
    service.loadModels(1);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/1/models`)
      .flush({ models: [offeredModel('gpt-4o')] });
    service.activate(2);

    service.stopPicking();

    expect(service.busy()).toBe(true);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(aiConfig({ id: 2, active: true }));
  });

  it('closes the picker once a model is chosen', () => {
    const onChosen = jest.fn();
    service.loadModels(5);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/5/models`)
      .flush({ models: [offeredModel('gpt-4o')] });

    service.chooseModel(5, 'gpt-4o', onChosen);
    ctrl.expectOne(`${base}/api/me/ai/configs/5/model`).flush(null, serverError);
    expect(service.picking()).toEqual({ purpose: 'choose', configId: 5 });
    expect(onChosen).not.toHaveBeenCalled();

    service.chooseModel(5, 'gpt-4o', onChosen);
    const chosen = usableAiConfig({ id: 5 });
    ctrl.expectOne(`${base}/api/me/ai/configs/5/model`).flush(chosen);

    expect(service.picking()).toBeNull();
    expect(onChosen.mock.calls).toEqual([[chosen]]);
  });

  it('marks the row it switches to', () => {
    service.activate(2);
    expect(service.switchingTo()).toBe(2);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(aiConfig({ id: 2, active: true }));
    expect(service.switchingTo()).toBeNull();

    service.activate(3);
    expect(service.switchingTo()).toBe(3);
    ctrl.expectOne(`${base}/api/me/ai/configs/3/active`).flush(null, serverError);
    expect(service.switchingTo()).toBeNull();
  });

  it('tells when the first list is here', () => {
    const seen: number[] = [];
    const onLoaded = jest.fn(() => seen.push(service.configs().length));

    service.load(onLoaded);
    ctrl.expectOne(`${base}/api/me/ai`).flush(null, serverError);
    expect(onLoaded).not.toHaveBeenCalled();

    service.load(onLoaded);
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [aiConfig()], activeId: null });
    expect(seen).toEqual([1]);
  });

  it("leaves another row's picker open when a model is chosen", () => {
    service.loadModels(1);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/1/models`)
      .flush({ models: [offeredModel('gpt-4o')] });
    service.chooseModel(1, 'gpt-4o');
    service.loadModels(2);

    ctrl.expectOne(`${base}/api/me/ai/configs/1/model`).flush(usableAiConfig({ id: 1 }));

    expect(service.picking()).toEqual({ purpose: 'choose', configId: 2 });
    ctrl.expectOne(`${base}/api/me/ai/configs/2/models`).flush({ models: [] });
  });

  it.each([
    ['succeeds', null],
    ['is refused late', serverError],
  ])("leaves another row's picker open when adding a model %s", (_outcome, refusal) => {
    startAdding();
    service.addModel({ sourceId: 1, spare: null }, 'acme/new', jest.fn());
    ctrl.expectOne(`${base}/api/me/ai/configs/1/duplicate`).flush(unfinishedCopy);
    ctrl.expectOne(`${base}/api/me/ai/configs/9/name`).flush(aiConfig({ id: 9 }));
    service.loadModels(2);

    const choice = ctrl.expectOne(`${base}/api/me/ai/configs/9/model`);
    if (refusal) choice.flush(null, refusal);
    else choice.flush(usableAiConfig({ id: 9 }));

    expect(service.picking()).toEqual({ purpose: 'choose', configId: 2 });
    ctrl.expectOne(`${base}/api/me/ai/configs/2/models`).flush({ models: [] });
  });

  it('stays busy until the write beside a cancelled list answers', () => {
    service.activate(2);
    service.loadModels(1);
    const list = ctrl.expectOne(`${base}/api/me/ai/configs/1/models`);

    service.stopPicking();

    expect(list.cancelled).toBe(true);
    expect(service.busy()).toBe(true);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(aiConfig({ id: 2, active: true }));
    expect(service.busy()).toBe(false);
  });

  it('is no longer busy by the time it tells the caller', () => {
    const seen: boolean[] = [];

    service.load(() => seen.push(service.busy()));
    ctrl.expectOne(`${base}/api/me/ai`).flush({ configs: [], activeId: null });

    expect(seen).toEqual([false]);
  });

  it.each([
    ['choose', (): void => service.loadModels(1)],
    ['add', (): void => service.loadModelsToAdd(1)],
  ])('forgets the failure of the %s picker it closes', (_purpose, open) => {
    open();
    ctrl.expectOne(`${base}/api/me/ai/configs/1/models`).flush(null, serverError);

    service.stopPicking();

    expect(service.failure()).toBeNull();
  });

  it('keeps an unrelated failure when the picker closes', () => {
    service.loadModels(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1/models`).flush({ models: [] });
    service.activate(2);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(null, serverError);

    service.stopPicking();

    expect(service.failure()?.scope).toEqual({ action: 'activate', configId: 2 });
  });

  it('keeps marking the latest switch when an earlier one answers', () => {
    service.activate(2);
    service.activate(3);

    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(aiConfig({ id: 2, active: true }));

    expect(service.switchingTo()).toBe(3);
    ctrl.expectOne(`${base}/api/me/ai/configs/3/active`).flush(aiConfig({ id: 3, active: true }));
    expect(service.switchingTo()).toBeNull();
  });

  it('loads the models only while their own request runs', () => {
    const models = `${base}/api/me/ai/configs/1/models`;
    expect(service.loadingModels()).toBe(false);

    service.loadModels(1);
    expect(service.loadingModels()).toBe(true);
    ctrl.expectOne(models).flush(null, serverError);
    expect(service.loadingModels()).toBe(false);

    service.activate(2);
    expect(service.loadingModels()).toBe(false);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/active`).flush(aiConfig({ id: 2, active: true }));

    service.loadModels(1);
    ctrl.expectOne(models).flush({ models: [offeredModel('gpt-4o')] });
    expect(service.loadingModels()).toBe(false);

    service.loadModels(1);
    ctrl.expectOne(models);
    service.stopPicking();
    expect(service.loadingModels()).toBe(false);
  });

  it('keeps loading when a newer list replaces an older one', () => {
    service.loadModels(1);
    const older = ctrl.expectOne(`${base}/api/me/ai/configs/1/models`);

    service.loadModelsToAdd(2);

    expect(older.cancelled).toBe(true);
    expect(service.loadingModels()).toBe(true);
    ctrl.expectOne(`${base}/api/me/ai/configs/2/models`).flush({ models: [] });
    expect(service.loadingModels()).toBe(false);
  });

  it.each([
    ['choose', (): void => service.loadModels(1)],
    ['add', (): void => service.loadModelsToAdd(1)],
  ])('closes the %s picker of a row it deletes', (_purpose, open) => {
    service.configs.set([usableAiConfig({ id: 1 }), usableAiConfig({ id: 2 })]);
    open();
    ctrl
      .expectOne(`${base}/api/me/ai/configs/1/models`)
      .flush({ models: [offeredModel('gpt-4o')] });

    service.remove(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1`).flush(null);

    expect(service.picking()).toBeNull();
    expect(service.models()).toEqual([]);
  });

  it('keeps the picker of another row when it deletes one', () => {
    service.configs.set([usableAiConfig({ id: 1 }), usableAiConfig({ id: 2 })]);
    service.loadModels(2);
    ctrl
      .expectOne(`${base}/api/me/ai/configs/2/models`)
      .flush({ models: [offeredModel('gpt-4o')] });

    service.remove(1);
    ctrl.expectOne(`${base}/api/me/ai/configs/1`).flush(null);

    expect(service.picking()).toEqual({ purpose: 'choose', configId: 2 });
    expect(service.models()).toEqual([offeredModel('gpt-4o')]);
  });
});
