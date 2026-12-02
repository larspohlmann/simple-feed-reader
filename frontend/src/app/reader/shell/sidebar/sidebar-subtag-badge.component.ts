import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { pluralKey } from '../../../core/i18n/plural-key';

const MAX_SHOWN_SUBTAGS = 9;

let nextDescriptionId = 0;

/** A tag row's subtag count, a badge on its chevron that describes the chevron; hidden when the tag has none. */
@Component({
  selector: 'app-sidebar-subtag-badge',
  imports: [TranslocoPipe],
  templateUrl: './sidebar-subtag-badge.component.html',
  styleUrl: './sidebar-subtag-badge.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '[hidden]': 'count() === 0' },
})
export class SidebarSubtagBadgeComponent {
  readonly count = input.required<number>();
  readonly descriptionId = `subtag-count-${nextDescriptionId++}`;

  protected readonly pluralKey = pluralKey;

  protected readonly label = computed(() => {
    const count = this.count();
    return count > MAX_SHOWN_SUBTAGS ? `${MAX_SHOWN_SUBTAGS}+` : String(count);
  });
}
