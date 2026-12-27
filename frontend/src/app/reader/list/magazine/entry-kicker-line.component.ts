import { Component, computed, inject, input } from '@angular/core';
import { EntryDto } from '../../models';
import { publishedOrCreated, relativeTime, relativeTimeNarrow } from '../../format';
import { LanguageService } from '../../../core/i18n/language.service';
import { EntrySourceComponent } from '../../entry/entry-source/entry-source.component';
import { showsUnreadMark } from '../../trending/story';
import { injectStory } from '../../trending/story-context';
import { injectIsRisingPost } from '../../trending/rising-post';

/**
 * The one-line attribution every magazine block carries: unread dot, favicon,
 * source name, relative time. Owned here,
 * not repeated per block, to keep the single-line guarantee in one place —
 * seven copies once let `flex: none` on the dot go missing from two of them
 * (#155).
 */
@Component({
  selector: 'app-entry-kicker-line',
  imports: [EntrySourceComponent],
  templateUrl: './entry-kicker-line.component.html',
  styleUrl: './entry-kicker-line.component.scss',
})
export class EntryKickerLineComponent {
  readonly entry = input.required<EntryDto>();
  private readonly story = injectStory();
  /** Off inside a source group, whose header already names the source. */
  readonly showSource = input(true);
  /** The hero's larger type carries a larger mark. */
  readonly faviconSize = input(12);

  private readonly language = inject(LanguageService);
  private readonly publishedOrCreated = computed(() => publishedOrCreated(this.entry()));
  readonly when = computed(() => relativeTime(this.publishedOrCreated(), this.language.lang()));
  /** The same instant, narrow ("15d ago"), for a card too tight for `when`'s
   *  full label — a CSS container query picks between the two (#769). */
  readonly whenNarrow = computed(() =>
    relativeTimeNarrow(this.publishedOrCreated(), this.language.lang()),
  );
  protected readonly isRisingPost = injectIsRisingPost(this.entry);
  readonly unreadMark = computed(() => showsUnreadMark(this.entry(), this.story()));
}
