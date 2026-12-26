import { Dialog } from '@angular/cdk/dialog';
import { DOWN_ARROW, END, ENTER, ESCAPE, HOME, UP_ARROW } from '@angular/cdk/keycodes';
import { CdkConnectedOverlay, OverlayContainer } from '@angular/cdk/overlay';
import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { START_MENU_POSITIONS, TOOLBAR_MENU_POSITIONS } from '../menu-keys';
import { MenuSelectComponent, MenuSelectOption } from './menu-select.component';

const FRUIT: MenuSelectOption<number>[] = [
  { value: 1, label: 'Apple', symbol: 'nutrition' },
  { value: 2, label: 'Banana', labelGlyph: { icon: 'flag', color: '#c08a3e' } },
  { value: 3, label: 'Cherry' },
];

@Component({
  imports: [MenuSelectComponent],
  template: `<app-menu-select
    ariaLabel="Fruit"
    placeholder="Choose a fruit"
    [options]="options()"
    [align]="align()"
    [createLabel]="createLabel()"
    createNameLabel="Fruit name"
    [creating]="creating()"
    [(createError)]="createError"
    [value]="value()"
    (pick)="value.set($event)"
    (create)="created.push($event)"
  />`,
})
class HostComponent {
  readonly options = signal(FRUIT);
  readonly align = signal<'start' | 'end'>('start');
  readonly value = signal<number | null>(null);
  readonly createLabel = signal<string | null>(null);
  readonly creating = signal(false);
  readonly createError = signal<string | null>(null);
  readonly created: string[] = [];
}

describe('MenuSelectComponent', () => {
  let fixture: ComponentFixture<HostComponent>;

  const host = (): HostComponent => fixture.componentInstance;
  const overlays = (): HTMLElement => TestBed.inject(OverlayContainer).getContainerElement();
  const trigger = (): HTMLButtonElement => fixture.nativeElement.querySelector('button');
  const listbox = (): HTMLElement | null => overlays().querySelector('[role="listbox"]');
  const options = (): HTMLElement[] => Array.from(overlays().querySelectorAll('[role="option"]'));
  const nameField = (): HTMLInputElement | null => overlays().querySelector('input');
  const addButton = (): HTMLButtonElement => overlays().querySelector('.naming button')!;
  const nameOf = (element: Element): string => {
    const clone = element.cloneNode(true) as HTMLElement;
    clone.querySelectorAll('[aria-hidden="true"]').forEach((part) => part.remove());
    return clone.textContent!.trim();
  };
  const focusedName = (): string => nameOf(document.activeElement!);

  function mount(setUp: (host: HostComponent) => void = () => undefined): void {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    fixture = TestBed.createComponent(HostComponent);
    setUp(host());
    fixture.detectChanges();
  }

  function open(): void {
    trigger().click();
    fixture.detectChanges();
  }

  function click(element: HTMLElement): void {
    element.click();
    fixture.detectChanges();
  }

  function press(key: string, keyCode: number): void {
    document.activeElement!.dispatchEvent(
      new KeyboardEvent('keydown', { key, keyCode, bubbles: true, cancelable: true }),
    );
    fixture.detectChanges();
  }

  afterEach(() => {
    jest.useRealTimers();
    TestBed.inject(OverlayContainer).ngOnDestroy();
  });

  describe('the trigger', () => {
    it('tells its name, its value and what it opens', () => {
      mount((component) => component.value.set(3));

      expect(trigger().getAttribute('role')).toBe('combobox');
      expect(trigger().getAttribute('aria-label')).toBe('Fruit');
      expect(trigger().getAttribute('aria-haspopup')).toBe('listbox');
      expect(trigger().getAttribute('aria-expanded')).toBe('false');
      expect(nameOf(trigger())).toBe('Cherry');

      open();

      expect(trigger().getAttribute('aria-expanded')).toBe('true');
      expect(trigger().getAttribute('aria-controls')).toBe(listbox()!.id);
      expect(listbox()!.getAttribute('aria-label')).toBe('Fruit');
    });

    it.each([
      ['nothing is chosen', null],
      ['the value is not among the options', 99],
    ])('shows the placeholder when %s', (_case, value) => {
      mount((component) => component.value.set(value));

      expect(nameOf(trigger())).toBe('Choose a fruit');
      open();
      expect(options().map((option) => option.getAttribute('aria-selected'))).toEqual([
        'false',
        'false',
        'false',
      ]);
    });

    it("shows the chosen option's symbol, or its label glyph", () => {
      mount((component) => component.value.set(1));
      expect(trigger().querySelector('app-icon')!.textContent!.trim()).toBe('nutrition');

      host().value.set(2);
      fixture.detectChanges();

      expect(trigger().querySelector('app-label-glyph app-tag-glyph')).not.toBeNull();
    });

    it.each([
      ['ArrowDown', DOWN_ARROW],
      ['ArrowUp', UP_ARROW],
    ])('opens on %s', (key, keyCode) => {
      mount();
      trigger().focus();
      press(key, keyCode);

      expect(listbox()).not.toBeNull();
    });
  });

  describe('the list', () => {
    it.each([
      ['start', START_MENU_POSITIONS],
      ['end', TOOLBAR_MENU_POSITIONS],
    ] as const)('opens flush with the %s edge of its field', (align, positions) => {
      mount((component) => component.align.set(align));

      const [overlay] = fixture.debugElement.queryAllNodes(By.directive(CdkConnectedOverlay));
      expect(overlay.injector.get(CdkConnectedOverlay).positions).toBe(positions);
    });

    it('names every option and marks the chosen one, which takes the focus', () => {
      mount((component) => component.value.set(2));
      open();

      expect(options().map(nameOf)).toEqual(['Apple', 'Banana', 'Cherry']);
      expect(options().map((option) => option.getAttribute('aria-selected'))).toEqual([
        'false',
        'true',
        'false',
      ]);
      expect(focusedName()).toBe('Banana');
    });

    it('takes a click, closes and gives the focus back to the trigger', () => {
      mount();
      open();
      click(options()[1]);

      expect(host().value()).toBe(2);
      expect(listbox()).toBeNull();
      expect(document.activeElement).toBe(trigger());
    });

    it('closes when the chosen option is taken again', () => {
      mount((component) => component.value.set(2));
      open();
      click(options()[1]);

      expect(host().value()).toBe(2);
      expect(listbox()).toBeNull();
    });

    it('steps with the arrow keys, Home and End, and takes the option on Enter', () => {
      mount();
      open();
      expect(focusedName()).toBe('Apple');

      press('ArrowDown', DOWN_ARROW);
      expect(focusedName()).toBe('Banana');
      press('End', END);
      expect(focusedName()).toBe('Cherry');
      press('ArrowUp', UP_ARROW);
      expect(focusedName()).toBe('Banana');
      press('Home', HOME);
      expect(focusedName()).toBe('Apple');
      press('End', END);
      press('Enter', ENTER);

      expect(host().value()).toBe(3);
      expect(listbox()).toBeNull();
      expect(document.activeElement).toBe(trigger());
    });

    it('goes to the option a typed letter starts, whatever its glyph is called', () => {
      jest.useFakeTimers();
      mount();
      open();
      press('b', 66);
      jest.advanceTimersByTime(500);

      expect(focusedName()).toBe('Banana');
    });

    it('closes on a press outside and changes nothing', () => {
      mount();
      open();
      click(overlays().querySelector<HTMLElement>('.cdk-overlay-backdrop')!);

      expect(listbox()).toBeNull();
      expect(host().value()).toBeNull();
      expect(document.activeElement).toBe(trigger());
    });

    it('closes on Escape without closing the dialog it stands in', () => {
      TestBed.inject(Dialog).open(HostComponent);
      TestBed.tick();
      const dialog = (): HTMLElement | null => overlays().querySelector('cdk-dialog-container');
      dialog()!.querySelector('button')!.click();
      TestBed.tick();
      const pressEscape = (): void => {
        document.activeElement!.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', keyCode: ESCAPE, bubbles: true }),
        );
      };

      pressEscape();
      TestBed.tick();
      expect(listbox()).toBeNull();
      expect(dialog()).not.toBeNull();
      expect(document.activeElement).toBe(dialog()!.querySelector('button'));

      pressEscape();
      expect(dialog()).toBeNull();
    });
  });

  describe('where the browser has popovers', () => {
    beforeEach(() => {
      Object.assign(HTMLElement.prototype, { showPopover: jest.fn(), hidePopover: jest.fn() });
    });

    afterEach(() => {
      Reflect.deleteProperty(HTMLElement.prototype, 'showPopover');
      Reflect.deleteProperty(HTMLElement.prototype, 'hidePopover');
    });

    it('opens inside the element that holds the trigger, so a modal dialog holds the list too', () => {
      mount((component) => component.createLabel.set('New fruit'));
      open();
      const select = fixture.nativeElement.querySelector('app-menu-select') as HTMLElement;

      expect(select.querySelectorAll('[role="listbox"] [role="option"]')).toHaveLength(4);
      expect(overlays().querySelector('[role="listbox"]')).toBeNull();
    });
  });

  describe('creating an option', () => {
    function startNaming(): HTMLInputElement {
      open();
      click(options().at(-1)!);
      return nameField()!;
    }

    function type(name: string): void {
      nameField()!.value = name;
      nameField()!.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    }

    it('offers no such item unless it is given one', () => {
      mount();
      open();

      expect(options()).toHaveLength(FRUIT.length);
    });

    it('is the last item, and turns into a focused name field', () => {
      mount((component) => component.createLabel.set('New fruit'));
      open();
      press('End', END);
      expect(focusedName()).toBe('New fruit');
      press('Enter', ENTER);

      expect(document.activeElement).toBe(nameField());
      expect(nameField()!.getAttribute('aria-label')).toBe('Fruit name');
      expect(options().map(nameOf)).toEqual(['Apple', 'Banana', 'Cherry']);
      expect(host().value()).toBeNull();
      expect(host().created).toEqual([]);
    });

    it('stands below the options that scroll, set apart from them', () => {
      mount((component) => component.createLabel.set('New fruit'));
      open();
      const scrolled = listbox()!.querySelector('.scroller')!;

      expect(Array.from(scrolled.querySelectorAll('[role="option"]')).map(nameOf)).toEqual([
        'Apple',
        'Banana',
        'Cherry',
      ]);
      expect(scrolled.nextElementSibling!.tagName).toBe('HR');

      host().options.set([]);
      fixture.detectChanges();
      expect(options().map(nameOf)).toEqual(['New fruit']);
      expect(listbox()!.querySelector('hr')).toBeNull();
    });

    it('is reached by typing and by stepping back from the first option', () => {
      jest.useFakeTimers();
      mount((component) => component.createLabel.set('New fruit'));
      open();
      press('n', 78);
      jest.advanceTimersByTime(500);
      expect(focusedName()).toBe('New fruit');

      press('Home', HOME);
      press('ArrowUp', UP_ARROW);
      expect(focusedName()).toBe('New fruit');
    });

    it('sends the trimmed name on Enter, and nothing for an empty one', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      type('   ');
      press('Enter', ENTER);
      expect(host().created).toEqual([]);

      type(' Date ');
      press('Enter', ENTER);
      expect(host().created).toEqual(['Date']);
    });

    it('has a button that adds the trimmed name, once there is one', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      expect(addButton().textContent!.trim()).toBe('Add');
      expect(addButton().disabled).toBe(true);
      type('   ');
      expect(addButton().disabled).toBe(true);

      type(' Date ');
      click(addButton());

      expect(host().created).toEqual(['Date']);
    });

    it('starts again without a name', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      type('Date');
      press('Escape', ESCAPE);
      click(options().at(-1)!);

      expect(nameField()!.value).toBe('');
      expect(addButton().disabled).toBe(true);
    });

    it('goes back to the list on Escape from the button, too', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      type('Date');
      addButton().focus();
      press('Escape', ESCAPE);

      expect(nameField()).toBeNull();
      expect(listbox()).not.toBeNull();
    });

    it('waits while the option is being created', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      type('Date');
      host().creating.set(true);
      fixture.detectChanges();
      press('Enter', ENTER);

      expect(host().created).toEqual([]);
      expect(nameField()!.readOnly).toBe(true);
    });

    it('closes once the new option is chosen', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      host().options.set([...FRUIT, { value: 4, label: 'Date' }]);
      host().value.set(4);
      fixture.detectChanges();

      expect(nameField()).toBeNull();
      expect(listbox()).toBeNull();
      expect(nameOf(trigger())).toBe('Date');
      expect(document.activeElement).toBe(trigger());
    });

    it('shows why a name is refused, keeps it, and forgets the reason at the next letter', () => {
      mount((component) => component.createLabel.set('New fruit'));
      startNaming();
      type('Apple');
      host().createError.set('There is one already.');
      fixture.detectChanges();
      const error = overlays().querySelector('[role="alert"]')!;

      expect(error.textContent!.trim()).toBe('There is one already.');
      expect(nameField()!.value).toBe('Apple');
      expect(nameField()!.getAttribute('aria-invalid')).toBe('true');
      expect(nameField()!.getAttribute('aria-describedby')).toBe(error.id);

      type('Apples');
      expect(overlays().querySelector('[role="alert"]')).toBeNull();
    });

    it('goes back to the list on Escape, with the chosen option still chosen', () => {
      mount((component) => {
        component.createLabel.set('New fruit');
        component.value.set(2);
      });
      startNaming();
      host().createError.set('There is one already.');
      fixture.detectChanges();
      press('Escape', ESCAPE);

      expect(nameField()).toBeNull();
      expect(focusedName()).toBe('Banana');
      expect(options().map((option) => option.getAttribute('aria-selected'))).toEqual([
        'false',
        'true',
        'false',
        'false',
      ]);
      click(options().at(-1)!);
      expect(overlays().querySelector('[role="alert"]')).toBeNull();

      press('Escape', ESCAPE);
      press('Escape', ESCAPE);
      expect(listbox()).toBeNull();
    });
  });
});
