import { A11yModule } from '@angular/cdk/a11y';
import { CdkListbox, CdkOption, ListboxValueChangeEvent } from '@angular/cdk/listbox';
import { CdkConnectedOverlay, CdkOverlayOrigin } from '@angular/cdk/overlay';
import { NgTemplateOutlet } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  afterRenderEffect,
  computed,
  input,
  linkedSignal,
  model,
  output,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../button/button.component';
import { IconComponent } from '../icon/icon.component';
import { LabelGlyphComponent } from '../label-glyph/label-glyph.component';
import { MENU_VIEWPORT_MARGIN, START_MENU_POSITIONS, TOOLBAR_MENU_POSITIONS } from '../menu-keys';

let nextId = 0;

const CREATE_ITEM = Symbol('create');

export interface MenuSelectOption<T> {
  readonly value: T;
  /** Already translated. */
  readonly label: string;
  /** The name of the icon before the label. */
  readonly symbol?: string;
  /** In place of `symbol`, a reader's label drawn as everywhere else. */
  readonly labelGlyph?: { readonly icon: string | null; readonly color: string | null };
}

/** A select whose options carry a glyph, with an optional last item that creates one. For a list too long to scan
 *  there is `app-searchable-select`. */
@Component({
  selector: 'app-menu-select',
  imports: [
    A11yModule,
    ButtonComponent,
    CdkConnectedOverlay,
    CdkListbox,
    CdkOption,
    CdkOverlayOrigin,
    IconComponent,
    LabelGlyphComponent,
    NgTemplateOutlet,
    TranslocoPipe,
  ],
  templateUrl: './menu-select.component.html',
  styleUrl: './menu-select.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MenuSelectComponent<T> {
  readonly options = input.required<readonly MenuSelectOption<T>[]>();
  readonly value = input<T | null>(null);
  readonly pick = output<T>();
  readonly ariaLabel = input.required<string>();
  readonly placeholder = input('');
  readonly align = input<'start' | 'end'>('start');

  /** The last item's text; without it there is no such item. */
  readonly createLabel = input<string | null>(null);
  readonly createNameLabel = input('');
  readonly createNameMax = input<number | null>(null);
  /** Whether the owner is creating the option `create` named; it then sets `value`, or `createError`. */
  readonly creating = input(false);
  readonly createError = model<string | null>(null);
  readonly create = output<string>();

  protected readonly createItem = CREATE_ITEM;
  protected readonly viewportMargin = MENU_VIEWPORT_MARGIN;
  protected readonly listId = `menu-select-list-${nextId++}`;
  protected readonly errorId = `${this.listId}-error`;

  protected readonly positions = computed(() =>
    this.align() === 'end' ? TOOLBAR_MENU_POSITIONS : START_MENU_POSITIONS,
  );
  protected readonly chosen = computed(
    () => this.options().find((option) => option.value === this.value()) ?? null,
  );
  protected readonly chosenValues = computed<readonly (T | typeof CREATE_ITEM)[]>(() => {
    const chosen = this.chosen();
    return chosen === null ? [] : [chosen.value];
  });
  /** A new value closes the menu, whoever sets it: a pick, or the owner once it has created the option. */
  protected readonly open = linkedSignal({ source: this.value, computation: () => false });
  protected readonly naming = linkedSignal({ source: this.open, computation: () => false });
  protected readonly newName = linkedSignal({ source: this.naming, computation: () => '' });

  private readonly trigger = viewChild.required<ElementRef<HTMLButtonElement>>('trigger');
  private readonly overlay = viewChild.required(CdkConnectedOverlay);
  private readonly listbox = viewChild(CdkListbox);
  private readonly nameField = viewChild<ElementRef<HTMLInputElement>>('nameField');

  constructor() {
    afterRenderEffect(() => this.nameField()?.nativeElement.focus());
    afterRenderEffect(() => {
      this.createError();
      if (this.nameField()) this.overlay().overlayRef.updatePosition();
    });
  }

  protected openByKey(event: Event): void {
    event.preventDefault();
    this.open.set(true);
  }

  protected focusList(): void {
    this.listbox()?.focus();
  }

  protected finishClosing(): void {
    this.open.set(false);
    this.trigger().nativeElement.focus();
  }

  protected choose({ value, listbox }: ListboxValueChangeEvent<T | typeof CREATE_ITEM>): void {
    const [choice] = value;
    if (choice !== CREATE_ITEM) {
      this.pick.emit(choice as T);
      return;
    }
    listbox.value = this.chosenValues();
    this.createError.set(null);
    this.naming.set(true);
  }

  protected typeName(name: string): void {
    this.newName.set(name.trim());
    this.createError.set(null);
  }

  protected submitName(): void {
    if (this.newName() === '' || this.creating()) return;
    this.create.emit(this.newName());
  }

  protected stopNaming(event: Event): void {
    event.stopPropagation();
    this.naming.set(false);
    this.focusList();
  }
}
