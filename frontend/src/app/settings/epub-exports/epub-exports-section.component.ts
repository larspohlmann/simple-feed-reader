import { DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  Injector,
  OnInit,
  afterNextRender,
  afterRenderEffect,
  computed,
  inject,
  signal,
  viewChild,
  viewChildren,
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
  private readonly document = inject(DOCUMENT);
  private readonly injector = inject(Injector);
  private readonly destroyRef = inject(DestroyRef);

  private readonly group = viewChild.required('group', { read: ElementRef<HTMLElement> });
  private readonly deleteButtons = viewChildren<ButtonComponent>('deleteButton');
  private readonly retriedId = signal<number | null>(null);

  protected readonly rows = computed(() => {
    const locale = this.language.lang();
    return this.store.exports().map((entry) => ({
      ...entry,
      articlesKey: pluralKey('settings.epubExports.articles', entry.articleCount),
      day: formatCalendarDay(entry.createdAt, locale),
      size: entry.sizeBytes === null ? '' : formatFileSize(entry.sizeBytes, locale),
    }));
  });

  protected readonly loadError = computed(() => this.describeProblem(this.store.loadError()));
  protected readonly actionError = computed(() => this.describeProblem(this.store.actionError()));

  constructor() {
    afterRenderEffect(() => {
      const id = this.retriedId();
      if (id === null || this.store.busyIds().has(id)) return;
      this.retriedId.set(null);
      if (this.document.activeElement === this.document.body) {
        this.focusDeleteButton(this.rows().findIndex((row) => row.id === id));
      }
    });
  }

  ngOnInit(): void {
    this.store.watch(this.destroyRef);
  }

  protected reload(): void {
    this.store.reload();
    this.group().nativeElement.focus();
  }

  protected retry(id: number): void {
    this.store.retry(id);
    this.retriedId.set(id);
  }

  protected remove(id: number, index: number): void {
    this.store.remove(id);
    afterNextRender(() => this.focusDeleteButton(index), { injector: this.injector });
  }

  /** The row after a deleted one takes its index. */
  private focusDeleteButton(index: number): void {
    const buttons = this.deleteButtons();
    (buttons[index] ?? buttons.at(-1) ?? this.group().nativeElement).focus();
  }

  private describeProblem(problem: Problem | null): string | null {
    return problem === null ? null : problemText(problem, this.i18n);
  }
}
