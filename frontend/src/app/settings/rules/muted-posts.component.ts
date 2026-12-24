import { HttpErrorResponse, HttpStatusCode } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription, map } from 'rxjs';
import { LanguageService } from '../../core/i18n/language.service';
import { parseProblem, problemText } from '../../core/problem';
import { SocialNetworkName } from '../../core/social-network';
import { entryRelativeTime } from '../../reader/format';
import { entryNetwork } from '../../reader/entry/entry-source/source-name';
import { entryParam } from '../../reader/query/slug';
import { SubscriptionRows } from '../../reader/state/subscription-rows';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { FaviconComponent } from '../../shared/favicon/favicon.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { NetworkLogoComponent } from '../../shared/network-logo/network-logo.component';
import { ProxiedImageDirective } from '../../shared/proxied-image/proxied-image.directive';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { RuleCondition } from './rule';
import { MutedPostDto, RulesApi } from './rules-api';

/** A network post names its author and the feed it came through, so its copies in other feeds tell apart. */
function bylineFor(post: MutedPostDto, network: SocialNetworkName | null, feed: string): string {
  const author = network === null ? null : (post.poster?.name ?? post.author);
  return author === null || author === feed ? feed : `${author} · ${feed}`;
}

function ruleIdFrom(value: string | null): number | null {
  const id = Number(value);
  return value !== null && Number.isInteger(id) && id > 0 ? id : null;
}

/** What the mutes hide (#2649), under Rules: every mute rule's posts, or one rule's at `muted/:ruleId`. */
@Component({
  selector: 'app-muted-posts',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FaviconComponent,
    IconComponent,
    NetworkLogoComponent,
    ProxiedImageDirective,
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
  private readonly api = inject(RulesApi);
  private readonly language = inject(LanguageService);
  private readonly i18n = inject(TranslocoService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly subscriptions = inject(SubscriptionRows);

  /** The one rule the page narrows to; null lists every rule's. */
  protected readonly ruleId = toSignal(
    this.route.paramMap.pipe(map((params) => ruleIdFrom(params.get('ruleId')))),
    { requireSync: true },
  );
  private readonly posts = signal<MutedPostDto[]>([]);
  protected readonly nextCursor = signal<string | null>(null);
  /** The narrowing rule's condition as the API gave it; null until it lands. */
  private readonly condition = signal<RuleCondition | null>(null);
  protected readonly loading = signal(true);
  protected readonly loadingMore = signal(false);
  protected readonly loadError = signal<string | null>(null);
  /** A rule's own reason line heads its page; never "Muted posts" while its name loads, but once it failed. */
  protected readonly heading = computed(() => {
    const condition = this.condition();
    if (this.ruleId() === null || (condition === null && this.loadError() !== null)) {
      return { key: 'settings.rules.mutedTitle', params: {} };
    }
    if (condition === null) return { key: 'common.loading', params: {} };
    return { key: `settings.rules.reason.${condition.kind}`, params: { term: condition.term } };
  });
  /** Posts whose picture failed through the proxy too; their row drops the thumbnail. */
  private readonly brokenImages = signal<ReadonlySet<number>>(new Set());
  protected readonly rows = computed(() =>
    this.posts().map((post) => {
      const network = entryNetwork(post, this.subscriptions);
      const feed = this.subscriptions.find(post.subscriptionId)?.title ?? post.source;
      return {
        post,
        network,
        byline: bylineFor(post, network, feed),
        image: this.brokenImages().has(post.id) ? null : post.imageUrl,
        when: entryRelativeTime(post, this.language.lang()),
        entry: entryParam(post.id, post.title),
      };
    }),
  );
  private lastCursor: string | null = null;
  private request: Subscription | null = null;

  constructor() {
    inject(SubscriptionsStore).loadIfStale();
    this.route.paramMap.pipe(takeUntilDestroyed()).subscribe((params) => {
      if (params.has('ruleId') && this.ruleId() === null) this.returnToSection();
      else this.fetchFirstPage();
    });
  }

  protected loadMore(): void {
    const cursor = this.nextCursor();
    if (cursor === null || this.loadingMore()) return;
    this.fetch(cursor);
  }

  protected dropImage(postId: number): void {
    this.brokenImages.update((broken) => new Set(broken).add(postId));
  }

  protected retry(): void {
    this.fetch(this.lastCursor);
  }

  private fetchFirstPage(): void {
    this.posts.set([]);
    this.nextCursor.set(null);
    this.condition.set(null);
    this.fetch(null);
  }

  private fetch(cursor: string | null): void {
    this.lastCursor = cursor;
    this.loadError.set(null);
    this.loading.set(cursor === null);
    this.loadingMore.set(cursor !== null);
    this.request?.unsubscribe();
    this.request = this.api.hiddenPosts(this.ruleId(), cursor).subscribe({
      next: (page) => {
        this.posts.update((posts) =>
          cursor === null ? page.entries : [...posts, ...page.entries],
        );
        this.nextCursor.set(page.nextCursor);
        if (page.rule !== undefined) this.condition.set(page.rule);
        this.finishLoading();
      },
      error: (error: HttpErrorResponse) => {
        if (cursor === null && this.ruleId() !== null && error.status === HttpStatusCode.NotFound) {
          this.returnToSection();
          return;
        }
        this.loadError.set(problemText(parseProblem(error), this.i18n));
        this.finishLoading();
      },
    });
  }

  /** A rule that is gone, or never was, has no page: its section lists what is muted now. */
  private returnToSection(): void {
    void this.router.navigate(['/settings/rules'], { replaceUrl: true });
  }

  private finishLoading(): void {
    this.loading.set(false);
    this.loadingMore.set(false);
  }
}
