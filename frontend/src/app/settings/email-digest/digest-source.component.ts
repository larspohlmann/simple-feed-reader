import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';

export interface DigestSourceRow {
  readonly id: number;
  readonly title: string;
  readonly description?: string;
  readonly includeInDigest: boolean;
}

/** One kind of thing the digest can include: a collapsed section with a switch per row. */
@Component({
  selector: 'app-digest-source',
  imports: [
    DisclosureComponent,
    ErrorBannerComponent,
    IconComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  templateUrl: './digest-source.component.html',
  styleUrl: './digest-source.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DigestSourceComponent {
  readonly kind = input.required<'searches' | 'stories' | 'rules'>();
  readonly icon = input.required<string>();
  readonly title = input.required<string>();
  readonly emptyText = input.required<string>();
  readonly rows = input.required<readonly DigestSourceRow[]>();
  readonly hasLoaded = input.required<boolean>();
  readonly error = input<string | null>(null);
  readonly toggled = output<{ id: number; included: boolean }>();

  readonly includedCount = computed(() => this.rows().filter((row) => row.includeInDigest).length);
  /** A list that failed before it ever arrived has nothing to count. */
  readonly showsCount = computed(
    () => this.hasLoaded() && (this.error() === null || this.rows().length > 0),
  );
}
