import { Dialog } from '@angular/cdk/dialog';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { aiConfig, usableAiConfig } from '../../../testing/ai-config-testing';
import { modelListStub, offeredModel, refusedSwitch } from '../../../testing/model-list-stub';
import { recommendationState } from '../../../testing/recommendation-settings';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { AiSectionComponent } from './ai-section.component';
import { AiConfig, AiDraft, AiSettingsService } from './ai-settings.service';

const openRouter = { baseUrl: 'https://openrouter.ai/api/v1', apiKeyHint: '8d37' };
const openAi = { baseUrl: 'https://api.openai.com/v1', apiKeyHint: '4f2a' };
const inUse = usableAiConfig({ ...openRouter, id: 1, model: 'acme/chat-1', active: true });
const added = usableAiConfig({ ...openRouter, id: 2, model: 'acme/new' });
const third = usableAiConfig({ ...openAi, id: 3, model: 'acme/chat-3' });
const unfinished = aiConfig({ ...openAi, id: 7 });

function aiSettingsStub() {
  const configs = signal<readonly AiConfig[]>([]);
  const activeConfig = computed(() => configs().find((config) => config.active));

  return {
    ...modelListStub(),
    configs,
    activeConfig,
    activeReady: computed(() => activeConfig()?.ready ?? false),
    loaded: signal(false),
    load: jest.fn<void, [() => void]>(),
    add: jest.fn<void, [AiDraft, (id: number) => void]>(),
  };
}

describe('AiSectionComponent', () => {
  let ai: ReturnType<typeof aiSettingsStub>;
  let http: HttpTestingController;
  let fixture: ComponentFixture<AiSectionComponent>;
  let host: HTMLElement;
  const dialog = { open: jest.fn() };

  beforeEach(() => {
    ai = aiSettingsStub();
    dialog.open.mockReset();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: Dialog, useValue: dialog },
      ],
    }).overrideComponent(AiSectionComponent, {
      set: { providers: [{ provide: AiSettingsService, useValue: ai }] },
    });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(AiSectionComponent);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
    fixture.detectChanges();
  });

  afterEach(() => {
    host.remove();
    localStorage.clear();
    http.verify();
  });

  /** Renders, and answers what the diagnostics ask for once a model is in use. */
  function render(): void {
    fixture.detectChanges();
    http
      .match('/api/me/ai/recommendations')
      .forEach((request) => request.flush(recommendationState()));
    http
      .match('/api/recommendations/runs/debug-log')
      .forEach((request) => request.flush({ run: null, runs: [], entries: [] }));
    http
      .match((request) => request.url === '/api/recommendations/runs/history')
      .forEach((request) =>
        request.flush({ totalCostNanoCredits: null, months: [], latest: null }),
      );
    fixture.detectChanges();
  }

  function finishLoading(...configs: AiConfig[]): void {
    ai.configs.set(configs);
    ai.loaded.set(true);
    ai.load.mock.calls[0][0]();
    render();
  }

  function change(...configs: AiConfig[]): void {
    ai.configs.set(configs);
    render();
  }

  function press(selector: string): void {
    const pressed = host.querySelector(selector) as HTMLElement;
    pressed.focus();
    pressed.click();
    render();
  }

  const textOf = (selector: string): string | undefined =>
    host.querySelector(selector)?.textContent?.replace(/\s+/g, ' ').trim();
  const statusTitle = (): string | undefined => textOf('app-ai-status .title');
  const statusRow = (): HTMLElement | null => host.querySelector('app-ai-status [role="status"]');
  const currentStep = (): string | undefined => textOf('app-ai-setup-guide [aria-current="step"]');
  const guide = (): HTMLElement | null => host.querySelector('app-ai-setup-guide');
  const blocks = (): HTMLElement[] => Array.from(host.querySelectorAll('app-ai-provider-block'));
  const banner = (): string | undefined => textOf('.added .added-text');

  function connectProvider(row: AiConfig): void {
    const select = host.querySelector('app-ai-provider-form select') as HTMLSelectElement;
    select.value = 'openai';
    select.dispatchEvent(new Event('change'));
    render();
    const key = host.querySelector('input[type=password]') as HTMLInputElement;
    key.value = 'sk-1';
    key.dispatchEvent(new Event('input'));
    render();
    press('.connect button');

    ai.configs.update((configs) => [...configs, row]);
    ai.models.set([offeredModel('acme/new')]);
    ai.add.mock.calls[0][1](row.id);
    render();
  }

  function chooseModel(): void {
    press('app-ai-setup-guide app-searchable-select .trigger');
    press('app-ai-setup-guide [role="option"]');
    press('.save-model button');
  }

  /** The server's answer to the pick made in the guide. */
  function answerChoice(chosen: AiConfig): void {
    ai.configs.update((configs) =>
      configs.map((config) => (config.id === chosen.id ? chosen : config)),
    );
    ai.chooseModel.mock.calls[0][2](chosen);
    render();
  }

  /** Adds `added` from the block of the model in use. */
  function addModel(): void {
    ai.picking.set({ purpose: 'add', configId: inUse.id });
    ai.models.set([offeredModel('acme/new')]);
    render();
    press('app-ai-provider-block app-searchable-select .trigger');
    press('app-ai-provider-block [role="option"]');
    press('.save-model button');

    ai.configs.update((configs) => [...configs, added]);
    ai.picking.set(null);
    ai.addModel.mock.calls[0][2](added);
    render();
  }

  describe('before the list is here', () => {
    it('shows nothing but a load failure', () => {
      expect(ai.load).toHaveBeenCalledTimes(1);
      expect(host.querySelector('app-ai-status')).toBeNull();
      expect(host.querySelector('app-ai-explanation')).toBeNull();
      expect(host.querySelector('button')).toBeNull();
      expect(host.textContent).not.toContain('AI is off');

      ai.failure.set({
        scope: { action: 'load' },
        failure: { kind: 'unknown', detail: null, fieldErrors: [] },
      });
      render();

      expect(textOf('app-error-banner')).toBe('Something went wrong. Try again.');
      expect(host.querySelector('app-ai-status')).toBeNull();
      expect(host.querySelector('button')).toBeNull();
    });
  });

  it('lists one block per provider and one foot button', () => {
    finishLoading(inUse, third, added);

    expect(blocks().map((block) => block.querySelector('h3')?.textContent?.trim())).toEqual([
      'OpenRouter',
      'OpenAI',
    ]);
    expect(host.querySelectorAll('.foot')).toHaveLength(1);
    expect(textOf('.foot')).toBe('Connect another provider');
    expect(host.querySelector('app-ai-explanation')).not.toBeNull();
  });

  it('offers no further provider before the first', () => {
    finishLoading();

    expect(statusTitle()).toBe('AI is off');
    expect(blocks()).toHaveLength(0);
    expect(host.querySelector('.foot')).toBeNull();
  });

  describe('the guide', () => {
    it('opens from the status row and hands the focus back on Cancel', () => {
      finishLoading();

      press('app-ai-status button');
      expect(currentStep()).toContain('Provider and key');
      expect(blocks()).toHaveLength(0);
      expect(host.querySelector('.foot')).toBeNull();
      expect(statusRow()).toBeNull();
      expect(document.activeElement?.textContent).toContain('Provider and key');

      press('.cancel button');
      expect(guide()).toBeNull();
      expect(statusTitle()).toBe('AI is off');
      expect(document.activeElement).toBe(statusRow());
    });

    it('opens for a further provider in place of the blocks, without an open picker', () => {
      finishLoading(inUse);

      press('.foot button');

      expect(currentStep()).toContain('Provider and key');
      expect(blocks()).toHaveLength(0);
      expect(host.querySelector('.foot')).toBeNull();
      expect(ai.stopPicking).toHaveBeenCalledTimes(1);
    });

    it('waits with a further provider while a request runs', () => {
      finishLoading(inUse);
      ai.busy.set(true);
      render();

      expect((host.querySelector('.foot button') as HTMLButtonElement).disabled).toBe(true);
    });

    it('goes on to the model after connecting, and closes once AI is on', () => {
      finishLoading();
      press('app-ai-status button');

      connectProvider(unfinished);
      expect(currentStep()).toContain('Model');
      expect(textOf('app-ai-setup-guide .intro')).toContain('OpenAI offers 1 model.');
      expect(ai.loadModels).not.toHaveBeenCalled();

      chooseModel();
      expect(ai.chooseModel).toHaveBeenCalledWith(7, 'acme/new', expect.any(Function));
      answerChoice({ ...unfinished, model: 'acme/new', ready: true, active: true });

      expect(guide()).toBeNull();
      expect(banner()).toBeUndefined();
      expect(statusTitle()).toBe('AI is on');
      expect(document.activeElement).toBe(statusRow());
    });

    it('opens the open step by itself, once', () => {
      finishLoading(unfinished, { ...unfinished, id: 8 });

      expect(ai.loadModels).toHaveBeenCalledTimes(1);
      expect(ai.loadModels).toHaveBeenCalledWith(7);
      expect(currentStep()).toContain('Model');

      press('.cancel-picker button');
      expect(ai.stopPicking).toHaveBeenCalledTimes(1);
      expect(guide()).toBeNull();
      expect(blocks()).toHaveLength(1);
      expect(statusTitle()).toBe('AI is not ready yet');

      change(unfinished);
      expect(guide()).toBeNull();
      expect(ai.loadModels).toHaveBeenCalledTimes(1);
    });

    it.each([
      ['a model is in use', inUse],
      ['a model could be selected', { ...inUse, active: false }],
    ])('stays closed on a visit while %s', (_state, finished) => {
      finishLoading(unfinished, finished);

      expect(guide()).toBeNull();
      expect(ai.loadModels).not.toHaveBeenCalled();
    });

    it.each([
      ['the status row', [unfinished], 'app-ai-status button'],
      ['a block', [inUse, unfinished], '.choose-model button'],
    ])('finishes a row on request from %s', (_opener, configs, opener) => {
      finishLoading(...configs);
      if (guide()) press('.cancel-picker button');
      ai.loadModels.mockClear();

      press(opener);

      expect(ai.loadModels).toHaveBeenCalledTimes(1);
      expect(ai.loadModels).toHaveBeenCalledWith(7);
      expect(currentStep()).toContain('Model');
      expect(blocks()).toHaveLength(0);
    });
  });

  describe('after adding a model beside the one in use', () => {
    it('says what changed, and switches on request', () => {
      finishLoading(inUse);
      addModel();

      expect(banner()).toBe('acme/new is added. AI still uses acme/chat-1.');
      expect(host.querySelector('.added')?.getAttribute('role')).toBe('status');

      press('.added .switch button');
      expect(ai.activate).toHaveBeenCalledWith(2);
      expect(banner()).toBeDefined();

      change({ ...inUse, active: false }, { ...added, active: true });
      expect(banner()).toBeUndefined();
      expect(document.activeElement).toBe(statusRow());
    });

    it('says so after the guide as well', () => {
      finishLoading(inUse, unfinished);
      press('.choose-model button');
      ai.models.set([offeredModel('acme/new')]);
      render();

      chooseModel();
      answerChoice({ ...unfinished, model: 'acme/new', ready: true });

      expect(guide()).toBeNull();
      expect(banner()).toBe('acme/new is added. AI still uses acme/chat-1.');
      expect(document.activeElement).toBe(host.querySelector('.added-text'));
    });

    it('announces it through a region that was there before, and brings it into view', () => {
      finishLoading(inUse);
      const region = host.querySelector('.added');

      addModel();

      expect(host.querySelector('.added')).toBe(region);
      expect(document.activeElement).toBe(host.querySelector('.added-text'));
    });

    it('keeps the model in use on Keep', () => {
      finishLoading(inUse);
      addModel();

      press('.added .keep button');

      expect(banner()).toBeUndefined();
      expect(ai.activate).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(statusRow());
    });

    it.each([
      ['the added model', [inUse, third]],
      ['the model in use', [added, third]],
    ])('goes for good when %s is deleted', (_deleted, remaining) => {
      finishLoading(inUse, third);
      addModel();

      change(...remaining);
      expect(banner()).toBeUndefined();

      change(...remaining.map((config) => ({ ...config, active: config.id === third.id })));
      expect(banner()).toBeUndefined();
    });

    it('does not return when the reader switches back', () => {
      finishLoading(inUse);
      addModel();

      change({ ...inUse, active: false }, { ...added, active: true });
      change(inUse, added);

      expect(banner()).toBeUndefined();
    });

    it('waits with the switch while a request runs, and stays when it is refused', () => {
      finishLoading(inUse);
      addModel();
      ai.busy.set(true);
      render();
      expect((host.querySelector('.added .switch button') as HTMLButtonElement).disabled).toBe(
        true,
      );

      ai.busy.set(false);
      ai.failure.set(refusedSwitch(2));
      render();
      expect(banner()).toBeDefined();
      expect(textOf('app-ai-provider-block app-error-banner')).toContain(
        'The provider refused the model.',
      );
    });
  });

  describe('after a delete', () => {
    beforeEach(() => dialog.open.mockReturnValue({ closed: of('confirmed') }));

    it('asks for a pick after deleting the model in use', () => {
      finishLoading(inUse, added);
      press('app-ai-model-row .chevron');
      press('app-ai-model-row .delete button');
      expect(ai.remove).toHaveBeenCalledWith(1);

      change(added);
      expect(statusTitle()).toBe('No model is in use');
      expect(document.activeElement).toBe(statusRow());

      change();
      expect(statusTitle()).toBe('AI is off');
    });

    it('leaves the focus where the reader put it', () => {
      finishLoading(inUse, added);
      const foot = host.querySelector('.foot button') as HTMLElement;
      foot.focus();

      change(inUse);

      expect(document.activeElement).toBe(foot);
    });
  });

  it('leaves the focus alone when the list arrives', () => {
    finishLoading(inUse, added);

    expect(document.activeElement).toBe(document.body);
  });

  describe('the diagnostics', () => {
    it('show, without summaries or Trending stories, once a model is in use', () => {
      finishLoading(inUse);

      const order = [
        'app-ai-status',
        'app-recommendation-debug-toggle',
        'app-recommendation-run-history',
        'app-recommendation-debug-log',
        'app-ai-explanation',
      ].map((selector) => host.querySelector(selector) as HTMLElement);
      order.forEach((element) => expect(element).not.toBeNull());
      order.slice(1).forEach((element, index) => {
        expect(
          order[index].compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
      });
      expect(host.querySelector('app-summaries-section')).toBeNull();
      expect(host.querySelector('app-stories-section')).toBeNull();
      expect(host.querySelector('app-profile-section')).toBeNull();
      expect(host.querySelector('app-recommendation-settings-card')).toBeNull();
    });

    it('stay away and fetch nothing while no model is in use', () => {
      ai.configs.set([added]);
      ai.loaded.set(true);
      fixture.detectChanges();

      expect(host.querySelector('app-recommendation-debug-toggle')).toBeNull();
      expect(host.querySelector('app-recommendation-run-history')).toBeNull();
      expect(host.querySelector('app-recommendation-debug-log')).toBeNull();
      http.verify();
    });
  });
});
