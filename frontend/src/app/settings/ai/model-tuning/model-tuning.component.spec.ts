import { WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { usableAiConfig } from '../../../../testing/ai-config-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { NO_RECOMMENDATION_CAPABILITIES } from '../../../core/ai-availability.service';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { ModelTuningComponent } from './model-tuning.component';

describe('ModelTuningComponent', () => {
  let ai: {
    busy: WritableSignal<boolean>;
    defaultMaxBatchSize: WritableSignal<number | null>;
    savedConcurrencyId: WritableSignal<number | null>;
    setReasoning: jest.Mock;
    setSlowModel: jest.Mock;
    setMaxBatchSize: jest.Mock;
    setBatchConcurrency: jest.Mock;
  };
  let fixture: ComponentFixture<ModelTuningComponent>;
  let host: HTMLElement;

  beforeEach(() => {
    ai = {
      busy: signal(false),
      defaultMaxBatchSize: signal<number | null>(null),
      savedConcurrencyId: signal<number | null>(null),
      setReasoning: jest.fn(),
      setSlowModel: jest.fn(),
      setMaxBatchSize: jest.fn(),
      setBatchConcurrency: jest.fn(),
    };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AiSettingsService, useValue: ai }],
    });
    fixture = TestBed.createComponent(ModelTuningComponent);
    host = fixture.nativeElement as HTMLElement;
  });

  function show(over: Partial<AiConfig> = {}): void {
    fixture.componentRef.setInput('config', usableAiConfig({ id: 7, ...over }));
    fixture.detectChanges();
  }

  const checkboxes = (): HTMLInputElement[] =>
    Array.from(host.querySelectorAll('.toggles input[type=checkbox]'));
  const batchCap = (): HTMLInputElement =>
    host.querySelector('input[type="number"]') as HTMLInputElement;
  const concurrency = (): HTMLSelectElement =>
    host.querySelector('app-field select') as HTMLSelectElement;

  function change(control: HTMLInputElement | HTMLSelectElement): void {
    control.dispatchEvent(new Event('change'));
  }

  it('toggles the reasoning preference', () => {
    show({ suppressReasoning: true });
    const [checkbox] = checkboxes();
    expect(checkbox.checked).toBe(true);
    expect(host.querySelector('.toggles .hint')).toBeNull();

    checkbox.checked = false;
    change(checkbox);

    expect(ai.setReasoning).toHaveBeenCalledWith(7, false);
  });

  it('shows the refusal note while reasoning is suppressed for a model that refused it', () => {
    show({ suppressReasoning: true, suppressionRefused: true });

    expect(host.querySelector('.toggles .hint')?.textContent).toContain(
      'This model refuses to be asked not to reason, so the reader no longer asks it.',
    );
  });

  it.each([
    [false, true],
    [true, false],
  ])(
    'hides the refusal note with reasoning suppression %s and refusal %s',
    (suppressReasoning, suppressionRefused) => {
      show({ suppressReasoning, suppressionRefused });

      expect(host.querySelector('.toggles .hint')).toBeNull();
    },
  );

  it('toggles the slow-model preference', () => {
    show({ slowModel: false });
    const checkbox = checkboxes()[1];
    expect(checkbox.checked).toBe(false);

    checkbox.checked = true;
    change(checkbox);

    expect(ai.setSlowModel).toHaveBeenCalledWith(7, true);
  });

  it('offers no control for a model whose engine reads none', () => {
    show({ capabilities: NO_RECOMMENDATION_CAPABILITIES });

    expect(host.querySelector('.toggles')).toBeNull();
    expect(concurrency()).toBeNull();
  });

  it('offers each control by its own field', () => {
    show({
      slowModel: false,
      capabilities: {
        ...NO_RECOMMENDATION_CAPABILITIES,
        tuningFields: ['slowModel', 'batchConcurrency'],
      },
    });
    expect(checkboxes()).toHaveLength(1);
    expect(batchCap()).toBeNull();
    expect(concurrency()).not.toBeNull();

    checkboxes()[0].checked = true;
    change(checkboxes()[0]);

    expect(ai.setSlowModel).toHaveBeenCalledWith(7, true);
  });

  it('renders the stored batch cap in the number input', () => {
    show({ maxBatchSize: 30 });

    expect(batchCap().value).toBe('30');
  });

  it('shows the backend default as the placeholder when the batch cap is null', () => {
    ai.defaultMaxBatchSize.set(140);
    show({ maxBatchSize: null });

    expect(batchCap().value).toBe('');
    expect(batchCap().placeholder).toBe('140');
  });

  it('sends the entered batch cap on change', () => {
    show({ maxBatchSize: null });

    batchCap().value = '30';
    change(batchCap());

    expect(ai.setMaxBatchSize).toHaveBeenCalledWith(7, 30);
  });

  it('sends null, not NaN, when the batch cap field is cleared', () => {
    show({ maxBatchSize: 30 });

    batchCap().value = '';
    change(batchCap());

    expect(ai.setMaxBatchSize).toHaveBeenCalledWith(7, null);
  });

  it('keeps the two checkboxes independent', () => {
    show({ suppressReasoning: false, slowModel: true });

    expect(checkboxes().map((checkbox) => checkbox.checked)).toEqual([false, true]);
  });

  it('changes the batch concurrency via a 1-8 dropdown', () => {
    show({ batchConcurrency: 1 });
    expect(Array.from(concurrency().options).map((option) => option.value)).toEqual([
      '1',
      '2',
      '3',
      '4',
      '5',
      '6',
      '7',
      '8',
    ]);
    expect(concurrency().value).toBe('1');

    (host.querySelector('app-field app-info-tip button.trigger') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(host.querySelector('app-field .panel')?.textContent).toContain('local model server');

    concurrency().value = '3';
    change(concurrency());

    expect(ai.setBatchConcurrency).toHaveBeenCalledWith(7, 3);
  });

  it('shows a saved confirmation only for the model that just saved its concurrency', () => {
    show();
    expect(host.querySelector('.saved')).toBeNull();

    ai.savedConcurrencyId.set(8);
    fixture.detectChanges();
    expect(host.querySelector('.saved')).toBeNull();

    ai.savedConcurrencyId.set(7);
    fixture.detectChanges();
    expect(host.querySelector('.saved')?.textContent?.trim()).toBe('Saved');
  });

  it('locks every control while a write runs', () => {
    ai.busy.set(true);
    show();

    const controls = [...checkboxes(), batchCap(), concurrency()];
    expect(controls.map((control) => control.disabled)).toEqual([true, true, true, true]);
  });
});
