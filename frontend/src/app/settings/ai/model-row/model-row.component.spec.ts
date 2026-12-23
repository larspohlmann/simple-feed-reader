import { Dialog } from '@angular/cdk/dialog';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';
import { aiConfig, offeredModel, usableAiConfig } from '../../../../testing/ai-config-testing';
import { failedModelRow, modelListStub, refusedSwitch } from '../../../../testing/model-list-stub';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ConfirmData } from '../../../shared/confirm-dialog/confirm-dialog.component';
import { AiProvider } from '../ai-providers';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ModelRowComponent } from './model-row.component';

const chat = usableAiConfig({ id: 7, model: 'acme/chat-1' });
const sibling = usableAiConfig({ id: 8, model: 'acme/chat-2' });

describe('ModelRowComponent', () => {
  let ai: ReturnType<typeof modelListStub>;
  let fixture: ComponentFixture<ModelRowComponent>;
  let host: HTMLElement;
  const dialog = { open: jest.fn() };

  beforeEach(() => {
    ai = modelListStub();
    dialog.open.mockReset();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: AiSettingsService, useValue: ai },
        { provide: Dialog, useValue: dialog },
      ],
    });
    fixture = TestBed.createComponent(ModelRowComponent);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
  });

  afterEach(() => host.remove());

  function show(over: Partial<AiConfig> = {}, provider: Partial<AiProvider> = {}): void {
    const config = { ...chat, ...over };
    fixture.componentRef.setInput('config', config);
    fixture.componentRef.setInput('provider', {
      key: 'openrouter',
      label: 'OpenRouter',
      apiKeyHint: '8d37',
      models: [config, sibling],
      spares: [],
      ...provider,
    });
    fixture.detectChanges();
  }

  const showAlone = (over: Partial<AiConfig> = {}, provider: Partial<AiProvider> = {}): void =>
    show(over, { models: [{ ...chat, ...over }], ...provider });

  const radio = (): HTMLInputElement =>
    host.querySelector('input[type=radio][name="ai-model-in-use"]') as HTMLInputElement;
  const chevron = (): HTMLButtonElement =>
    host.querySelector('button[aria-expanded][aria-label^="Settings for"]') as HTMLButtonElement;
  const banner = (): Element | null => host.querySelector('app-error-banner');
  const badges = (): (string | undefined)[] =>
    Array.from(host.querySelectorAll('.badge')).map((badge) => badge.textContent?.trim());
  const button = (label: string): HTMLButtonElement | undefined =>
    Array.from(host.querySelectorAll('button')).find((each) => each.textContent?.trim() === label);
  const picker = (): ModelPickerComponent | undefined =>
    fixture.debugElement.query(By.directive(ModelPickerComponent))?.componentInstance;

  function press(label: string): void {
    const pressed = button(label);
    if (!pressed) throw new Error(`There is no button "${label}".`);
    pressed.focus();
    pressed.click();
    fixture.detectChanges();
  }

  function open(): void {
    chevron().click();
    fixture.detectChanges();
  }

  function startPicking(): void {
    ai.picking.set({ purpose: 'choose', configId: 7 });
    ai.models.set([offeredModel('acme/chat-3')]);
    fixture.detectChanges();
  }

  it('is a radio of one shared group', () => {
    show();
    expect(radio().checked).toBe(false);
    expect(radio().labels?.[0].textContent).toContain('acme/chat-1');
    expect(badges()).toEqual([]);
    expect(host.querySelector('.nickname')).toBeNull();

    show({ active: true, kind: 'scoring', name: 'Jev' });
    expect(radio().checked).toBe(true);
    expect(badges()).toEqual(['Scoring model', 'In use']);
    expect(host.querySelector('.nickname')?.textContent).toContain('Jev');
  });

  it('switches on a click', () => {
    show();
    radio().click();
    expect(ai.activate).toHaveBeenCalledWith(7);

    ai.activate.mockClear();
    ai.busy.set(true);
    fixture.detectChanges();
    radio().click();
    expect(ai.activate).not.toHaveBeenCalled();

    ai.busy.set(false);
    show({ active: true });
    radio().click();
    expect(ai.activate).not.toHaveBeenCalled();
  });

  it('switches on a click anywhere on its label', () => {
    show();

    radio().labels?.[0].click();

    expect(ai.activate).toHaveBeenCalledTimes(1);
  });

  it('keeps the radio on the model in use until the server agrees', () => {
    show();
    radio().focus();
    radio().click();
    expect(radio().checked).toBe(false);

    ai.switchingTo.set(7);
    ai.busy.set(true);
    fixture.detectChanges();

    expect(radio().checked).toBe(false);
    expect(host.querySelector('[role="status"]')?.textContent?.trim()).toBe(
      'Checking with OpenRouter…',
    );
    expect(host.querySelector('.mark app-spinner')).not.toBeNull();
    expect(host.contains(document.activeElement)).toBe(true);

    ai.switchingTo.set(null);
    ai.busy.set(false);
    show({ active: true });
    expect(radio().checked).toBe(true);
    expect(host.querySelector('.mark app-spinner')).toBeNull();
    expect(host.querySelector('[role="status"]')?.textContent).toBe('');
  });

  it('leaves the check of another row to that row', () => {
    show();
    ai.switchingTo.set(8);
    fixture.detectChanges();

    expect(host.querySelector('app-spinner')).toBeNull();
  });

  describe('arrow keys', () => {
    let neighbours: HTMLInputElement[];

    beforeEach(() => {
      show();
      neighbours = [false, true, false].map((disabled) => {
        const neighbour = document.createElement('input');
        Object.assign(neighbour, { type: 'radio', name: 'ai-model-in-use', disabled });
        document.body.appendChild(neighbour);
        return neighbour;
      });
      radio().focus();
    });

    afterEach(() => neighbours.forEach((neighbour) => neighbour.remove()));

    function pressKey(key: string, modifiers: KeyboardEventInit = {}): KeyboardEvent {
      const event = new KeyboardEvent('keydown', { key, cancelable: true, ...modifiers });
      radio().dispatchEvent(event);
      return event;
    }

    it.each([
      ['ArrowDown', 0],
      ['ArrowRight', 0],
      ['ArrowUp', 2],
      ['ArrowLeft', 2],
    ])('%s only moves the focus, past disabled radios and round the ends', (key, target) => {
      const event = pressKey(key);

      expect(document.activeElement).toBe(neighbours[target]);
      expect(event.defaultPrevented).toBe(true);
      expect(ai.activate).not.toHaveBeenCalled();
    });

    it('comes round to the first radio from the last', () => {
      neighbours.forEach((neighbour) => document.body.prepend(neighbour));

      pressKey('ArrowDown');

      expect(document.activeElement).toBe(neighbours[2]);
    });

    it('leaves other keys and shortcuts to the browser', () => {
      expect(pressKey(' ').defaultPrevented).toBe(false);
      expect(pressKey('Tab').defaultPrevented).toBe(false);
      expect(pressKey('ArrowLeft', { altKey: true }).defaultPrevented).toBe(false);
      expect(document.activeElement).toBe(radio());
    });
  });

  it('says that it takes no switch while a write runs, and stays reachable', () => {
    show();
    expect(radio().getAttribute('aria-disabled')).toBe('false');

    ai.busy.set(true);
    fixture.detectChanges();

    expect(radio().getAttribute('aria-disabled')).toBe('true');
    expect(radio().disabled).toBe(false);
  });

  it('shows a refused switch with a way out', () => {
    show();
    ai.failure.set(refusedSwitch(8));
    fixture.detectChanges();
    expect(banner()).toBeNull();

    ai.failure.set(refusedSwitch(7));
    fixture.detectChanges();
    expect(banner()?.textContent).toContain('The provider refused the model.');
    expect(chevron().getAttribute('aria-expanded')).toBe('false');

    press('Change model');

    expect(ai.loadModels).toHaveBeenCalledWith(7);
    expect(chevron().getAttribute('aria-expanded')).toBe('true');
  });

  it('takes the focus after a refused switch only when nothing else has it', () => {
    show();
    chevron().focus();
    ai.failure.set(refusedSwitch(7));
    fixture.detectChanges();
    expect(document.activeElement).toBe(chevron());

    ai.failure.set(null);
    fixture.detectChanges();
    chevron().blur();
    ai.failure.set(refusedSwitch(8));
    fixture.detectChanges();
    expect(document.activeElement).toBe(document.body);

    ai.failure.set(refusedSwitch(7));
    fixture.detectChanges();
    expect(document.activeElement).toBe(radio());
  });

  it('offers one "Change model" when a switch is refused in the opened row', () => {
    show();
    open();
    ai.failure.set(refusedSwitch(7));
    fixture.detectChanges();

    expect(banner()?.textContent).toContain('The provider refused the model.');
    expect(banner()?.querySelector('button')).toBeNull();
    expect(button('Change model')).toBeDefined();
  });

  it('shows a refused switch beside an open picker, not in it', () => {
    show();
    startPicking();
    ai.failure.set(refusedSwitch(7));
    fixture.detectChanges();

    expect(host.querySelectorAll('app-error-banner')).toHaveLength(1);
    expect(host.querySelector('app-ai-model-picker app-error-banner')).toBeNull();
  });

  it('offers no other model when another write of the row fails', () => {
    show();
    ai.failure.set(failedModelRow(8));
    fixture.detectChanges();
    expect(banner()).toBeNull();

    ai.failure.set(failedModelRow(7));
    fixture.detectChanges();

    expect(banner()?.textContent).toContain('The provider refused the model.');
    expect(banner()?.querySelector('button')).toBeNull();
  });

  it('opens its settings with the chevron', () => {
    show();
    expect(chevron().getAttribute('aria-label')).toBe('Settings for acme/chat-1');
    expect(chevron().getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('app-ai-model-tuning')).toBeNull();

    open();

    expect(chevron().getAttribute('aria-expanded')).toBe('true');
    const settings = document.getElementById(chevron().getAttribute('aria-controls') ?? '');
    expect(settings?.querySelector('app-ai-model-tuning')).not.toBeNull();
    expect(settings?.getAttribute('role')).toBe('group');
    expect(settings?.getAttribute('aria-label')).toBe('Settings for acme/chat-1');
    expect(['Change model', 'Rename', 'Delete'].map((label) => !!button(label))).toEqual([
      true,
      true,
      true,
    ]);
    expect(ai.activate).not.toHaveBeenCalled();

    open();
    expect(host.querySelector('app-ai-model-tuning')).toBeNull();
  });

  it('changes the model in the row', () => {
    show({ kind: 'scoring' });
    startPicking();
    expect(picker()?.provider()).toBe('OpenRouter');
    expect(picker()?.inputId()).toBe('ai-model-7');
    expect(picker()?.groupLabel()).toBe('Change model');
    expect(picker()?.currentKind()).toBe('scoring');
    expect(button('Change model')).toBeUndefined();

    picker()?.chosenModel.set('acme/chat-3');
    fixture.detectChanges();
    press('Save model');
    expect(ai.chooseModel).toHaveBeenCalledWith(7, 'acme/chat-3');

    press('Cancel');
    expect(ai.stopPicking).toHaveBeenCalledTimes(1);
  });

  it('shows a failed list once, in the picker, and asks again', () => {
    show();
    ai.picking.set({ purpose: 'choose', configId: 7 });
    ai.failure.set(failedModelRow(7));
    fixture.detectChanges();

    expect(host.querySelectorAll('app-error-banner')).toHaveLength(1);
    expect(host.querySelector('app-ai-model-picker app-error-banner')).not.toBeNull();

    press('Try again');
    expect(ai.loadModels).toHaveBeenCalledWith(7);
  });

  it('opens no picker for a model added from it', () => {
    show();
    ai.picking.set({ purpose: 'add', configId: 7 });
    fixture.detectChanges();

    expect(picker()).toBeUndefined();
  });

  it('takes an open picker along when it is closed', () => {
    show();
    open();
    startPicking();

    chevron().click();

    expect(ai.stopPicking).toHaveBeenCalledTimes(1);
  });

  it('moves the focus into the picker and back to the row', () => {
    show();
    open();
    button('Change model')?.focus();
    startPicking();
    expect(document.activeElement).toBe(host.querySelector('.model-picker'));

    ai.picking.set(null);
    fixture.detectChanges();
    expect(document.activeElement).toBe(chevron());
  });

  it('leaves the focus where the reader put it when the picker closes', () => {
    show();
    open();
    startPicking();
    radio().focus();

    ai.picking.set(null);
    fixture.detectChanges();

    expect(document.activeElement).toBe(radio());
  });

  describe('renaming', () => {
    const nameInput = (): HTMLInputElement =>
      host.querySelector('input[type="text"]') as HTMLInputElement;

    function startRename(): void {
      show({ name: 'Old name' });
      open();
      press('Rename');
    }

    function type(name: string): void {
      nameInput().value = name;
      nameInput().dispatchEvent(new Event('input'));
      fixture.detectChanges();
    }

    it('saves the new name', () => {
      startRename();
      expect(nameInput().value).toBe('Old name');
      expect(document.activeElement).toBe(nameInput());

      type(' New name ');
      press('Save name');

      expect(ai.rename).toHaveBeenCalledWith(7, 'New name');
      expect(nameInput()).toBeNull();
      expect(document.activeElement).toBe(chevron());
    });

    it('sends a null name for a blank value', () => {
      startRename();
      type('   ');
      press('Save name');

      expect(ai.rename).toHaveBeenCalledWith(7, null);
    });

    it('cancels without renaming', () => {
      startRename();
      type('New name');
      press('Cancel');

      expect(ai.rename).not.toHaveBeenCalled();
      expect(nameInput()).toBeNull();
      expect(host.querySelector('.nickname')?.textContent).toContain('Old name');
    });

    it('sends nothing on Enter while another write runs', () => {
      startRename();
      ai.busy.set(true);
      fixture.detectChanges();

      host.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));

      expect(ai.rename).not.toHaveBeenCalled();
    });

    it('forgets a half-typed name when the row is closed', () => {
      startRename();
      open();
      open();

      expect(nameInput()).toBeNull();
    });
  });

  describe('deleting', () => {
    const removal = 'The model and its settings are removed from this list.';
    const inUse = 'It is the model in use, so AI features stop until you select another one.';
    const last = 'It is the last model from OpenRouter, so the stored key is deleted too.';
    const picked = 'Settings pages that picked it go back to the model in use.';

    const askedFor = (): ConfirmData => dialog.open.mock.calls.at(-1)?.[1].data as ConfirmData;

    function answer(outcome: 'confirmed' | 'cancelled'): void {
      dialog.open.mockReturnValue({ closed: of(outcome) });
    }

    it('says what a delete takes along', () => {
      answer('cancelled');
      show();
      open();
      press('Delete');
      expect(askedFor()).toEqual({
        title: 'Delete acme/chat-1?',
        message: `${removal} ${picked}`,
        confirmLabel: 'Delete',
        danger: true,
      });

      show({ active: true });
      press('Delete');
      expect(askedFor().message).toBe(`${removal} ${inUse} ${picked}`);

      showAlone({ active: true });
      press('Delete');
      expect(askedFor().message).toBe(`${removal} ${inUse} ${last} ${picked}`);

      showAlone({}, { apiKeyHint: null });
      press('Delete');
      expect(askedFor().message).toBe(`${removal} ${picked}`);
      expect(ai.remove).not.toHaveBeenCalled();
    });

    it('deletes once confirmed', () => {
      answer('confirmed');
      show();
      open();
      press('Delete');

      expect(ai.remove).toHaveBeenCalledWith(7);
    });

    it('asks before it removes the only, unfinished row of a provider', () => {
      answer('cancelled');
      showAlone({ model: null });
      press('Remove');
      expect(askedFor()).toEqual({
        title: 'Remove OpenRouter?',
        message: 'The provider is removed from this list. Its stored key is deleted too.',
        confirmLabel: 'Remove',
        danger: true,
      });

      showAlone({ model: null }, { apiKeyHint: null });
      press('Remove');
      expect(askedFor().message).toBe('The provider is removed from this list.');
      expect(ai.remove).not.toHaveBeenCalled();

      answer('confirmed');
      press('Remove');
      expect(ai.remove).toHaveBeenCalledWith(7);
    });

    it.each([
      ['the last model', {}, 'Delete'],
      ['the unfinished row', { model: null }, 'Remove'],
    ])("takes the provider's unseen configurations along with %s", (_row, over, label) => {
      answer('confirmed');
      showAlone(over, { spares: [aiConfig({ id: 21 }), aiConfig({ id: 22 })] });
      if (label === 'Delete') open();
      press(label);

      expect(ai.remove.mock.calls).toEqual([[21], [22], [7]]);
    });

    it('leaves the unseen configurations when other models stay', () => {
      answer('confirmed');
      show({}, { spares: [aiConfig({ id: 21 })] });
      open();
      press('Delete');

      expect(ai.remove.mock.calls).toEqual([[7]]);
    });
  });

  it('marks the active model as success on the selected row', () => {
    show({ active: true, kind: 'scoring' });

    const tones = Array.from(host.querySelectorAll('.is-in-use .badge')).map((badge) =>
      Array.from(badge.classList).find((name) => /^app-pill-(success|filled)$/.test(name)),
    );
    expect(tones).toEqual(['app-pill-filled', 'app-pill-success']);
  });

  it('is unfinished without a model', () => {
    const finish = jest.fn();
    fixture.componentInstance.finish.subscribe(finish);
    show({ model: null });

    expect(radio()).toBeNull();
    expect(chevron()).toBeNull();
    expect(host.querySelector('.app-pill-warning')?.textContent?.trim()).toBe(
      'No model chosen yet',
    );

    press('Choose a model');
    expect(finish).toHaveBeenCalledWith(7);
  });

  it('shows what stopped an unfinished row, without a second way to choose', () => {
    show({ model: null });
    ai.failure.set(failedModelRow(7));
    fixture.detectChanges();

    expect(banner()?.textContent).toContain('The provider refused the model.');
    expect(banner()?.querySelector('button')).toBeNull();
  });
});
