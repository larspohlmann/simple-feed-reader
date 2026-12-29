import { ChangeDetectionStrategy, Component, booleanAttribute, input } from '@angular/core';
import { IconComponent } from '../../icon/icon.component';

/**
 * One grouped-settings section: a header (a tinted icon chip, a title and an
 * optional caption) above a card surface that projects the group's rows or
 * disclosures. The Grouped layout of the AI-settings redesign (#541) stacks
 * several of these; extracting the header + panel shell keeps every group's
 * chrome identical.
 *
 * `icon`, `title` and `caption` take already-resolved strings, not i18n keys --
 * this component lives in `shared/` and must not hardcode a feature's
 * translation keys. `icon` is a Material Symbol name rendered through
 * `<app-icon>`. `caption` is optional: the caption element is omitted when it
 * is empty. A `headless` group omits the whole header (a panel that
 * continues the titled group above it). A `bare` group keeps the header and
 * draws no surface, for content that brings panels of its own.
 *
 * A `[groupActions]` slot in the header takes one trailing element -- a "New"
 * button, a filter group. Angular's content projection only matches a *direct*
 * child of the component (one `@if` level deep is tolerated, two silently drop
 * the content into the default slot instead), so keep the marked element at the
 * top of the group's content.
 *
 * A `[groupTitleTip]` slot places a small adornment right after the title, such
 * as an "Experimental" badge; the same direct-child rule applies.
 */
@Component({
  selector: 'app-settings-group',
  imports: [IconComponent],
  templateUrl: './settings-group.component.html',
  styleUrl: './settings-group.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SettingsGroupComponent {
  readonly icon = input<string>('');
  readonly title = input<string>('');
  readonly caption = input<string>('');
  readonly headless = input(false, { transform: booleanAttribute });
  readonly bare = input(false, { transform: booleanAttribute });
}
