import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  computed,
  inject,
} from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { pluralKey } from '../../core/i18n/plural-key';
import { Problem, problemText } from '../../core/problem';
import { formatCalendarDay, formatFileSize } from '../../reader/format';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { EpubExportsStore } from './epub-exports.store';

@Component({
  selector: 'app-epub-exports-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  templateUrl: './epub-exports-section.component.html',
  styleUrl: './epub-exports-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EpubExportsSectionComponent implements OnInit {
  protected readonly store = inject(EpubExportsStore);
  private readonly language = inject(LanguageService);
  private readonly i18n = inject(TranslocoService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly rows = computed(() => {
    const locale = this.language.lang();
    return this.store.exports().map((entry) => ({
      ...entry,
      articlesKey: pluralKey('settings.epubExports.articles', entry.articleCount),
      day: formatCalendarDay(entry.createdAt, locale),
      size: entry.sizeBytes === null ? '' : formatFileSize(entry.sizeBytes, locale),
    }));
  });

  protected readonly errors = computed(() =>
    [this.store.loadError(), this.store.actionError()]
      .filter((problem): problem is Problem => problem !== null)
      .map((problem) => problemText(problem, this.i18n)),
  );

  ngOnInit(): void {
    this.store.watch(this.destroyRef);
  }
}
