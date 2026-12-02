import {
  booleanAttribute,
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  HostListener,
  inject,
  input,
  model,
  signal,
  viewChild,
} from '@angular/core';
import { Dialog } from '@angular/cdk/dialog';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../icon/icon.component';
import { TAG_ICONS } from '../icon-choices';
import { IconOverlayComponent, IconOverlayData } from '../icon-overlay/icon-overlay.component';

/**
 * The icon selector of the tag, label and admin category forms: a shortlist grid
 * (`TAG_ICONS`) with every other icon behind "More icons". Two-way bound on
 * `value`; the empty string means "no icon".
 *
 * Two framings of one grid, chosen with `inline`:
 * - popover (default) for a dense row like the admin catalog, where a compact
 *   trigger has to sit between other controls;
 * - inline for a form with room to spare, where the grid is worth a permanent
 *   place and selection should cost one click.
 */
@Component({
  selector: 'app-icon-picker',
  standalone: true,
  imports: [IconComponent, TranslocoPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '[class.inline]': 'inline()' },
  template: `
    @if (!inline()) {
      <button
        type="button"
        #trigger
        class="trigger"
        [class.open]="open()"
        aria-haspopup="listbox"
        [attr.aria-expanded]="open()"
        [attr.aria-label]="'iconPicker.choose' | transloco"
        (click)="toggle()"
      >
        <span class="glyph" [style.color]="color() || 'var(--text-muted)'">
          <app-icon [name]="value() || 'block'" size="md" />
        </span>
        <app-icon class="caret" name="expand_more" size="sm" />
      </button>
    }

    @if (expanded()) {
      <div class="panel" [class.pop]="!inline()">
        <div class="grid" role="listbox">
          <button
            type="button"
            class="opt"
            [class.on]="!value()"
            [attr.aria-label]="'iconPicker.none' | transloco"
            (click)="choose('')"
          >
            <app-icon name="block" size="md" />
          </button>
          @for (name of shownIcons(); track name) {
            <button
              type="button"
              class="opt"
              [class.on]="value() === name"
              [attr.aria-label]="name"
              (click)="choose(name)"
            >
              <app-icon [name]="name" size="md" />
            </button>
          }
        </div>
        <button type="button" class="more" aria-haspopup="dialog" (click)="openOverlay()">
          {{ 'iconPicker.more' | transloco }}
        </button>
      </div>
    }
  `,
  styleUrl: './icon-picker.component.scss',
})
export class IconPickerComponent {
  /** Two-way bound glyph name; the empty string is "no icon". */
  readonly value = model<string>('');
  /** Tints the trigger glyph — usually the category's colour. */
  readonly color = input<string | null>(null);
  /** Renders the grid in place instead of behind a trigger. */
  readonly inline = input(false, { transform: booleanAttribute });

  readonly open = signal(false);

  /** Inline is permanently expanded; the popover only while it is open. */
  protected readonly expanded = computed(() => this.inline() || this.open());

  /** A value outside the shortlist is shown first, in place of the last curated icon. */
  protected readonly shownIcons = computed<readonly string[]>(() => {
    const name = this.value();
    return name && !TAG_ICONS.includes(name) ? [name, ...TAG_ICONS.slice(0, -1)] : TAG_ICONS;
  });

  private readonly trigger = viewChild<ElementRef<HTMLElement>>('trigger');
  private readonly dialog = inject(Dialog);
  private readonly host = inject(ElementRef<HTMLElement>);

  toggle(): void {
    this.open.update((isOpen) => !isOpen);
  }

  openOverlay(): void {
    this.open.set(false);
    this.dialog
      .open<string, IconOverlayData>(IconOverlayComponent, {
        data: { current: this.value() },
        panelClass: 'app-dialog',
        restoreFocus: this.trigger()?.nativeElement ?? true,
      })
      .closed.subscribe((name) => {
        if (name) this.value.set(name);
      });
  }

  choose(name: string): void {
    this.value.set(name);
    this.open.set(false);
  }

  @HostListener('document:click', ['$event'])
  onDocumentClick(event: MouseEvent): void {
    if (this.open() && !this.host.nativeElement.contains(event.target as Node)) {
      this.open.set(false);
    }
  }

  /**
   * Escape dismisses an open popover, and is swallowed so it does not also
   * reach the CDK dialog listening on `body` and close the whole form. Inline
   * mode never opens, so the keypress passes through untouched — there is
   * nothing to dismiss there and Escape still belongs to the dialog.
   */
  @HostListener('keydown.escape', ['$event'])
  onEscape(event: Event): void {
    if (!this.open()) return;
    this.open.set(false);
    event.stopPropagation();
  }

  /** Fallback for an Escape pressed while focus sits outside the picker. */
  @HostListener('document:keydown.escape')
  onEscapeElsewhere(): void {
    if (this.open()) this.open.set(false);
  }
}
