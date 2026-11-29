import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import { TagGlyphComponent } from '../tag-glyph/tag-glyph.component';

/** A checkable row of a role=menu: it toggles in place and leaves the menu open. */
@Component({
  selector: 'app-menu-checkbox',
  imports: [TagGlyphComponent],
  templateUrl: './menu-checkbox.component.html',
  styleUrl: './menu-checkbox.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MenuCheckboxComponent {
  readonly label = input.required<string>();
  readonly checked = input(false);
  readonly icon = input<string | null>(null);
  readonly color = input<string | null>(null);
  readonly toggled = output<void>();
}
