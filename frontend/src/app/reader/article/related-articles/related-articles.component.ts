import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  Injector,
  afterNextRender,
  computed,
  inject,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoPipe } from '@jsverse/transloco';
import { SkeletonComponent } from '../../../shared/skeleton/skeleton.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { MagazineBlockComponent } from '../../list/magazine/magazine-block.component';
import { planMagazine } from '../../list/magazine/magazine-planner';
import { listBlockKey } from '../../list/entry-list/hidden-overlay';
import { MagazineStyleService } from '../../../core/preferences/magazine-style.service';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { ArticlePageComponent } from '../article-page/article-page.component';
import { RelatedArticles } from './related-articles';
import { RelatedStoryFollowComponent } from './related-story-follow.component';
import { RelatedEntryActions } from './related-entry-actions';
import { RelatedLinkNavigation } from './related-link-navigation';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { WITHIN_STORY } from '../../trending/story-context';

/** The article footer's collapsed magazine of the other articles in the reader's stories. */
@Component({
  selector: 'app-related-articles',
  imports: [
    TranslocoPipe,
    IconComponent,
    MagazineBlockComponent,
    RelatedStoryFollowComponent,
    SkeletonComponent,
  ],
  templateUrl: './related-articles.component.html',
  styleUrl: './related-articles.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [
    { provide: EntryActionHandler, useClass: RelatedEntryActions },
    { provide: LinkReaderNavigation, useClass: RelatedLinkNavigation },
    { provide: WITHIN_STORY, useValue: true },
  ],
})
export class RelatedArticlesComponent {
  protected readonly related = inject(RelatedArticles);
  protected readonly blockKey = listBlockKey;
  private readonly magazineStyle = inject(MagazineStyleService);
  protected readonly airy = this.magazineStyle.airy;
  private readonly host: ElementRef<HTMLElement> = inject(ElementRef);
  /** The section as the reading scope counts it: absent while it shows nothing. */
  readonly section = computed(() => (this.related.shown() ? this.host : undefined));
  protected readonly blocks = computed(() =>
    planMagazine({
      items: this.related.items(),
      grouping: true,
      complete: !this.related.hasMore(),
    }),
  );

  constructor() {
    const element = this.host.nativeElement;
    const page = inject(ArticlePageComponent);
    const injector = inject(Injector);
    this.related.revealed
      .pipe(takeUntilDestroyed())
      .subscribe(() => afterNextRender(() => page.scrollToElement(element), { injector }));
  }
}
