import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { IconComponent, IconSize } from '../icon/icon.component';
import { TagGlyphComponent } from '../tag-glyph/tag-glyph.component';

export interface LabelGlyph {
  icon: string | null;
  color: string | null;
}

/** A label's glyph: its own icon, or the plain label icon. Coloured only when the label has a colour; otherwise
 *  it takes the colour of the row it sits in. */
@Component({
  selector: 'app-label-glyph',
  imports: [IconComponent, TagGlyphComponent],
  templateUrl: './label-glyph.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LabelGlyphComponent {
  readonly icon = input<string | null>(null);
  readonly color = input<string | null>(null);
  readonly size = input<IconSize>('md');
}
