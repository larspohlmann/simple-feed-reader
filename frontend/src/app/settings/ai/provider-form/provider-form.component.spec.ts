import { WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ScopedAiFailure } from '../ai-failure';
import { AiDraft, AiSettingsService } from '../ai-settings.service';
import { ProviderFormComponent } from './provider-form.component';

const refusedKey: ScopedAiFailure = {
  scope: { action: 'add' },
  failure: { kind: 'provider', detail: 'The provider refused the key.', fieldErrors: [] },
};

describe('ProviderFormComponent', () => {
  let ai: {
    busy: WritableSignal<boolean>;
    failure: WritableSignal<ScopedAiFailure | null>;
    add: jest.Mock<void, [AiDraft, (id: number) => void]>;
  };
  let fixture: ComponentFixture<ProviderFormComponent>;
  let host: HTMLElement;

  beforeEach(() => {
    ai = { busy: signal(false), failure: signal<ScopedAiFailure | null>(null), add: jest.fn() };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AiSettingsService, useValue: ai }],
    });
    fixture = TestBed.createComponent(ProviderFormComponent);
    fixture.detectChanges();
    host = fixture.nativeElement as HTMLElement;
  });

  const providerSelect = (): HTMLSelectElement => host.querySelector('select') as HTMLSelectElement;
  const addressInput = (): HTMLInputElement | null => host.querySelector('input[type="url"]');
  const keyInput = (): HTMLInputElement | null => host.querySelector('app-password-input input');
  const connectButton = (): HTMLButtonElement =>
    host.querySelector('.connect button') as HTMLButtonElement;
  const cancelButton = (): HTMLButtonElement =>
    host.querySelector('.cancel button') as HTMLButtonElement;

  function choose(label: string): void {
    const select = providerSelect();
    const option = Array.from(select.options).find((each) => each.text.trim() === label);
    select.value = option?.value ?? '';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  }

  function type(input: HTMLInputElement | null, text: string): void {
    if (!input) throw new Error('The field is not shown.');
    input.value = text;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  /** What Enter does in a browser when no button is disabled; jsdom does not turn the key into it. */
  function submitForm(): void {
    host.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
    fixture.detectChanges();
  }

  it('lists the hosted providers, the local ones in a group, and a free address', () => {
    expect(Array.from(providerSelect().options).map((option) => option.text.trim())).toEqual([
      'Choose a provider',
      'OpenAI',
      'Anthropic',
      'OpenRouter',
      'Google Gemini',
      'Mistral',
      'Groq',
      'DeepSeek',
      'xAI',
      'Ollama',
      'LM Studio',
      'Other address…',
    ]);
    const group = host.querySelector('optgroup') as HTMLOptGroupElement;
    expect(group.label).toBe('On your own machine');
    expect(Array.from(group.children).map((option) => option.textContent?.trim())).toEqual([
      'Ollama',
      'LM Studio',
    ]);
    expect(providerSelect().value).toBe('');
    expect(addressInput()).toBeNull();
    expect(keyInput()).toBeNull();
    expect(connectButton().disabled).toBe(true);
  });

  it('shows a hosted address and requires a key', () => {
    choose('OpenRouter');

    expect(host.textContent).toContain('https://openrouter.ai/api/v1');
    expect(host.textContent).toContain('Stored encrypted and never shown again.');
    expect(addressInput()).toBeNull();
    expect(keyInput()?.getAttribute('autocomplete')).toBe('off');
    expect(connectButton().disabled).toBe(true);

    type(keyInput(), '   ');
    expect(connectButton().disabled).toBe(true);

    type(keyInput(), ' sk-1 ');
    connectButton().click();

    expect(ai.add).toHaveBeenCalledTimes(1);
    expect(ai.add).toHaveBeenCalledWith(
      { name: null, baseUrl: 'https://openrouter.ai/api/v1', apiKey: 'sk-1' },
      expect.any(Function),
    );
  });

  it('prefills a local address and asks for no key', () => {
    choose('Ollama');

    expect(addressInput()?.value).toBe('http://localhost:11434/v1');
    expect(host.textContent).toContain('replace localhost with host.docker.internal.');
    expect(host.textContent).toContain('Leave it empty if the server needs no key.');
    expect(connectButton().disabled).toBe(false);

    type(addressInput(), ' http://host.docker.internal:11434/v1 ');
    connectButton().click();

    expect(ai.add).toHaveBeenCalledWith(
      { name: null, baseUrl: 'http://host.docker.internal:11434/v1', apiKey: '' },
      expect.any(Function),
    );
  });

  it('takes any address', () => {
    choose('Other address…');

    expect(addressInput()?.value).toBe('');
    expect(host.textContent).toContain('The full address of an OpenAI-compatible API');
    expect(connectButton().disabled).toBe(true);
    type(addressInput(), '   ');
    expect(connectButton().disabled).toBe(true);

    type(addressInput(), 'api.typesafe.ai/v1');
    expect(connectButton().disabled).toBe(false);
    expect(host.querySelector('form')?.noValidate).toBe(true);
    connectButton().click();

    expect(ai.add).toHaveBeenCalledWith(
      { name: null, baseUrl: 'api.typesafe.ai/v1', apiKey: '' },
      expect.any(Function),
    );
  });

  it('resets the address but keeps the key when the provider changes', () => {
    choose('Ollama');
    type(addressInput(), 'http://192.168.1.150:11434/v1');
    type(keyInput(), 'sk-1');

    choose('LM Studio');
    expect(addressInput()?.value).toBe('http://localhost:1234/v1');
    expect(keyInput()?.value).toBe('sk-1');

    choose('Other address…');
    expect(addressInput()?.value).toBe('');
    expect(keyInput()?.value).toBe('sk-1');

    choose('Ollama');
    expect(addressInput()?.value).toBe('http://localhost:11434/v1');
  });

  it('keeps what was typed when the provider refuses', () => {
    choose('LM Studio');
    type(addressInput(), 'http://192.168.1.150:1234/v1');
    type(keyInput(), 'sk-1');
    connectButton().click();

    ai.failure.set(refusedKey);
    fixture.detectChanges();

    expect(host.querySelector('form app-error-banner')?.textContent).toContain(
      'The provider refused the key.',
    );
    expect(providerSelect().selectedOptions[0].text.trim()).toBe('LM Studio');
    expect(addressInput()?.value).toBe('http://192.168.1.150:1234/v1');
    expect(keyInput()?.value).toBe('sk-1');
  });

  it('drops the refusal once another provider is chosen, not while the fields are corrected', () => {
    choose('LM Studio');
    ai.failure.set(refusedKey);
    fixture.detectChanges();

    type(addressInput(), 'http://192.168.1.150:1234/v1');
    type(keyInput(), 'sk-2');
    expect(host.querySelector('app-error-banner')).not.toBeNull();

    choose('OpenRouter');
    expect(host.querySelector('app-error-banner')).toBeNull();
    expect(keyInput()?.value).toBe('sk-2');
  });

  it('keeps the failure of a row when another provider is chosen', () => {
    const failedRow: ScopedAiFailure = { ...refusedKey, scope: { action: 'row', configId: 1 } };
    ai.failure.set(failedRow);

    choose('OpenRouter');

    expect(ai.failure()).toBe(failedRow);
  });

  it('leaves a failure of a row to the row', () => {
    ai.failure.set({ ...refusedKey, scope: { action: 'row', configId: 1 } });
    fixture.detectChanges();

    expect(host.querySelector('app-error-banner')).toBeNull();
  });

  it('clears the key and reports the connection on success', () => {
    const connected = jest.fn();
    fixture.componentInstance.connected.subscribe(connected);
    choose('OpenRouter');
    type(keyInput(), 'sk-1');
    connectButton().click();

    ai.add.mock.calls[0][1](5);
    fixture.detectChanges();

    expect(connected).toHaveBeenCalledWith(5);
    expect(keyInput()?.value).toBe('');
  });

  it('connects on Enter, but not with a field missing or twice', () => {
    choose('OpenRouter');
    expect(connectButton().type).toBe('submit');
    submitForm();
    expect(ai.add).not.toHaveBeenCalled();

    type(keyInput(), 'sk-1');
    submitForm();
    expect(ai.add).toHaveBeenCalledTimes(1);

    ai.busy.set(true);
    fixture.detectChanges();
    submitForm();
    expect(ai.add).toHaveBeenCalledTimes(1);
    expect(connectButton().disabled).toBe(true);
    expect(connectButton().querySelector('app-spinner')).not.toBeNull();
    expect(cancelButton().disabled).toBe(true);
  });

  it('takes its failure along when it is cancelled', () => {
    const dismissed = jest.fn();
    fixture.componentInstance.dismiss.subscribe(dismissed);
    ai.failure.set(refusedKey);
    fixture.detectChanges();

    cancelButton().click();

    expect(dismissed).toHaveBeenCalledTimes(1);
    expect(ai.failure()).toBeNull();
  });
});
