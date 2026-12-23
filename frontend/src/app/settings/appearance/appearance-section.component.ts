import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { HANDEDNESS } from '../../core/preferences/handedness';
import { HandednessService } from '../../core/preferences/handedness.service';
import { MAGAZINE_STYLES } from '../../core/preferences/magazine-style';
import { MagazineStyleService } from '../../core/preferences/magazine-style.service';
import { READING_WIDTHS } from '../../core/preferences/reading-width';
import { ReadingWidthService } from '../../core/preferences/reading-width.service';
import { ReadingFocusService } from '../../core/preferences/reading-focus.service';
import { SIDEBAR_STYLES } from '../../core/preferences/sidebar-style';
import { SidebarStyleService } from '../../core/preferences/sidebar-style.service';
import { SidebarCountsService } from '../../core/preferences/sidebar-counts.service';
import { ThemeNameService } from '../../core/preferences/theme-name.service';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { THEMES } from '../../theme/themes/registry';
import { PillDirective } from '../../shared/pill/pill.directive';

@Component({
  selector: 'app-appearance-section',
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
  templateUrl: './appearance-section.component.html',
  styleUrl: './appearance-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AppearanceSectionComponent {
  readonly magazineStyle = inject(MagazineStyleService);
  readonly sidebarStyle = inject(SidebarStyleService);
  readonly sidebarCounts = inject(SidebarCountsService);
  readonly themeName = inject(ThemeNameService);
  readonly readingFocus = inject(ReadingFocusService);
  readonly handedness = inject(HandednessService);
  readonly readingWidth = inject(ReadingWidthService);
  readonly magazineStyles = MAGAZINE_STYLES;
  readonly sidebarStyles = SIDEBAR_STYLES;
  readonly themeNames = THEMES;
  readonly handednessOptions = HANDEDNESS;
  readonly readingWidthOptions = READING_WIDTHS;
}
