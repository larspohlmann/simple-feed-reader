import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { LANGS } from '../../core/i18n/language';
import { LanguageService } from '../../core/i18n/language.service';
import { EntryTrait } from '../../core/preferences/entry-trait';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { ListAutoplayService } from '../../core/preferences/list-autoplay.service';
import { HiddenEntriesReload } from '../../reader/state/hidden-entries-reload.service';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { PillDirective } from '../../shared/pill/pill.directive';

@Component({
  selector: 'app-preferences-section',
  imports: [
    ErrorBannerComponent,
    SegmentedChoiceComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    ToggleComponent,
    PillDirective,
    TranslocoPipe,
  ],
  templateUrl: './preferences-section.component.html',
  styleUrl: './preferences-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PreferencesSectionComponent {
  readonly language = inject(LanguageService);
  readonly preferences = inject(PreferencesService);
  readonly listAutoplay = inject(ListAutoplayService);
  readonly languages = LANGS;
  private readonly hiddenEntriesReload = inject(HiddenEntriesReload);

  setTraitHidden(trait: EntryTrait, hidden: boolean): void {
    this.preferences.setTraitHidden(trait, hidden, () => this.hiddenEntriesReload.reload());
  }
}
