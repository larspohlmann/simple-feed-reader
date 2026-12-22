import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { ReleaseVersion, VersionService } from '../../../core/version.service';
import { LanguageService } from '../../../core/i18n/language.service';
import { formatLongDate } from '../../../reader/format';
import { DEVELOPMENT_VERSION, buildVersion } from '../../../../environments/version';
import { AppUpdates } from '../../../offline/app-updates.service';
import { ButtonComponent } from '../../../shared/button/button.component';
import { SettingsGroupComponent } from '../../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../../shared/settings/stack/settings-stack.component';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { SelfUpdateComponent } from './self-update.component';
import { REPOSITORY_URL } from '../../../core/repository';

interface VersionRow {
  labelKey: string;
  release: ReleaseVersion | null;
}

@Component({
  selector: 'app-about-section',
  imports: [
    ButtonComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    SpinnerComponent,
    IconComponent,
    SelfUpdateComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './about-section.component.html',
  styleUrl: './about-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AboutSectionComponent {
  private readonly versions = inject(VersionService);
  private readonly language = inject(LanguageService);
  private readonly appUpdates = inject(AppUpdates);

  readonly author = 'Lars Pohlmann';
  readonly copyrightYear = new Date().getFullYear();
  readonly links = {
    source: REPOSITORY_URL,
    issues: `${REPOSITORY_URL}/issues`,
    license: `${REPOSITORY_URL}/blob/main/LICENSE`,
    changelog: `${REPOSITORY_URL}/blob/main/CHANGELOG.md`,
  };

  readonly unavailable = this.versions.unavailable;

  readonly loading = computed(() => this.versions.apiVersion() === null && !this.unavailable());

  readonly rows = computed<VersionRow[]>(() => [
    { labelKey: 'settings.about.app', release: buildVersion },
    { labelKey: 'settings.about.api', release: this.versions.apiVersion() },
  ]);

  /** Both halves ship together, so a difference means a stale browser bundle.
   *  Only compares real releases: a development build on either side is not
   *  evidence of staleness. */
  readonly staleBundle = computed(() => {
    const api = this.versions.apiVersion();
    if (api === null) {
      return false;
    }
    const bothAreReleases =
      api.version !== DEVELOPMENT_VERSION && buildVersion.version !== DEVELOPMENT_VERSION;

    return bothAreReleases && api.version !== buildVersion.version;
  });

  constructor() {
    this.versions.load();
  }

  loadNewVersion(): void {
    void this.appUpdates.reloadOntoFreshFrontend();
  }

  /** Empty for a development build, which has no build date to show. */
  buildDate(iso: string): string {
    return formatLongDate(iso, this.language.lang());
  }
}
