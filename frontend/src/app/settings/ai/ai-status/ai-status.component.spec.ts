import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { aiConfig, usableAiConfig } from '../../../../testing/ai-config-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { AiStatusComponent } from './ai-status.component';

const openRouter = { baseUrl: 'https://openrouter.ai/api/v1' };
const inUse = usableAiConfig({ ...openRouter, id: 1, model: 'acme/chat-1', active: true });
const spare = usableAiConfig({ ...openRouter, id: 2, model: 'acme/chat-2' });
const unfinished = aiConfig({ ...openRouter, id: 7 });

describe('AiStatusComponent', () => {
  const configs = signal<readonly AiConfig[]>([]);
  const ai = {
    configs,
    activeConfig: computed(() => configs().find((config) => config.active)),
    busy: signal(false),
  };
  let fixture: ComponentFixture<AiStatusComponent>;
  let host: HTMLElement;

  beforeEach(() => {
    ai.configs.set([]);
    ai.busy.set(false);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AiSettingsService, useValue: ai }],
    });
    fixture = TestBed.createComponent(AiStatusComponent);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
    fixture.detectChanges();
  });

  afterEach(() => host.remove());

  function show(...configs: AiConfig[]): void {
    ai.configs.set(configs);
    fixture.detectChanges();
  }

  const textOf = (selector: string): string | undefined =>
    host.querySelector(selector)?.textContent?.replace(/\s+/g, ' ').trim();
  const button = (): HTMLButtonElement | null => host.querySelector('button');

  it('says that AI is off and spells out both steps while nothing is connected', () => {
    const connect = jest.fn();
    fixture.componentInstance.connect.subscribe(connect);

    expect(textOf('.title')).toBe('AI is off');
    expect(textOf('.text')).toBe('No provider is connected yet.');
    expect(Array.from(host.querySelectorAll('ol > li')).map((step) => step.textContent)).toEqual([
      'Connect a provider: choose it and enter your key.',
      'Choose the model that does the work.',
    ]);
    expect(button()?.textContent?.trim()).toBe('Connect a provider');

    button()?.click();
    expect(connect).toHaveBeenCalledTimes(1);
  });

  it('names the provider that still needs a model', () => {
    const finish = jest.fn();
    fixture.componentInstance.finish.subscribe(finish);
    show(unfinished);

    expect(textOf('.title')).toBe('AI is not ready yet');
    expect(textOf('.text')).toBe('OpenRouter is connected, but no model is chosen.');
    expect(host.querySelector('ol')).toBeNull();
    expect(button()?.textContent?.trim()).toBe('Choose a model');

    button()?.click();
    expect(finish).toHaveBeenCalledWith(7);
  });

  it('waits with the model while another request runs', () => {
    show(unfinished);
    ai.busy.set(true);
    fixture.detectChanges();

    expect(button()?.disabled).toBe(true);
  });

  it('asks for a pick when no model is in use', () => {
    show({ ...inUse, active: false }, spare);

    expect(textOf('.title')).toBe('No model is in use');
    expect(textOf('.text')).toBe('Select one below.');
    expect(button()).toBeNull();
  });

  it('names the model in use, and how to switch once there is another', () => {
    show(inUse, unfinished);
    expect(textOf('.title')).toBe('AI is on');
    expect(textOf('.text')).toBe('Using acme/chat-1 from OpenRouter.');
    expect(button()).toBeNull();

    show(inUse, spare);
    expect(textOf('.text')).toBe(
      'Using acme/chat-1 from OpenRouter. Select another model below to switch.',
    );
  });

  it('announces a change through one region that outlives it, and takes the focus', () => {
    const region = host.querySelector('[role="status"]') as HTMLElement;
    show(inUse);
    expect(host.querySelector('[role="status"]')).toBe(region);
    expect(region.textContent).toContain('AI is on');

    fixture.componentInstance.focus();
    expect(document.activeElement).toBe(region);
  });
});
