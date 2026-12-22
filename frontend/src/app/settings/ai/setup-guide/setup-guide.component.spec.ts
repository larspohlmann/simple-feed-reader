import { WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { aiConfig, usableAiConfig } from '../../../../testing/ai-config-testing';
import { EVERY_RECOMMENDATION_CAPABILITY } from '../../../../testing/recommendation-capabilities';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ScopedAiFailure } from '../ai-failure';
import { AiConfig, AiModel, AiSettingsService } from '../ai-settings.service';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ProviderFormComponent } from '../provider-form/provider-form.component';
import { SetupGuideComponent } from './setup-guide.component';

const offered = (id: string): AiModel => ({
  id,
  kind: 'llm',
  family: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
});

const unfinished = aiConfig({ id: 7, baseUrl: 'https://openrouter.ai/api/v1' });

const failedList = (configId: number): ScopedAiFailure => ({
  scope: { action: 'row', configId },
  failure: { kind: 'provider', detail: 'The provider did not answer.', fieldErrors: [] },
});

describe('SetupGuideComponent', () => {
  let ai: {
    models: WritableSignal<readonly AiModel[]>;
    loadingModels: WritableSignal<boolean>;
    busy: WritableSignal<boolean>;
    failure: WritableSignal<ScopedAiFailure | null>;
    activeConfig: WritableSignal<AiConfig | undefined>;
    chooseModel: jest.Mock<void, [number, string, (config: AiConfig) => void]>;
    loadModels: jest.Mock;
  };
  let fixture: ComponentFixture<SetupGuideComponent>;
  let host: HTMLElement;

  beforeEach(() => {
    ai = {
      models: signal<readonly AiModel[]>([]),
      loadingModels: signal(false),
      busy: signal(false),
      failure: signal<ScopedAiFailure | null>(null),
      activeConfig: signal<AiConfig | undefined>(undefined),
      chooseModel: jest.fn(),
      loadModels: jest.fn(),
    };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AiSettingsService, useValue: ai }],
    });
    fixture = TestBed.createComponent(SetupGuideComponent);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
  });

  afterEach(() => host.remove());

  function show(connection: AiConfig | null): void {
    fixture.componentRef.setInput('connection', connection);
    fixture.detectChanges();
  }

  const steps = (): HTMLElement[] => Array.from(host.querySelectorAll('ol > li'));
  const stepLabels = (): (string | undefined)[] =>
    steps().map((step) => step.querySelector('.step-label')?.textContent?.trim());
  const currentSteps = (): (string | null)[] =>
    steps().map((step) => step.getAttribute('aria-current'));
  const introText = (): string | undefined =>
    host.querySelector('.intro')?.textContent?.replace(/\s+/g, ' ').trim();
  const saveLabel = (): string | undefined =>
    host.querySelector('.save-model')?.textContent?.trim();
  const picker = (): ModelPickerComponent =>
    fixture.debugElement.query(By.directive(ModelPickerComponent)).componentInstance;

  it('shows both steps from the start', () => {
    show(null);

    expect(host.querySelector('ol')?.getAttribute('role')).toBe('list');
    expect(host.querySelector('ol')?.getAttribute('aria-label')).toBe('Setup steps');
    expect(stepLabels()).toEqual(['Provider and key', 'Model']);
    expect(currentSteps()).toEqual(['step', null]);
    expect(host.querySelector('app-ai-provider-form')).not.toBeNull();
    expect(host.querySelector('app-ai-model-picker')).toBeNull();
  });

  it('moves to the model', () => {
    ai.models.set([offered('one'), offered('two'), offered('three')]);
    show(unfinished);

    expect(stepLabels()).toEqual(['OpenRouter connected', 'Model']);
    expect(currentSteps()).toEqual([null, 'step']);
    expect(introText()).toBe('OpenRouter offers 3 models. AI stays off until you choose one.');
    expect(saveLabel()).toBe('Use this model');
    expect(host.querySelector('.cancel-picker')?.textContent?.trim()).toBe('Not now');
    expect(host.querySelector('app-ai-provider-form')).toBeNull();
  });

  it('counts a single model, and no model before the list is here', () => {
    show(unfinished);
    expect(introText()).toBe('AI stays off until you choose one.');

    ai.models.set([offered('one')]);
    fixture.detectChanges();
    expect(introText()).toBe('OpenRouter offers 1 model. AI stays off until you choose one.');
  });

  it('says what stays in use while another model is', () => {
    ai.models.set([offered('one')]);
    ai.activeConfig.set(usableAiConfig({ id: 2, active: true, model: 'gpt-6' }));
    show(unfinished);

    expect(introText()).toBe('OpenRouter offers 1 model. AI keeps using gpt-6 until you switch.');
    expect(saveLabel()).toBe('Add model');
  });

  it('opens the picker for the row', () => {
    show({ ...unfinished, kind: 'scoring' });

    expect(picker().provider()).toBe('OpenRouter');
    expect(picker().inputId()).toBe('ai-model-7');
    expect(picker().groupLabel()).toBe('Model');
    expect(picker().currentKind()).toBe('scoring');
  });

  it('saves the pick and reports it', () => {
    const finished = jest.fn();
    fixture.componentInstance.finished.subscribe(finished);
    ai.models.set([offered('one')]);
    show(unfinished);

    picker().chosenModel.set('one');
    fixture.detectChanges();
    (host.querySelector('.save-model button') as HTMLButtonElement).click();

    expect(ai.chooseModel).toHaveBeenCalledWith(7, 'one', expect.any(Function));
    expect(finished).not.toHaveBeenCalled();

    const saved = { ...unfinished, model: 'one', ready: true };
    ai.chooseModel.mock.calls[0][2](saved);
    expect(finished).toHaveBeenCalledWith(saved);
  });

  it("shows the row's failure and retries the list", () => {
    show(unfinished);
    ai.failure.set(failedList(8));
    fixture.detectChanges();
    expect(host.querySelector('app-error-banner')).toBeNull();

    ai.failure.set(failedList(7));
    fixture.detectChanges();
    expect(host.querySelector('app-ai-model-picker app-error-banner')?.textContent).toContain(
      'The provider did not answer.',
    );

    (host.querySelector('.retry-models button') as HTMLButtonElement).click();
    expect(ai.loadModels).toHaveBeenCalledWith(7);
  });

  it('passes on the new connection and the wish to leave from either step', () => {
    const connected = jest.fn();
    const dismissed = jest.fn();
    fixture.componentInstance.connected.subscribe(connected);
    fixture.componentInstance.dismiss.subscribe(dismissed);
    show(null);

    const form = fixture.debugElement.query(By.directive(ProviderFormComponent));
    (form.componentInstance as ProviderFormComponent).connected.emit(7);
    expect(connected).toHaveBeenCalledWith(7);
    (host.querySelector('.cancel button') as HTMLButtonElement).click();
    expect(dismissed).toHaveBeenCalledTimes(1);

    show(unfinished);
    (host.querySelector('.cancel-picker button') as HTMLButtonElement).click();
    expect(dismissed).toHaveBeenCalledTimes(2);
  });

  it('moves the focus to the step that opens', () => {
    show(null);
    expect(steps()[0].getAttribute('tabindex')).toBe('-1');
    expect(document.activeElement).toBe(steps()[0]);

    show(unfinished);
    expect(steps()[1].getAttribute('tabindex')).toBe('-1');
    expect(document.activeElement).toBe(steps()[1]);
  });

  it('leaves the focus alone while the step stays the same', () => {
    show(unfinished);
    const cancel = host.querySelector('.cancel-picker button') as HTMLButtonElement;
    cancel.focus();

    show({ ...unfinished, name: 'Renamed' });

    expect(document.activeElement).toBe(cancel);
  });
});
