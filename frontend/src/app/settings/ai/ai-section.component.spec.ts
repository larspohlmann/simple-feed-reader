import { Dialog } from '@angular/cdk/dialog';
import { Signal, WritableSignal, computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TranslocoService } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { of } from 'rxjs';
import { stubScrollIntoView } from '../../../testing/article-islands-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import {
  EVERY_RECOMMENDATION_CAPABILITY,
  SCORING_RECOMMENDATION_CAPABILITIES,
} from '../../../testing/recommendation-capabilities';
import { NO_RECOMMENDATION_CAPABILITIES } from '../../core/ai-availability.service';
import { API_BASE_URL } from '../../core/api';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { recommendationState } from '../../../testing/recommendation-settings';
import { AiFailure, ScopedAiFailure } from './ai-failure';
import { AiSectionComponent } from './ai-section.component';
import { AiConfig, AiModel, AiSettingsService, ModelPicking } from './ai-settings.service';
import { aiConfig, usableAiConfig } from '../../../testing/ai-config-testing';

interface AiSettingsStub {
  configs: WritableSignal<readonly AiConfig[]>;
  activeId: WritableSignal<number | null>;
  activeConfig: Signal<AiConfig | undefined>;
  activeReady: Signal<boolean>;
  models: WritableSignal<readonly AiModel[]>;
  defaultMaxBatchSize: WritableSignal<number | null>;
  picking: WritableSignal<ModelPicking | null>;
  busy: WritableSignal<boolean>;
  failure: WritableSignal<ScopedAiFailure | null>;
  savedConcurrencyId: WritableSignal<number | null>;
  load: jest.Mock;
  add: jest.Mock;
  loadModels: jest.Mock;
  chooseModel: jest.Mock;
  duplicate: jest.Mock;
  rename: jest.Mock;
  setReasoning: jest.Mock;
  setSlowModel: jest.Mock;
  setMaxBatchSize: jest.Mock;
  setBatchConcurrency: jest.Mock;
  activate: jest.Mock;
  remove: jest.Mock;
}

const offered = (id: string, over: Partial<AiModel> = {}): AiModel => ({
  id,
  kind: 'llm',
  family: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
  ...over,
});

const decisionModel = (id: string): AiModel =>
  offered(id, {
    kind: 'scoring',
    family: 'decision',
    capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
  });

const rerankerModel = (id: string): AiModel =>
  offered(id, {
    kind: 'scoring',
    family: 'reranker',
    capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
  });

function createStub(): AiSettingsStub {
  const configs = signal<readonly AiConfig[]>([]);
  const activeConfig = computed(() => configs().find((each) => each.active));
  return {
    configs,
    activeId: signal<number | null>(null),
    activeConfig,
    activeReady: computed(() => activeConfig()?.ready ?? false),
    models: signal<readonly AiModel[]>([]),
    defaultMaxBatchSize: signal<number | null>(null),
    picking: signal<ModelPicking | null>(null),
    busy: signal(false),
    failure: signal<ScopedAiFailure | null>(null),
    savedConcurrencyId: signal<number | null>(null),
    load: jest.fn(),
    add: jest.fn(),
    loadModels: jest.fn(),
    chooseModel: jest.fn(),
    duplicate: jest.fn(),
    rename: jest.fn(),
    setReasoning: jest.fn(),
    setSlowModel: jest.fn(),
    setMaxBatchSize: jest.fn(),
    setBatchConcurrency: jest.fn(),
    activate: jest.fn(),
    remove: jest.fn(),
  };
}

describe('AiSectionComponent', () => {
  let ai: AiSettingsStub;
  let http: HttpTestingController;
  const dialogStub = { open: jest.fn() };

  function mount(): ComponentFixture<AiSectionComponent> {
    ai = createStub();
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: Dialog, useValue: dialogStub },
      ],
    }).overrideComponent(AiSectionComponent, {
      set: { providers: [{ provide: AiSettingsService, useValue: ai }] },
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(AiSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  const row = (fixture: ComponentFixture<AiSectionComponent>, index: number): HTMLElement =>
    (fixture.nativeElement as HTMLElement).querySelectorAll('.config-row')[index] as HTMLElement;

  const addDetails = (fixture: ComponentFixture<AiSectionComponent>): HTMLDetailsElement =>
    Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('details')).find((details) =>
      details.querySelector('.add-config'),
    ) as HTMLDetailsElement;

  const expandRow = (fixture: ComponentFixture<AiSectionComponent>, index: number): void => {
    (row(fixture, index).querySelector('summary') as HTMLElement).click();
    fixture.detectChanges();
  };

  /** Opens the row's picker on these models; the row's own model decides the kind it opens on. */
  const openPicker = (
    fixture: ComponentFixture<AiSectionComponent>,
    rowConfig: AiConfig,
    models: readonly AiModel[],
  ): HTMLElement => {
    ai.configs.set([rowConfig]);
    ai.picking.set({ purpose: 'choose', configId: rowConfig.id });
    ai.models.set(models);
    fixture.detectChanges();
    expandRow(fixture, 0);
    return row(fixture, 0).querySelector('.model-picker') as HTMLElement;
  };

  const kindButtons = (picker: HTMLElement): HTMLButtonElement[] =>
    Array.from(picker.querySelectorAll('.model-kind button'));

  /** Opens the picker's dropdown, reads each option's label and hint as rendered, and closes it. */
  const renderedOptions = (
    fixture: ComponentFixture<AiSectionComponent>,
    picker: HTMLElement,
  ): { label: string; hint: string | undefined }[] => {
    const trigger = picker.querySelector('app-searchable-select .trigger') as HTMLButtonElement;
    trigger.click();
    fixture.detectChanges();
    const options = Array.from(picker.querySelectorAll('[role="option"]')).map((option) => {
      const hint = option.querySelector('.option-hint')?.textContent?.trim();
      const label = option.textContent?.replace(hint ?? '', '').trim() ?? '';
      return { label, hint };
    });
    trigger.click();
    fixture.detectChanges();
    return options;
  };

  const optionLabels = (
    fixture: ComponentFixture<AiSectionComponent>,
    picker: HTMLElement,
  ): string[] => renderedOptions(fixture, picker).map((option) => option.label);

  const banners = (host: HTMLElement): string[] =>
    Array.from(host.querySelectorAll('app-error-banner')).map((banner) =>
      (banner.textContent ?? '').trim(),
    );

  // The manager is now Grouped regions, not three app-settings-cards (#541):
  // the add-failure banner scopes to `.add-group`; list/load-failure banners
  // scope to `.conn-list`.
  const addCard = (fixture: ComponentFixture<AiSectionComponent>): HTMLElement =>
    (fixture.nativeElement as HTMLElement).querySelector('.add-group') as HTMLElement;

  const listCard = (fixture: ComponentFixture<AiSectionComponent>): HTMLElement =>
    (fixture.nativeElement as HTMLElement).querySelector('.conn-list') as HTMLElement;

  const scoped = (failure: AiFailure, scope: ScopedAiFailure['scope']): ScopedAiFailure => ({
    failure,
    scope,
  });

  const flushReady = (): void => {
    http.expectOne('/api/me/ai/recommendations').flush(recommendationState());
    http
      .expectOne('/api/recommendations/runs/debug-log')
      .flush({ run: null, runs: [], entries: [] });
    http
      .expectOne((request) => request.url === '/api/recommendations/runs/history')
      .flush({ totalCostNanoCredits: null, months: [], latest: null });
  };

  const CONFIG = usableAiConfig({ id: 7 });

  const mountWithConfigs = (configs: readonly AiConfig[]): ComponentFixture<AiSectionComponent> => {
    const fixture = mount();
    ai.configs.set(configs);
    fixture.detectChanges();
    if (configs.length) expandRow(fixture, 0);
    return fixture;
  };

  beforeEach(() => dialogStub.open.mockReset());
  afterEach(() => {
    localStorage.clear();
    http.verify();
  });

  it('loads the configurations on construction', () => {
    mount();
    expect(ai.load).toHaveBeenCalled();
  });

  it('renders a row per config with its label, hint and model', () => {
    const fixture = mount();
    ai.configs.set([
      aiConfig({ id: 1, name: 'My provider', model: 'gpt-4o', apiKeyHint: '9999' }),
      aiConfig({ id: 2, model: 'claude' }),
    ]);
    fixture.detectChanges();

    const rows = fixture.nativeElement.querySelectorAll('.config-row');
    expect(rows.length).toBe(2);
    expect(row(fixture, 0).textContent).toContain('My provider');
    expect(row(fixture, 0).textContent).toContain('9999');
    expect(row(fixture, 0).textContent).toContain('gpt-4o');
  });

  it('derives a host · model label when the config has no name', () => {
    const fixture = mount();
    ai.configs.set([
      aiConfig({ id: 1, name: null, baseUrl: 'https://api.example.test/v1', model: 'gpt-4o' }),
    ]);
    fixture.detectChanges();

    expect(row(fixture, 0).querySelector('.label')?.textContent).toContain(
      'api.example.test · gpt-4o',
    );
  });

  it('shows the active badge only on the active row', () => {
    const fixture = mount();
    ai.configs.set([
      usableAiConfig({ id: 1, active: true, ready: false }),
      usableAiConfig({ id: 2 }),
    ]);
    ai.activeId.set(1);
    fixture.detectChanges();

    expect(row(fixture, 0).querySelector('.badge')).not.toBeNull();
    expect(row(fixture, 1).querySelector('.badge')).toBeNull();
  });

  it('offers no model select before "change model" is clicked', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-searchable-select')).toBeNull();
  });

  it('adds a configuration and clears the draft once the add lands', () => {
    const fixture = mount();
    (addDetails(fixture).querySelector('summary') as HTMLElement).click();
    fixture.detectChanges();

    fixture.componentInstance.newName.set('My provider');
    fixture.componentInstance.newBaseUrl.set('https://api.example.test/v1');
    fixture.componentInstance.newApiKey.set('sk-secret');

    fixture.componentInstance.add();

    expect(ai.add).toHaveBeenCalledWith(
      { name: 'My provider', baseUrl: 'https://api.example.test/v1', apiKey: 'sk-secret' },
      expect.any(Function),
    );
    expect(fixture.componentInstance.newApiKey()).toBe('sk-secret');

    (ai.add.mock.calls[0][1] as (id: number) => void)(1);

    expect(fixture.componentInstance.newName()).toBe('');
    expect(fixture.componentInstance.newBaseUrl()).toBe('');
    expect(fixture.componentInstance.newApiKey()).toBe('');
  });

  it('keeps every typed value when the add is rejected', () => {
    const fixture = mount();
    (addDetails(fixture).querySelector('summary') as HTMLElement).click();
    fixture.detectChanges();

    fixture.componentInstance.newName.set('My provider');
    fixture.componentInstance.newBaseUrl.set('https://api.example.test/v1');
    fixture.componentInstance.newApiKey.set('sk-short');

    fixture.componentInstance.add();
    ai.failure.set(
      scoped({ kind: 'validation', detail: 'Invalid.', fieldErrors: [] }, { action: 'add' }),
    );
    fixture.detectChanges();

    expect(fixture.componentInstance.newName()).toBe('My provider');
    expect(fixture.componentInstance.newBaseUrl()).toBe('https://api.example.test/v1');
    expect(fixture.componentInstance.newApiKey()).toBe('sk-short');
  });

  it('sends no name when the optional field is left blank', () => {
    const fixture = mount();
    (addDetails(fixture).querySelector('summary') as HTMLElement).click();
    fixture.detectChanges();

    fixture.componentInstance.newBaseUrl.set('https://api.example.test/v1');
    fixture.componentInstance.newApiKey.set('sk-secret');

    fixture.componentInstance.add();

    expect(ai.add).toHaveBeenCalledWith(
      { name: null, baseUrl: 'https://api.example.test/v1', apiKey: 'sk-secret' },
      expect.any(Function),
    );
  });

  it('allows adding with an endpoint and no key, since a local server needs none', () => {
    const fixture = mount();
    (addDetails(fixture).querySelector('summary') as HTMLElement).click();
    fixture.detectChanges();

    expect(fixture.componentInstance.canAdd()).toBe(false);

    fixture.componentInstance.newBaseUrl.set('https://api.example.test/v1');
    fixture.detectChanges();

    expect(fixture.componentInstance.canAdd()).toBe(true);
  });

  it('renders the noStoredKey sentence for an empty hint, and the storedKey sentence otherwise', () => {
    const fixture = mount();
    ai.configs.set([
      usableAiConfig({ id: 1, apiKeyHint: '' }),
      usableAiConfig({ id: 2, apiKeyHint: '1234' }),
    ]);
    fixture.detectChanges();
    expandRow(fixture, 0);
    expandRow(fixture, 1);

    expect(row(fixture, 0).querySelector('.hint')?.textContent).toContain(
      'No key is stored — this endpoint is used without one.',
    );
    expect(row(fixture, 1).querySelector('.hint')?.textContent).toContain(
      'A key ending in 1234 is stored.',
    );
  });

  it('changes a model: "change model" calls loadModels, then the picker saves via chooseModel', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.change-model') as HTMLButtonElement).click();
    expect(ai.loadModels).toHaveBeenCalledWith(1);

    ai.picking.set({ purpose: 'choose', configId: 1 });
    ai.models.set([offered('gpt-4o'), offered('gpt-4o-mini')]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-searchable-select')).not.toBeNull();

    fixture.componentInstance.chosenModel.set('gpt-4o');
    fixture.detectChanges();
    (row(fixture, 0).querySelector('.save-model') as HTMLButtonElement).click();

    expect(ai.chooseModel).toHaveBeenCalledWith(1, 'gpt-4o');
  });

  it('marks a scoring model that would borrow its profile and write no reasons, and leaves an LLM bare', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('jev-latest'),
    ]);
    const hints = (): (string | undefined)[] =>
      renderedOptions(fixture, picker).map((option) => option.hint);

    expect(hints()).toEqual([undefined]);

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(hints()).toEqual([
      'scores articles, writes no reasons · takes its profile from Settings → For You',
    ]);
  });

  it("shows the family beside a scoring model's id, and keeps it and the hint once chosen", () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1, model: 'jev-latest', kind: 'scoring' }), [
      offered('gpt-4o'),
      decisionModel('jev-latest'),
    ]);

    (picker.querySelector('app-searchable-select .trigger') as HTMLButtonElement).click();
    fixture.detectChanges();
    (picker.querySelectorAll('[role="option"]')[0] as HTMLElement).click();
    fixture.detectChanges();

    expect(picker.querySelector('app-searchable-select .current')?.textContent?.trim()).toBe(
      'jev-latest · Decision model',
    );
    expect(picker.querySelector('app-field .hint')?.textContent?.trim()).toBe(
      'scores articles, writes no reasons · takes its profile from Settings → For You',
    );

    kindButtons(picker)[0].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('gpt-4o');
    fixture.detectChanges();
    expect(picker.querySelector('app-searchable-select .current')?.textContent?.trim()).toBe(
      'gpt-4o',
    );
    expect(picker.querySelector('app-field .hint')).toBeNull();
  });

  it("opens on the kind of the row's model and lists only that kind", () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1, model: 'jev-latest', kind: 'scoring' }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(kindButtons(picker).map((button) => button.textContent?.trim())).toEqual([
      'LLM',
      'Scoring model',
    ]);
    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(optionLabels(fixture, picker)).toEqual(['~typesafe/jev-latest · Decision model']);
  });

  it('lists the other kind once it is picked, and drops the model picked under the first', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
    fixture.componentInstance.chosenModel.set('gpt-4o');

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(optionLabels(fixture, picker)).toEqual(['~typesafe/jev-latest · Decision model']);
    expect(fixture.componentInstance.chosenModel()).toBeNull();
  });

  it('disables a kind the provider offers none of, says so, and opens on the kind it offers', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(kindButtons(picker).map((button) => button.disabled)).toEqual([true, false]);
    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(picker.querySelector('.model-kind')?.textContent).toContain(
      'This provider offers no LLMs.',
    );
  });

  it('says so when the provider offers no scoring models, and ties the reason to the kind control', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [offered('gpt-4o')]);
    const reason = picker.querySelector('.model-kind .hint') as HTMLElement;

    expect(kindButtons(picker).map((button) => button.disabled)).toEqual([false, true]);
    expect(reason.textContent?.trim()).toBe('This provider offers no scoring models.');
    expect(
      picker.querySelector('.model-kind [role="group"]')?.getAttribute('aria-describedby'),
    ).toBe(reason.id);
  });

  it('describes no reason on the kind control while the provider offers both kinds', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(
      picker.querySelector('.model-kind [role="group"]')?.hasAttribute('aria-describedby'),
    ).toBe(false);
  });

  it("opens another row's picker on that row's kind, whatever the last row showed", () => {
    const fixture = mount();
    const scoringRow = aiConfig({ id: 1, model: 'jev-latest', kind: 'scoring' });
    openPicker(fixture, scoringRow, [offered('gpt-4o'), decisionModel('~typesafe/jev-latest')]);
    expect(fixture.componentInstance.modelKind()).toBe('scoring');

    ai.configs.set([scoringRow, aiConfig({ id: 2, model: 'gpt-4o' })]);
    ai.models.set([offered('gpt-4o'), decisionModel('~typesafe/jev-latest')]);
    ai.picking.set({ purpose: 'choose', configId: 2 });
    fixture.detectChanges();
    expandRow(fixture, 1);
    const picker = row(fixture, 1).querySelector('.model-picker') as HTMLElement;

    expect(fixture.componentInstance.modelKind()).toBe('llm');
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
  });

  it("reopens a row's picker on its saved kind after the reader switched kinds", () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();

    ai.models.set([offered('gpt-4o'), decisionModel('~typesafe/jev-latest')]);
    fixture.detectChanges();

    expect(fixture.componentInstance.modelKind()).toBe('llm');
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
  });

  it("explains a scoring model's score only while scoring models are listed", () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    expect(picker.querySelector('.scoring-hint')).toBeNull();

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A decision model's score is the probability that you want to read the article.",
    );
  });

  it('explains a reranker only where the provider lists one', () => {
    const fixture = mount();
    const picker = openPicker(
      fixture,
      aiConfig({ id: 1, model: 'cohere/rerank-4-fast', kind: 'scoring' }),
      [rerankerModel('cohere/rerank-4-fast')],
    );

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A reranker's score only ranks the articles of one run against each other.",
    );
  });

  it('explains both families, decision model first, where the provider lists both', () => {
    const fixture = mount();
    const picker = openPicker(
      fixture,
      aiConfig({ id: 1, model: 'cohere/rerank-4-fast', kind: 'scoring' }),
      [rerankerModel('cohere/rerank-4-fast'), decisionModel('~typesafe/jev-latest')],
    );

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A decision model's score is the probability that you want to read the article. " +
        "A reranker's score only ranks the articles of one run against each other.",
    );
  });

  it('explains each family again in the language the reader switches to', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('cohere/rerank-4-fast');

    TestBed.inject(TranslocoService).setActiveLang('de');
    fixture.detectChanges();

    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(fixture.componentInstance.chosenModel()).toBe('cohere/rerank-4-fast');

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'Ein Bewertungsmodell bewertet jeden Artikel für dich, statt eine Liste mit Begründungen zu schreiben. ' +
        'Die Bewertung eines Entscheidungsmodells ist die Wahrscheinlichkeit, dass du den Artikel lesen willst. ' +
        'Die Bewertung eines Rerankers ordnet nur die Artikel eines Laufs untereinander.',
    );
  });

  it('tags each scoring model with its family again in the language the reader switches to', () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('cohere/rerank-4-fast');

    TestBed.inject(LanguageService).set('de');
    fixture.detectChanges();

    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(fixture.componentInstance.chosenModel()).toBe('cohere/rerank-4-fast');

    expect(optionLabels(fixture, picker)).toEqual([
      'cohere/rerank-4-fast · Reranker',
      '~typesafe/jev-latest · Entscheidungsmodell',
    ]);
  });

  it('tags each scoring model with its family beside its id', () => {
    const fixture = mount();
    const picker = openPicker(
      fixture,
      aiConfig({ id: 1, model: 'cohere/rerank-4-fast', kind: 'scoring' }),
      [
        offered('gpt-4o'),
        rerankerModel('cohere/rerank-4-fast'),
        decisionModel('~typesafe/jev-latest'),
      ],
    );

    expect(optionLabels(fixture, picker)).toEqual([
      'cohere/rerank-4-fast · Reranker',
      '~typesafe/jev-latest · Decision model',
    ]);
  });

  it("keeps the reader's kind while a row is written", () => {
    const fixture = mount();
    const picker = openPicker(fixture, aiConfig({ id: 1 }), [
      offered('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();

    ai.configs.set([aiConfig({ id: 1 }), aiConfig({ id: 2, name: 'Sibling' })]);
    fixture.detectChanges();

    expect(fixture.componentInstance.modelKind()).toBe('scoring');
  });

  it('resets the picked model whenever a different row starts choosing', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 }), aiConfig({ id: 2 })]);
    ai.picking.set({ purpose: 'choose', configId: 1 });
    ai.models.set([offered('gpt-4o')]);
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('gpt-4o');

    ai.picking.set({ purpose: 'choose', configId: 2 });
    fixture.detectChanges();

    expect(fixture.componentInstance.chosenModel()).toBeNull();
  });

  it('activates a configuration', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 1 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.activate') as HTMLButtonElement).click();

    expect(ai.activate).toHaveBeenCalledWith(1);
  });

  it('duplicates a configuration', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 7 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.duplicate') as HTMLButtonElement).click();

    expect(ai.duplicate).toHaveBeenCalledWith(7);
  });

  it('toggles the reasoning preference for a row', () => {
    const fixture = mount();
    const setReasoning = jest.spyOn(ai, 'setReasoning').mockImplementation(() => undefined);
    ai.configs.set([usableAiConfig({ id: 7, suppressReasoning: true })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const checkbox: HTMLInputElement =
      fixture.nativeElement.querySelector('.reasoning-toggle input');
    expect(checkbox).not.toBeNull();
    expect(checkbox.checked).toBe(true);
    expect(row(fixture, 0).querySelector('.reasoning-toggle .hint')).toBeNull();

    checkbox.checked = false;
    checkbox.dispatchEvent(new Event('change'));

    expect(setReasoning).toHaveBeenCalledWith(7, false);
  });

  it('shows the refusal note while reasoning is suppressed for a model that refused it', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 7, suppressReasoning: true, suppressionRefused: true })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    expect(row(fixture, 0).querySelector('.reasoning-toggle .hint')?.textContent).toContain(
      'This model refuses to be asked not to reason, so the reader no longer asks it.',
    );
  });

  it.each([
    [false, true],
    [true, false],
  ])(
    'hides the refusal note with reasoning suppression %s and refusal %s',
    (suppressReasoning, suppressionRefused) => {
      const fixture = mount();
      ai.configs.set([usableAiConfig({ id: 7, suppressReasoning, suppressionRefused })]);
      fixture.detectChanges();

      expandRow(fixture, 0);

      expect(row(fixture, 0).querySelector('.reasoning-toggle .hint')).toBeNull();
    },
  );

  it('toggles the slow-model preference for a row', () => {
    const fixture = mount();
    const setSlowModel = jest.spyOn(ai, 'setSlowModel').mockImplementation(() => undefined);
    ai.configs.set([usableAiConfig({ id: 7, slowModel: false })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const checkbox = row(fixture, 0).querySelectorAll(
      '.reasoning-toggle input[type=checkbox]',
    )[1] as HTMLInputElement;
    expect(checkbox).not.toBeUndefined();
    expect(checkbox.checked).toBe(false);

    checkbox.checked = true;
    checkbox.dispatchEvent(new Event('change'));

    expect(setSlowModel).toHaveBeenCalledWith(7, true);
  });

  it('offers no tuning control in a row whose engine reads none, and keeps its actions', () => {
    const fixture = mountWithConfigs([
      usableAiConfig({ id: 7, capabilities: NO_RECOMMENDATION_CAPABILITIES }),
    ]);

    expect(row(fixture, 0).querySelector('.reasoning-toggle')).toBeNull();
    expect(row(fixture, 0).querySelector('app-field select')).toBeNull();
    expect(row(fixture, 0).querySelector('.activate')).not.toBeNull();
  });

  it('offers each row control by its own field', () => {
    const fixture = mountWithConfigs([
      usableAiConfig({
        id: 7,
        slowModel: false,
        capabilities: {
          ...NO_RECOMMENDATION_CAPABILITIES,
          tuningFields: ['slowModel', 'batchConcurrency'],
        },
      }),
    ]);
    const setSlowModel = jest.spyOn(ai, 'setSlowModel').mockImplementation(() => undefined);

    const boxes = row(fixture, 0).querySelectorAll('.reasoning-toggle input[type=checkbox]');
    expect(boxes).toHaveLength(1);
    expect(row(fixture, 0).querySelector('.reasoning-toggle input[type="number"]')).toBeNull();
    expect(row(fixture, 0).querySelector('app-field select')).not.toBeNull();

    (boxes[0] as HTMLInputElement).checked = true;
    boxes[0].dispatchEvent(new Event('change'));
    expect(setSlowModel).toHaveBeenCalledWith(7, true);
  });

  it('renders the stored batch cap in the number input', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 7, maxBatchSize: 30 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const input = row(fixture, 0).querySelector('input[type="number"]') as HTMLInputElement;
    expect(input).not.toBeNull();
    expect(input.value).toBe('30');
  });

  it('shows the backend default as the placeholder when the batch cap is null', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 7, maxBatchSize: null })]);
    ai.defaultMaxBatchSize.set(140);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const input = row(fixture, 0).querySelector('input[type="number"]') as HTMLInputElement;
    expect(input.value).toBe('');
    expect(input.placeholder).toBe('140');
  });

  it('sends the entered batch cap on change', () => {
    const fixture = mount();
    const setMaxBatchSize = jest.spyOn(ai, 'setMaxBatchSize').mockImplementation(() => undefined);
    ai.configs.set([usableAiConfig({ id: 7, maxBatchSize: null })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const input = row(fixture, 0).querySelector('input[type="number"]') as HTMLInputElement;
    input.value = '30';
    input.dispatchEvent(new Event('change'));

    expect(setMaxBatchSize).toHaveBeenCalledWith(7, 30);
  });

  it('sends null, not NaN, when the batch cap field is cleared', () => {
    const fixture = mount();
    const setMaxBatchSize = jest.spyOn(ai, 'setMaxBatchSize').mockImplementation(() => undefined);
    ai.configs.set([usableAiConfig({ id: 7, maxBatchSize: 30 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const input = row(fixture, 0).querySelector('input[type="number"]') as HTMLInputElement;
    input.value = '';
    input.dispatchEvent(new Event('change'));

    expect(setMaxBatchSize).toHaveBeenCalledWith(7, null);
  });

  /**
   * The two per-connection checkboxes are the same shape, so a handler wired
   * to the wrong one would still look right. This pins that each checkbox
   * reports its own state.
   */
  it('keeps the two per-connection checkboxes independent', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 7, suppressReasoning: false, slowModel: true })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const boxes = Array.from(
      row(fixture, 0).querySelectorAll('.reasoning-toggle input[type=checkbox]'),
    ) as HTMLInputElement[];
    expect(boxes.map((box) => box.checked)).toEqual([false, true]);
  });

  it('changes the batch concurrency for a row via a 1-8 dropdown', () => {
    const fixture = mount();
    const setBatchConcurrency = jest
      .spyOn(ai, 'setBatchConcurrency')
      .mockImplementation(() => undefined);
    ai.configs.set([usableAiConfig({ id: 7, batchConcurrency: 1 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const select = row(fixture, 0).querySelector('app-field select') as HTMLSelectElement;
    expect(select).not.toBeNull();
    expect(Array.from(select.options).map((option) => option.value)).toEqual([
      '1',
      '2',
      '3',
      '4',
      '5',
      '6',
      '7',
      '8',
    ]);
    expect(select.value).toBe('1');
    const concurrencyTip = row(fixture, 0).querySelector(
      'app-field app-info-tip button.trigger',
    ) as HTMLButtonElement;
    expect(concurrencyTip).not.toBeNull();
    concurrencyTip.click();
    fixture.detectChanges();
    expect(row(fixture, 0).querySelector('app-field .panel')?.textContent).toContain(
      'local model server',
    );

    select.value = '3';
    select.dispatchEvent(new Event('change'));

    expect(setBatchConcurrency).toHaveBeenCalledWith(7, 3);
  });

  it('shows a saved confirmation only on the row that just saved its concurrency', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 7 }), usableAiConfig({ id: 8 })]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.saved')).toBeNull();

    ai.savedConcurrencyId.set(7);
    fixture.detectChanges();

    expect(row(fixture, 0).querySelector('.saved')).not.toBeNull();
    expect(row(fixture, 1).querySelector('.saved')).toBeNull();
  });

  it('disables activation for the active row, and for every row while busy', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 1, active: true }), usableAiConfig({ id: 2 })]);
    // A ready active connection folds the provider group to its summary, so the
    // per-connection rows only exist once the manager is opened (#541).
    fixture.componentInstance.managing.set(true);
    fixture.detectChanges();
    flushReady();
    const disabled = (): boolean[] =>
      [0, 1].map(
        (index) =>
          (row(fixture, index).querySelector('.activate button') as HTMLButtonElement).disabled,
      );
    expect(disabled()).toEqual([true, false]);

    ai.busy.set(true);
    fixture.detectChanges();

    expect(disabled()).toEqual([true, true]);
  });

  it('renames a configuration', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, name: 'Old name' })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.rename') as HTMLButtonElement).click();
    fixture.detectChanges();

    const input = row(fixture, 0).querySelector('input[type="text"]') as HTMLInputElement;
    input.value = 'New name';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    (row(fixture, 0).querySelector('.rename-save') as HTMLButtonElement).click();

    expect(ai.rename).toHaveBeenCalledWith(1, 'New name');
  });

  it('sends a null name when renaming to a blank value', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, name: 'Old name' })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.rename') as HTMLButtonElement).click();
    fixture.detectChanges();

    const input = row(fixture, 0).querySelector('input[type="text"]') as HTMLInputElement;
    input.value = '   ';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    (row(fixture, 0).querySelector('.rename-save') as HTMLButtonElement).click();

    expect(ai.rename).toHaveBeenCalledWith(1, null);
  });

  it('cancels the rename without calling rename()', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, name: 'Old name' })]);
    fixture.detectChanges();

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.rename') as HTMLButtonElement).click();
    fixture.detectChanges();
    (row(fixture, 0).querySelector('.rename-cancel') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(ai.rename).not.toHaveBeenCalled();
    expect(row(fixture, 0).querySelector('.label')?.textContent).toContain('Old name');
  });

  it('opens the confirm dialog and removes the configuration on a truthy close', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();
    dialogStub.open.mockReturnValue({ closed: of('confirmed') });

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.delete') as HTMLButtonElement).click();

    expect(dialogStub.open).toHaveBeenCalled();
    expect(ai.remove).toHaveBeenCalledWith(1);
  });

  it('opens the delete dialog with the configuration-specific title, message and danger styling', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();
    dialogStub.open.mockReturnValue({ closed: of('cancelled') });

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.delete') as HTMLButtonElement).click();

    const [, dialogConfig] = dialogStub.open.mock.calls.at(-1) as [unknown, { data: ConfirmData }];
    expect(dialogConfig.data.title).toBe('Delete this configuration?');
    expect(dialogConfig.data.message).toBe(
      'This deletes the endpoint, the stored key and the model. AI features stop if this was the active configuration.',
    );
    expect(dialogConfig.data.danger).toBe(true);
  });

  it('does nothing when the delete dialog is dismissed', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();
    dialogStub.open.mockReturnValue({ closed: of('cancelled') });

    expandRow(fixture, 0);
    (row(fixture, 0).querySelector('.delete') as HTMLButtonElement).click();

    expect(ai.remove).not.toHaveBeenCalled();
  });

  it('shows a failed add under the add form, not above the configs list', () => {
    const fixture = mountWithConfigs([CONFIG]);

    ai.failure.set(
      scoped(
        {
          kind: 'validation',
          detail: 'One or more fields are invalid.',
          fieldErrors: [{ field: 'apiKey', messages: ['This value is too short.'] }],
        },
        { action: 'add' },
      ),
    );
    fixture.detectChanges();

    expect(banners(addCard(fixture))).toEqual(['API key: This value is too short.']);
    expect(banners(listCard(fixture))).toEqual([]);
  });

  it.each(['row', 'activate'] as const)('shows a failed %s write inside that row', (action) => {
    const fixture = mountWithConfigs([aiConfig({ id: 7 }), aiConfig({ id: 8 })]);
    expandRow(fixture, 1);

    ai.failure.set(
      scoped(
        { kind: 'provider', detail: 'That address did not answer.', fieldErrors: [] },
        { action, configId: 8 },
      ),
    );
    fixture.detectChanges();

    expect(banners(row(fixture, 1))).toEqual(['That address did not answer.']);
    expect(banners(row(fixture, 0))).toEqual([]);
    expect(banners(addCard(fixture))).toEqual([]);
  });

  it('shows a failed list load on the list card', () => {
    const fixture = mountWithConfigs([CONFIG]);

    ai.failure.set(scoped({ kind: 'unknown', detail: null, fieldErrors: [] }, { action: 'load' }));
    fixture.detectChanges();

    expect(banners(listCard(fixture))).toEqual(['Something went wrong. Try again.']);
  });

  it('keeps the translated message for the kinds whose next move is not "retry"', () => {
    const fixture = mountWithConfigs([CONFIG]);

    ai.failure.set(
      scoped(
        { kind: 'limit', detail: 'This account already holds the maximum.', fieldErrors: [] },
        { action: 'add' },
      ),
    );
    fixture.detectChanges();

    expect(banners(addCard(fixture))).toEqual([
      'You have reached the maximum number of saved configurations.',
    ]);
  });

  it('names an unrecognised field by its raw path rather than dropping it', () => {
    const fixture = mountWithConfigs([CONFIG]);

    ai.failure.set(
      scoped(
        {
          kind: 'validation',
          detail: null,
          fieldErrors: [{ field: 'somethingNew', messages: ['Nope.'] }],
        },
        { action: 'add' },
      ),
    );
    fixture.detectChanges();

    expect(banners(addCard(fixture))).toEqual(['somethingNew: Nope.']);
  });

  it('collapses a row by default', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 1 })]);
    fixture.detectChanges();

    const details = row(fixture, 0).querySelector('details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
  });

  it('carries the label and active badge on the collapsed summary', () => {
    const fixture = mount();
    ai.configs.set([
      usableAiConfig({ id: 1, name: 'My provider', active: true, ready: false }),
      usableAiConfig({ id: 2 }),
    ]);
    fixture.detectChanges();

    const activeSummary = row(fixture, 0).querySelector('summary') as HTMLElement;
    expect(activeSummary.querySelector('.label')?.textContent).toContain('My provider');
    expect(activeSummary.querySelector('.badge')).not.toBeNull();

    const inactiveSummary = row(fixture, 1).querySelector('summary') as HTMLElement;
    expect(inactiveSummary.querySelector('.badge')).toBeNull();
  });

  it('marks only the active row with is-active', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, active: true }), aiConfig({ id: 2 })]);
    fixture.detectChanges();

    expect(row(fixture, 0).classList.contains('is-active')).toBe(true);
    expect(row(fixture, 1).classList.contains('is-active')).toBe(false);
  });

  it('reveals the action bar with all five buttons once the row is expanded', () => {
    const fixture = mount();
    ai.configs.set([usableAiConfig({ id: 1 })]);
    fixture.detectChanges();

    expandRow(fixture, 0);

    const acts = row(fixture, 0).querySelector('.acts') as HTMLElement;
    expect(acts).not.toBeNull();
    expect(acts.querySelector('.activate')).not.toBeNull();
    expect(acts.querySelector('.change-model')).not.toBeNull();
    expect(acts.querySelector('.duplicate')).not.toBeNull();
    expect(acts.querySelector('.rename')).not.toBeNull();
    expect(acts.querySelector('.delete')).not.toBeNull();
  });

  describe('a connection without a model', () => {
    stubScrollIntoView();

    const details = (fixture: ComponentFixture<AiSectionComponent>, index: number) =>
      row(fixture, index).querySelector('details') as HTMLDetailsElement;

    const show = (configs: readonly AiConfig[]): ComponentFixture<AiSectionComponent> => {
      const fixture = mount();
      ai.configs.set(configs);
      fixture.detectChanges();
      return fixture;
    };

    /** The add request lands: the service holds the new row and its models, then runs the callback. */
    const landAdd = (
      fixture: ComponentFixture<AiSectionComponent>,
      configs: readonly AiConfig[],
      addedId: number,
    ): void => {
      fixture.componentInstance.newBaseUrl.set('https://api.example.test/v1');
      fixture.componentInstance.add();
      ai.configs.set(configs);
      ai.picking.set({ purpose: 'choose', configId: addedId });
      (ai.add.mock.calls.at(-1)?.[1] as (id: number) => void)(addedId);
      fixture.detectChanges();
    };

    it('badges only the row without a model', () => {
      const fixture = show([aiConfig({ id: 1 }), usableAiConfig({ id: 2 })]);

      expect(row(fixture, 0).querySelector('.badge.is-missing')?.textContent?.trim()).toBe(
        'No model chosen',
      );
      expect(row(fixture, 1).querySelector('.badge.is-missing')).toBeNull();
    });

    it('opens the first such row while no connection has a model', () => {
      const fixture = show([aiConfig({ id: 1 }), aiConfig({ id: 2 })]);

      expect(details(fixture, 0).open).toBe(true);
      expect(details(fixture, 1).open).toBe(false);
    });

    it('opens no row by itself when another connection has a model', () => {
      const fixture = show([aiConfig({ id: 1 }), usableAiConfig({ id: 2, active: true })]);
      flushReady();
      fixture.componentInstance.managing.set(true);
      fixture.detectChanges();

      expect(details(fixture, 0).open).toBe(false);
      expect(details(fixture, 1).open).toBe(false);
    });

    it('loads the models of a row that opens', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      details(fixture, 0).dispatchEvent(new Event('toggle'));

      expect(ai.loadModels).toHaveBeenCalledWith(1);
    });

    const reopenPickedRow = (models: readonly AiModel[], loading: boolean): void => {
      const fixture = mount();
      ai.picking.set({ purpose: 'choose', configId: 1 });
      ai.models.set(models);
      ai.busy.set(loading);
      ai.configs.set([aiConfig({ id: 1 })]);
      fixture.detectChanges();
      details(fixture, 0).dispatchEvent(new Event('toggle'));
    };

    it('sends no second request for a row whose models are already here', () => {
      reopenPickedRow([offered('gpt-4o')], false);

      expect(ai.loadModels).not.toHaveBeenCalled();
    });

    it('sends no second request while the list is loading', () => {
      reopenPickedRow([], true);

      expect(ai.loadModels).not.toHaveBeenCalled();
    });

    it('asks again when a row reopens with no list and none on its way', () => {
      reopenPickedRow([], false);

      expect(ai.loadModels).toHaveBeenCalledWith(1);
    });

    it('loads nothing when a row with a model opens', () => {
      const fixture = show([usableAiConfig({ id: 1 })]);
      expandRow(fixture, 0);
      details(fixture, 0).dispatchEvent(new Event('toggle'));

      expect(ai.loadModels).not.toHaveBeenCalled();
    });

    it('opens the row just added beside an active one, and keeps it open once saved', () => {
      const active = usableAiConfig({ id: 1, active: true });
      const fixture = show([active]);
      flushReady();
      fixture.componentInstance.managing.set(true);
      fixture.detectChanges();
      landAdd(fixture, [active, aiConfig({ id: 2 })], 2);
      expect(details(fixture, 1).open).toBe(true);

      ai.configs.set([active, usableAiConfig({ id: 2 })]);
      fixture.detectChanges();

      expect(details(fixture, 1).open).toBe(true);
      const activate = row(fixture, 1).querySelector('.activate button') as HTMLButtonElement;
      expect(activate.disabled).toBe(false);
    });

    it('asks for the model before anything else', () => {
      const fixture = show([aiConfig({ id: 1 })]);

      expect(row(fixture, 0).textContent).toContain(
        'Choose a model to finish setting up this connection.',
      );
      expect(row(fixture, 0).querySelector('.reasoning-toggle')).toBeNull();
      expect(row(fixture, 0).querySelector('app-field select')).toBeNull();
      expect(row(fixture, 0).querySelector('.activate')).toBeNull();
      const choose = row(fixture, 0).querySelector('.change-model button') as HTMLButtonElement;
      expect(choose.textContent?.trim()).toBe('Choose model');
      expect(choose.classList.contains('primary')).toBe(true);
    });

    it('gives way to the picker once the models are here', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      ai.picking.set({ purpose: 'choose', configId: 1 });
      ai.models.set([offered('gpt-4o')]);
      fixture.detectChanges();

      expect(row(fixture, 0).querySelector('.model-picker')).not.toBeNull();
      expect(row(fixture, 0).querySelector('.change-model')).toBeNull();
    });

    it('shows a failed model list in the row and offers a retry', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      ai.failure.set(
        scoped(
          { kind: 'provider', detail: 'That address did not answer.', fieldErrors: [] },
          { action: 'row', configId: 1 },
        ),
      );
      fixture.detectChanges();
      expect(banners(row(fixture, 0))).toEqual(['That address did not answer.']);

      (row(fixture, 0).querySelector('.change-model button') as HTMLButtonElement).click();
      expect(ai.loadModels).toHaveBeenCalledWith(1);
    });

    it('leaves the rows the reader opened open while another row gets its models', () => {
      const fixture = show([usableAiConfig({ id: 1 }), usableAiConfig({ id: 2 })]);
      expandRow(fixture, 0);
      expandRow(fixture, 1);

      ai.picking.set({ purpose: 'choose', configId: 1 });
      fixture.detectChanges();
      ai.picking.set({ purpose: 'choose', configId: 2 });
      fixture.detectChanges();

      expect(details(fixture, 0).open).toBe(true);
      expect(details(fixture, 1).open).toBe(true);
    });

    it('keeps the first row open when another one gets a model', () => {
      const fixture = show([aiConfig({ id: 1 }), aiConfig({ id: 2 })]);
      ai.configs.set([aiConfig({ id: 1 }), usableAiConfig({ id: 2 })]);
      fixture.detectChanges();

      expect(details(fixture, 0).open).toBe(true);
    });

    it('shows its row closed again under Manage once the setup is finished', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      ai.configs.set([usableAiConfig({ id: 1, active: true })]);
      fixture.detectChanges();
      flushReady();
      (fixture.nativeElement.querySelector('.manage') as HTMLElement).click();
      fixture.detectChanges();

      expect(details(fixture, 0).open).toBe(false);
    });

    it('shows that its models are loading', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      ai.busy.set(true);
      fixture.detectChanges();

      expect(row(fixture, 0).querySelector('.change-model app-spinner')).not.toBeNull();
    });

    it('scrolls a row just added into view', () => {
      const fixture = show([aiConfig({ id: 1 })]);
      landAdd(fixture, [aiConfig({ id: 1 }), aiConfig({ id: 2 })], 2);

      expect((Element.prototype.scrollIntoView as jest.Mock).mock.contexts.at(-1)).toBe(
        row(fixture, 1),
      );
    });
  });

  it('puts the add-configuration form in its own drill-in, separate from the configs list', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1 })]);
    fixture.detectChanges();

    const listRegion = fixture.nativeElement.querySelector('.conn-list') as HTMLElement;
    const addForm = fixture.nativeElement.querySelector('.add-group') as HTMLElement;
    expect(listRegion.querySelector('.add-config')).toBeNull();
    expect(addForm.querySelector('.configs')).toBeNull();

    // The add form lives inside its own collapsed drill-in labelled "Add a
    // configuration"; the configs list is not inside that same drill-in.
    const addDrillIn = addDetails(fixture);
    expect(addDrillIn.querySelector('summary')?.textContent).toContain('Add a configuration');
    expect(addDrillIn.querySelector('.configs')).toBeNull();
  });

  it('collapses the add-configuration card by default', () => {
    const fixture = mount();

    const details = addDetails(fixture);
    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent).toContain('Add a configuration');
  });

  it('shows the diagnostics, and no summaries or Trending stories, once a connection is ready', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, active: true, ready: true })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    const order = [
      'app-recommendation-debug-toggle',
      'app-recommendation-run-history',
      'app-recommendation-debug-log',
    ].map((selector) => element.querySelector(selector) as HTMLElement);
    order.forEach((node) => expect(node).not.toBeNull());
    order.slice(1).forEach((node, index) => {
      expect(
        order[index].compareDocumentPosition(node) & Node.DOCUMENT_POSITION_FOLLOWING,
      ).toBeTruthy();
    });
    expect(element.querySelector('app-summaries-section')).toBeNull();
    expect(element.querySelector('app-stories-section')).toBeNull();
    expect(element.querySelector('app-profile-section')).toBeNull();
    expect(element.querySelector('app-recommendation-settings-card')).toBeNull();
  });

  it('shows no diagnostics and fetches nothing while no connection is ready', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, active: true, ready: false })]);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-recommendation-debug-toggle')).toBeNull();
    expect(element.querySelector('app-recommendation-run-history')).toBeNull();
    expect(element.querySelector('app-recommendation-debug-log')).toBeNull();
    http.verify();
  });

  it('folds the provider group to a one-line summary when a ready active connection exists', () => {
    const fixture = mount();
    ai.configs.set([
      aiConfig({ id: 1, name: 'OpenAI', active: true, ready: true, model: 'gpt-4o' }),
    ]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();

    const summary = fixture.nativeElement.querySelector('.provider-summary') as HTMLElement;
    expect(summary).not.toBeNull();
    expect(summary.textContent).toContain('OpenAI');
    expect(summary.textContent).toContain('gpt-4o');
    expect(summary.textContent).toContain('connected');
    // The manager, and every per-connection row, stays hidden while folded.
    expect(fixture.nativeElement.querySelector('.config-row')).toBeNull();
    expect(fixture.nativeElement.querySelector('.add-group')).toBeNull();
  });

  it('opens the connection manager on Manage and folds back on Done', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, active: true, ready: true, model: 'gpt-4o' })]);
    fixture.detectChanges();
    flushReady();
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.manage') as HTMLElement).click();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.config-row')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.provider-summary')).toBeNull();

    (fixture.nativeElement.querySelector('.manage-done') as HTMLElement).click();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.provider-summary')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.config-row')).toBeNull();
  });

  it('shows the connection manager, not a summary, when no ready active connection exists', () => {
    const fixture = mount();
    ai.configs.set([aiConfig({ id: 1, active: false, ready: false })]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.provider-summary')).toBeNull();
    expect(fixture.nativeElement.querySelector('.add-group')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.config-row')).not.toBeNull();
  });

  it('gives the add-form fields info tips and keeps the short hints', () => {
    const fixture = mountWithConfigs([]);

    const addGroup = fixture.nativeElement.querySelector('.add-group') as HTMLElement;
    const triggers = Array.from(
      addGroup.querySelectorAll('app-info-tip button.trigger'),
    ) as HTMLButtonElement[];
    expect(triggers.map((element) => element.getAttribute('aria-label'))).toEqual([
      'Optional name',
      'Endpoint',
      'API key',
    ]);

    const hints = Array.from(addGroup.querySelectorAll('app-field .hint')).map((element) =>
      element.textContent?.trim(),
    );
    expect(hints).toEqual([
      'The full API root, including any version path — for example https://api.openai.com/v1',
      'Leave it empty if the provider needs no key, such as a local model server. The key is sent once and stored encrypted. Enter it again to replace it.',
    ]);
  });

  it('renders the setup guide as a collapsed drill-in inside the provider group', () => {
    const fixture = mountWithConfigs([]);

    const guideDetails = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll('details'),
    ).find((details) => details.querySelector('.guide')) as HTMLDetailsElement;
    expect(guideDetails).not.toBeUndefined();
    expect(guideDetails.querySelector('summary')?.textContent).toContain('Step-by-step setup');
    expect(guideDetails.open).toBe(false);

    const steps = guideDetails.querySelectorAll('.guide ol li');
    expect(steps.length).toBe(10);
  });

  it('walks through setting up a scoring model in the guide', () => {
    const fixture = mountWithConfigs([]);

    const guide = fixture.nativeElement.querySelector('.guide') as HTMLElement;
    const titles = Array.from(guide.querySelectorAll('h3')).map((title) =>
      title.textContent?.trim(),
    );
    expect(titles).toContain('Use a scoring model');
    expect(titles).not.toContain('Configure the recommendations');

    const scoringSteps = Array.from(guide.querySelectorAll('.guide-scoring li')).map((step) =>
      step.textContent?.trim(),
    );
    expect(scoringSteps).toHaveLength(5);
    expect(scoringSteps[1]).toContain('https://openrouter.ai/api/v1');
    expect(scoringSteps[2]).toContain('“Scoring model”');
    expect(scoringSteps[2]).toContain('“Decision model”');
    expect(scoringSteps[3]).toContain('Open Settings → For You');
  });

  it('says in the add form that scoring models are supported alongside LLMs', () => {
    const fixture = mountWithConfigs([]);

    const intro = fixture.nativeElement.querySelector('.add-group .add-intro') as HTMLElement;
    expect(intro.textContent).toContain('OpenAI-compatible LLM endpoint and with scoring models');
    expect(intro.textContent).not.toContain('jev-latest');
  });

  it('names no single scoring model in its German copy', () => {
    const fixture = mountWithConfigs([]);
    TestBed.inject(TranslocoService).setActiveLang('de');
    fixture.detectChanges();

    const guide = fixture.nativeElement.querySelector('.guide') as HTMLElement;
    expect(guide.textContent).toContain('Ein Bewertungsmodell verwenden');
    expect(guide.textContent).not.toContain('Jev verwenden');
  });

  it('explains the row actions with one tip and each connection checkbox with its own', () => {
    const fixture = mountWithConfigs([CONFIG]);

    const body = fixture.nativeElement.querySelector('.config-body') as HTMLElement;
    const actionsTrigger = body.querySelector('.acts-info button.trigger') as HTMLButtonElement;
    expect(actionsTrigger.getAttribute('aria-label')).toBe('What these buttons do');

    actionsTrigger.click();
    fixture.detectChanges();
    const actionsPanel = body.querySelector('.acts-info .panel')?.textContent ?? '';
    expect(actionsPanel).toContain('makes this configuration the active one');
    expect(actionsPanel).toContain('copies the configuration together with its stored key');
    expect(actionsPanel).toContain('removes the endpoint, the stored key and the model');

    const toggleTriggers = Array.from(
      body.querySelectorAll('.reasoning-toggle app-info-tip button.trigger'),
    ) as HTMLButtonElement[];
    expect(toggleTriggers.map((trigger) => trigger.getAttribute('aria-label'))).toEqual([
      'Ask the model not to reason',
      'Slow or local model',
      'Maximum batch size',
    ]);
    expect(body.querySelector('.reasoning-toggle .hint')).toBeNull();
  });

  it('offers no profile picker on a scoring connection', () => {
    const fixture = mount();
    ai.configs.set([
      aiConfig({
        id: 7,
        ready: true,
        active: true,
        model: 'jev-latest',
        kind: 'scoring',
        capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
      }),
    ]);
    fixture.detectChanges();
    flushReady();
    fixture.componentInstance.managing.set(true);
    fixture.detectChanges();
    expandRow(fixture, 0);

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.config-body')).not.toBeNull();
    expect(element.querySelector('.profile-connection')).toBeNull();
    expect(element.textContent).not.toContain('Profile connection');
  });
});
