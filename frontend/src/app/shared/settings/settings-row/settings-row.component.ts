import { ChangeDetectionStrategy, Component, input } from '@angular/core';

/**
 * One settings row: a title and an optional description stacked on the left,
 * a projected control on the right, vertically centred. It is the primitive a
 * settings group stacks; the inset hairline divider between rows is drawn here
 * on `:host(:not(:last-child))`, so the parent group only supplies the box.
 *
 * `title` and `description` take already-translated strings, not i18n keys --
 * this component lives in `shared/` and must not hardcode a feature's
 * translation keys. `description` is optional: an empty string omits the
 * `.row-desc` element entirely.
 *
 * `stackable` marks a row whose control (a select or number input) may take the
 * full width on a narrow viewport: the row wraps and the control slot widens to
 * the full line. The control itself must be widened by the component that
 * declares it -- projected content carries that component's style scope, not
 * this one's -- so a stackable row alone does not stretch the field.
 *
 * A `[rowTitle]` element replaces the title text, for a title that is itself a
 * link (the Credits rows); without one, `title` renders as plain text.
 *
 * The control projects into the default `<ng-content>` slot. A named
 * `[rowTitleTip]` slot places an inline adornment immediately after the
 * title text inside `.row-title` -- an `<app-info-tip>`, which was its first
 * consumer, or a small badge such as the preferences page's "Experimental"
 * chip. The slot is positional, not typed.
 *
 * A `[rowPill]` element, a pill that says what the row stands for or a control
 * beside it, sits before the control; on a phone it moves below the text and the
 * control stays beside the title.
 *
 * `error` mirrors `app-field`'s error slot: set, it renders a
 * `role="alert"` message below the row.
 */
@Component({
  selector: 'app-settings-row',
  templateUrl: './settings-row.component.html',
  styleUrl: './settings-row.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SettingsRowComponent {
  readonly title = input<string>('');
  readonly description = input<string>('');
  readonly stackable = input(false);

  /** The `id` of the control this row labels. When set, the row's title text
   *  becomes a `<label for>` so clicking it operates the control -- a toggle
   *  row's title is a click target the same way the switch is. Left unset, the
   *  title is inert text. */
  readonly labelFor = input<string>('');

  readonly error = input<string | null>(null);
}
