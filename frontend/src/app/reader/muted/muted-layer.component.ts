import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  inject,
  input,
  signal,
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconButtonDirective } from '../../shared/icon-button/icon-button.directive';
import { IconComponent } from '../../shared/icon/icon.component';
import { PageLayer } from '../../shared/scroll-host/page-layer';
import { ScrollHosts } from '../../shared/scroll-host/scroll-hosts.service';
import { prefersReducedMotion } from '../../core/reduced-motion';
import { ArticleGestures, NO_PULL_BACK } from '../article/article-layer/article-gestures.service';
import { EntryRowComponent } from '../list/entry-row/entry-row.component';
import { SubscriptionTagDto } from '../models';
import { ListCover } from '../shell/list-cover';
import { ListHeading } from '../shell/list-heading.service';
import { MutedOverlay } from '../shell/muted-overlay.service';
import { ListContext } from '../state/list-context';
import { MutedListContext } from './muted-list-context';

/** What the mutes hide, over All items (#2649): a plain column of rows, each naming its term. It covers the
 *  route's list, so an article opened from it reads its rows and Back returns here. */
@Component({
  selector: 'app-muted-layer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ButtonComponent,
    EntryRowComponent,
    ErrorBannerComponent,
    IconButtonDirective,
    IconComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './muted-layer.component.html',
  styleUrl: './muted-layer.component.scss',
  providers: [
    MutedListContext,
    { provide: ListContext, useExisting: MutedListContext },
    ListHeading,
    ArticleGestures,
  ],
  host: {
    '[style.transform]': 'gestures.swipeTransform()',
    '[style.transition]': 'gestures.snapTransition()',
  },
})
export class MutedLayerComponent {
  readonly feedTags = input<Map<number, SubscriptionTagDto[]>>(new Map());
  /** The immersive layout below the wide breakpoint, where the article's back-swipe applies. */
  readonly fullscreen = input(false);
  readonly openEntryId = input<number | null>(null);
  /** The app bar mirrors a list's collapsing header; this layer has none. */
  readonly collapsed = signal(false).asReadonly();

  protected readonly overlay = inject(MutedOverlay);
  protected readonly context = inject(MutedListContext);
  protected readonly heading = inject(ListHeading);
  /** Narrowed to one term, the layer is headed by that term rather than repeating it on every row. */
  protected readonly termReason = computed(() =>
    this.context.term() === null ? null : (this.context.entries.entries()[0]?.mutedBy ?? null),
  );
  protected readonly gestures = inject(ArticleGestures);
  private readonly scrollHosts = inject(ScrollHosts);
  private readonly pageLayer = inject(PageLayer, { optional: true });
  private readonly host: HTMLElement = inject(ElementRef).nativeElement;
  private readonly reduceMotion = prefersReducedMotion();

  constructor() {
    inject(ListCover).coverWith(
      { context: this.context, heading: this.heading, open: this.overlay.open },
      inject(DestroyRef),
    );
    this.gestures.connect({
      fullscreen: this.fullscreen,
      scroller: NO_PULL_BACK,
      back: () => this.overlay.close(),
    });
  }

  /** The tap on the app bar's empty middle. */
  scrollToTop(): void {
    this.scrollHosts
      .forPage(this.host, this.pageLayer)
      .scrollTo({ top: 0, behavior: this.reduceMotion ? 'auto' : 'smooth' });
  }
}
