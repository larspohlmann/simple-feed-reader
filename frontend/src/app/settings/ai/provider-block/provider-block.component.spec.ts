import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { aiConfig, offeredModel, usableAiConfig } from '../../../../testing/ai-config-testing';
import { modelListStub } from '../../../../testing/model-list-stub';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { ScopedAiFailure } from '../ai-failure';
import { groupByProvider } from '../ai-providers';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ModelRowComponent } from '../model-row/model-row.component';
import { ProviderBlockComponent } from './provider-block.component';

const openRouter = { baseUrl: 'https://openrouter.ai/api/v1', apiKeyHint: '8d37' };
const first = usableAiConfig({ ...openRouter, id: 7, model: 'acme/chat-1', kind: 'scoring' });
const second = usableAiConfig({ ...openRouter, id: 8, model: 'acme/chat-2' });

const failedAdd = (configId: number): ScopedAiFailure => ({
  scope: { action: 'addModel', configId },
  failure: { kind: 'provider', detail: 'The provider did not answer.', fieldErrors: [] },
});

describe('ProviderBlockComponent', () => {
  let ai: ReturnType<typeof modelListStub>;
  let fixture: ComponentFixture<ProviderBlockComponent>;
  let host: HTMLElement;

  beforeEach(() => {
    ai = modelListStub();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AiSettingsService, useValue: ai }],
    });
    fixture = TestBed.createComponent(ProviderBlockComponent);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
  });

  afterEach(() => host.remove());

  function show(...configs: AiConfig[]): void {
    fixture.componentRef.setInput('provider', groupByProvider(configs)[0]);
    fixture.detectChanges();
  }

  const addLink = (): HTMLButtonElement | null => host.querySelector('.add-model');
  const picker = (): ModelPickerComponent | undefined =>
    fixture.debugElement.query(By.directive(ModelPickerComponent))?.componentInstance;

  function press(selector: string): void {
    const pressed = host.querySelector(selector) as HTMLButtonElement;
    pressed.focus();
    pressed.click();
    fixture.detectChanges();
  }

  function startAdding(): void {
    ai.picking.set({ purpose: 'add', configId: 7 });
    ai.models.set([offeredModel('acme/chat-3')]);
    fixture.detectChanges();
  }

  it('heads its models with the provider and its key', () => {
    show(first, second);

    const section = host.querySelector('section');
    const heading = section?.querySelector('h3');
    expect(heading?.textContent?.trim()).toBe('OpenRouter');
    expect(heading?.id).toBeTruthy();
    expect(section?.getAttribute('aria-labelledby')).toBe(heading?.id);
    expect(host.querySelector('.key')?.textContent?.trim()).toBe('key ending in 8d37');
    expect(
      Array.from(host.querySelectorAll('app-ai-model-row .model')).map((model) =>
        model.textContent?.trim(),
      ),
    ).toEqual(['acme/chat-1', 'acme/chat-2']);
  });

  it('describes the section and its link with the key, apart from a second key for the address', () => {
    show(first);
    const key = host.querySelector('.key');
    expect(key?.id).toBeTruthy();
    expect(host.querySelector('section')?.getAttribute('aria-describedby')).toBe(key?.id);
    expect(addLink()?.getAttribute('aria-describedby')).toBe(key?.id);

    const firstId = key?.id;
    show({ ...second, apiKeyHint: '4f2a' });

    expect(host.querySelector('.key')?.id).not.toBe(firstId);
  });

  it('says so when the provider has no key', () => {
    show({ ...first, apiKeyHint: null });

    expect(host.querySelector('.key')?.textContent?.trim()).toBe('no key');
  });

  it('adds another model', () => {
    const added = jest.fn();
    fixture.componentInstance.added.subscribe(added);
    show(first, second);
    expect(addLink()?.textContent).toContain('Add another model from OpenRouter');

    press('.add-model');
    expect(ai.loadModelsToAdd).toHaveBeenCalledWith(7);

    startAdding();
    expect(addLink()).toBeNull();
    expect(picker()?.provider()).toBe('OpenRouter');
    expect(picker()?.inputId()).toBe('ai-model-add-7');
    expect(picker()?.groupLabel()).toBe('Add another model from OpenRouter');
    expect(picker()?.currentKind()).toBe('scoring');
    expect(host.querySelector('.save-model')?.textContent?.trim()).toBe('Add model');

    picker()?.chosenModel.set('acme/chat-3');
    fixture.detectChanges();
    press('.save-model button');
    expect(ai.addModel).toHaveBeenCalledWith(
      { sourceId: 7, spare: null },
      'acme/chat-3',
      expect.any(Function),
    );
    expect(added).not.toHaveBeenCalled();

    const copy = usableAiConfig({ ...openRouter, id: 9, model: 'acme/chat-3' });
    ai.addModel.mock.calls[0][2](copy);
    expect(added).toHaveBeenCalledWith(copy);

    press('.cancel-picker button');
    expect(ai.stopPicking).toHaveBeenCalledTimes(1);
  });

  it('shows a failed list in the picker and asks again', () => {
    show(first, second);
    ai.picking.set({ purpose: 'add', configId: 7 });
    ai.failure.set(failedAdd(8));
    fixture.detectChanges();
    expect(host.querySelector('app-error-banner')).toBeNull();

    ai.failure.set(failedAdd(7));
    fixture.detectChanges();
    expect(host.querySelectorAll('app-error-banner')).toHaveLength(1);
    expect(host.querySelector('app-ai-model-picker app-error-banner')?.textContent).toContain(
      'The provider did not answer.',
    );

    press('.retry-models button');
    expect(ai.loadModelsToAdd).toHaveBeenCalledWith(7);
  });

  it('waits with a second model while a write runs', () => {
    ai.busy.set(true);
    show(first);

    expect(addLink()?.disabled).toBe(true);
  });

  it('shows no configuration without a model beside a model, and fills it with the next one', () => {
    const spare = aiConfig({ ...openRouter, id: 9, name: 'Copy of acme' });
    show(first, spare);

    expect(host.querySelectorAll('app-ai-model-row')).toHaveLength(1);
    expect(host.textContent).not.toContain('No model chosen yet');
    expect(addLink()).not.toBeNull();

    startAdding();
    picker()?.chosenModel.set('acme/chat-3');
    fixture.detectChanges();
    press('.save-model button');

    expect(ai.addModel).toHaveBeenCalledWith(
      { sourceId: 7, spare },
      'acme/chat-3',
      expect.any(Function),
    );
  });

  it('offers no second model while the provider has none', () => {
    show(aiConfig({ ...openRouter, id: 9 }));

    expect(host.textContent).toContain('No model chosen yet');
    expect(addLink()).toBeNull();
  });

  it('shows a refused add in the picker, which stays to try again', () => {
    show(first);
    startAdding();
    ai.failure.set(failedAdd(7));
    show(first, aiConfig({ ...openRouter, id: 9 }));

    expect(host.querySelector('app-ai-model-picker app-error-banner')?.textContent).toContain(
      'The provider did not answer.',
    );
    expect(host.querySelector('.save-model')).not.toBeNull();
    expect(host.querySelectorAll('app-ai-model-row')).toHaveLength(1);
  });

  it('keeps the picker of a sibling flow apart', () => {
    show(first, second);
    ai.picking.set({ purpose: 'choose', configId: 7 });
    fixture.detectChanges();

    expect(host.querySelectorAll('app-ai-model-picker')).toHaveLength(1);
    expect(host.querySelector('app-ai-model-row app-ai-model-picker')).not.toBeNull();
    expect(addLink()).not.toBeNull();
  });

  it('passes on the wish to finish a model', () => {
    const finish = jest.fn();
    fixture.componentInstance.finish.subscribe(finish);
    show(aiConfig({ ...openRouter, id: 9 }));

    const row = fixture.debugElement.query(By.directive(ModelRowComponent));
    (row.componentInstance as ModelRowComponent).finish.emit(9);

    expect(finish).toHaveBeenCalledWith(9);
  });

  it('moves the focus into the picker and back to the link', () => {
    show(first);
    addLink()?.focus();
    startAdding();
    expect(document.activeElement).toBe(host.querySelector('.model-picker'));

    ai.picking.set(null);
    fixture.detectChanges();
    expect(document.activeElement).toBe(addLink());
  });
});

describe('ProviderBlockComponent with the real service', () => {
  it.each([
    ['add', '.add-model'],
    ['choose', '.change-model button'],
  ])('keeps "Try again" in the %s picker when another write follows', (_purpose, opener) => {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        AiSettingsService,
      ],
    });
    const http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ProviderBlockComponent);
    const host = fixture.nativeElement as HTMLElement;
    const click = (selector: string): void => {
      (host.querySelector(selector) as HTMLElement).click();
      fixture.detectChanges();
    };
    TestBed.inject(AiSettingsService).configs.set([first, second]);
    fixture.componentRef.setInput('provider', groupByProvider([first, second])[0]);
    fixture.detectChanges();

    click('.chevron');
    click(opener);
    expect(host.querySelector('app-ai-model-picker app-spinner')).not.toBeNull();
    http
      .expectOne('/api/me/ai/configs/7/models')
      .flush(null, { status: 429, statusText: 'Too Many Requests' });
    fixture.detectChanges();
    expect(host.querySelector('.retry-models')).not.toBeNull();

    (host.querySelectorAll('input[type=radio]')[1] as HTMLElement).click();
    fixture.detectChanges();
    http.expectOne('/api/me/ai/configs/8/active');

    expect(host.querySelector('.retry-models')).not.toBeNull();
    expect(host.querySelector('app-ai-model-picker app-spinner')).toBeNull();
  });
});
