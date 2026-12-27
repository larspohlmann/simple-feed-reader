import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  forwardRef,
  inject,
  input,
  signal,
} from '@angular/core';
import { leadOf } from '../../state/list-item';
import { EntrySourceComponent } from '../../entry/entry-source/entry-source.component';
import { MarkedTextComponent } from '../../../shared/marked-text/marked-text.component';
import { EntryMetaComponent } from '../entry-meta/entry-meta.component';
import { EntryDuplicatesComponent } from '../magazine/entry-duplicates.component';
import { LanguageService } from '../../../core/i18n/language.service';
import { EntryDto, SubscriptionTagDto } from '../../models';
import { entryImage, portraitCoverRatio } from '../preview-image';
import { entryDek, entryHeadline, isPost } from '../../entry/entry-text';
import { entryRelativeTime } from '../../format';
import { RenditionsDirective } from '../renditions.directive';
import { ShortBadgeComponent } from '../short-badge/short-badge.component';
import { COVER_BOX_SIZES } from '../rendition-sizes';
import { OpensEntryDirective } from '../opens-entry.directive';
import { LinkCardComponent } from '../../link-card/link-card.component';
import { ThreadLineComponent } from '../../../shared/thread-line/thread-line.component';
import { ThreadLinePostComponent } from '../../../shared/thread-line/thread-line-post.component';
import { ThreadCountComponent } from '../../../shared/thread-line/thread-count.component';
import { showsUnreadMark } from '../../trending/story';
import { StorySharersComponent } from '../../trending/story-sharers/story-sharers.component';
import { injectStory } from '../../trending/story-context';
import { injectIsRisingPost } from '../../trending/rising-post';
import { SocialTextComponent } from '../../social-text/social-text.component';

@Component({
  selector: 'app-entry-row',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '[attr.data-entry-id]': 'entry().id' },
  // forwardRef, not a direct reference: entry-duplicates renders entry-row for
  // its popover card, so a plain reference here would resolve
  // EntryDuplicatesComponent mid-import-cycle and read as undefined.
  imports: [
    OpensEntryDirective,
    EntrySourceComponent,
    MarkedTextComponent,
    EntryMetaComponent,
    forwardRef(() => EntryDuplicatesComponent),
    RenditionsDirective,
    ShortBadgeComponent,
    LinkCardComponent,
    ThreadLineComponent,
    ThreadLinePostComponent,
    ThreadCountComponent,
    StorySharersComponent,
    SocialTextComponent,
  ],
  templateUrl: './entry-row.component.html',
  styleUrl: './entry-row.component.scss',
})
export class EntryRowComponent {
  protected readonly coverBoxSizes = COVER_BOX_SIZES;
  protected readonly leadOf = leadOf;
  readonly entry = input.required<EntryDto>();
  protected readonly story = injectStory();
  readonly imageSide = input<'left' | 'right'>('right');
  readonly tags = input<SubscriptionTagDto[]>([]);
  /** The current search's words, marked inside the title and the snippet.
   *  Empty outside a search, where nothing is marked. */
  readonly terms = input<string[]>([]);
  /** Whether anything can be marked at all. Outside a search — every list but
   *  one — the template renders plain interpolation instead of two
   *  `<app-marked-text>` instances per row, so the ordinary list pays nothing
   *  for a feature it never uses. */
  protected readonly total = computed(() => this.entry().threadLength);

  readonly imgError = signal(false);
  // The entry's image, from the same shared helper the magazine uses: the
  // persisted hero when present, else an inline <img>. One source of truth, so
  // a picture never shows in one view and hides in another.
  readonly image = computed(() => entryImage(this.entry())?.url ?? null);
  readonly showImage = computed(() => !!this.image() && !this.imgError());
  readonly portraitRatio = computed(() => portraitCoverRatio(this.entry()));
  readonly isPost = computed(() => isPost(this.entry()));
  readonly headline = computed(() => entryHeadline(this.entry()));
  readonly snippet = computed(() => entryDek(this.entry()));
  readonly unreadMark = computed(() => showsUnreadMark(this.entry(), this.story()));
  private readonly language = inject(LanguageService);
  readonly when = computed(() => entryRelativeTime(this.entry(), this.language.lang()));
  protected readonly isRisingPost = injectIsRisingPost(this.entry);

  // Reset the failed-image flag whenever the row is reused for a different entry.
  private readonly _resetOnEntryChange = effect(() => {
    this.entry();
    this.imgError.set(false);
  });
}
