import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription, map } from 'rxjs';
import { LanguageService } from '../../core/i18n/language.service';
import { parseProblem, problemText } from '../../core/problem';
import { entryRelativeTime } from '../../reader/format';
import { entryParam } from '../../reader/query/slug';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { MutedTermLabel } from './muted-term';
import { MutedPostDto, MutedTermsApi } from './muted-terms-api';

function termIdFrom(value: string | null): number | null {
  const id = Number(value);
  return value !== null && Number.isInteger(id) && id > 0 ? id : null;
}

/** What the mutes hide (#2649), under Muted terms: every term's posts, or one term's at `hidden/:termId`. */
@Component({
  selector: 'app-muted-posts',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    IconComponent,
    RouterLink,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  templateUrl: './muted-posts.component.html',
  styleUrl: './muted-posts.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MutedPostsComponent {
  private readonly api = inject(MutedTermsApi);
  private readonly language = inject(LanguageService);
  private readonly i18n = inject(TranslocoService);

  /** The one term the page narrows to; null lists every term's. */
  protected readonly term = toSignal(
    inject(ActivatedRoute).paramMap.pipe(map((params) => termIdFrom(params.get('termId')))),
    { requireSync: true },
  );
  private readonly posts = signal<MutedPostDto[]>([]);
  protected readonly nextCursor = signal<string | null>(null);
  /** The narrowing term's name as the API gave it; null until it lands. */
  protected readonly termLabel = signal<MutedTermLabel | null>(null);
  protected readonly loading = signal(true);
  protected readonly loadingMore = signal(false);
  protected readonly loadError = signal<string | null>(null);
  /** A term's own reason line heads its page; never "Muted posts" while its name loads. */
  protected readonly heading = computed(() => {
    const label = this.termLabel();
    if (this.term() === null) return { key: 'settings.mutedTerms.hiddenTitle', params: {} };
    if (label === null) return { key: 'common.loading', params: {} };
    return { key: `settings.mutedTerms.reason.${label.kind}`, params: { term: label.term } };
  });
  protected readonly rows = computed(() =>
    this.posts().map((post) => ({
      post,
      when: entryRelativeTime(post, this.language.lang()),
      entry: entryParam(post.id, post.title),
    })),
  );
  private lastCursor: string | null = null;
  private request: Subscription | null = null;

  constructor() {
    inject(ActivatedRoute)
      .paramMap.pipe(takeUntilDestroyed())
      .subscribe(() => this.fetchFirstPage());
  }

  protected loadMore(): void {
    const cursor = this.nextCursor();
    if (cursor === null || this.loadingMore()) return;
    this.fetch(cursor);
  }

  protected retry(): void {
    this.fetch(this.lastCursor);
  }

  private fetchFirstPage(): void {
    this.posts.set([]);
    this.nextCursor.set(null);
    this.termLabel.set(null);
    this.fetch(null);
  }

  private fetch(cursor: string | null): void {
    this.lastCursor = cursor;
    this.loadError.set(null);
    this.loading.set(cursor === null);
    this.loadingMore.set(cursor !== null);
    this.request?.unsubscribe();
    this.request = this.api.hiddenPosts(this.term(), cursor).subscribe({
      next: (page) => {
        this.posts.update((posts) =>
          cursor === null ? page.entries : [...posts, ...page.entries],
        );
        this.nextCursor.set(page.nextCursor);
        if (page.mutedTerm !== undefined) this.termLabel.set(page.mutedTerm);
        this.finishLoading();
      },
      error: (error: HttpErrorResponse) => {
        this.loadError.set(problemText(parseProblem(error), this.i18n));
        this.finishLoading();
      },
    });
  }

  private finishLoading(): void {
    this.loading.set(false);
    this.loadingMore.set(false);
  }
}
