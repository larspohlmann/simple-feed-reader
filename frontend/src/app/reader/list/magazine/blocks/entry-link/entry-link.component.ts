import { ChangeDetectionStrategy, Component, computed, input, linkedSignal } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryBlockBase } from '../../entry-block-base';
import { LinkCardComponent } from '../../../../link-card/link-card.component';
import { LinkCoverComponent } from '../../../../link-card/link-cover.component';
import { LinkCardPlaceholderComponent } from '../../../../link-card/link-card-placeholder.component';
import { suitsLinkCover } from '../../magazine-backdrop';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { injectStory } from '../../../../trending/story-context';
import { sharedArticleCard } from '../../../../trending/shared-article-card';
import { leadOf } from '../../../../state/list-item';
import { withoutLinkLines } from '../../../../entry/entry-text';
import { SocialTextComponent } from '../../../../social-text/social-text.component';

@Component({
  selector: 'app-entry-link',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    LinkCardComponent,
    LinkCoverComponent,
    LinkCardPlaceholderComponent,
    SocialTextComponent,
  ],
  templateUrl: './entry-link.component.html',
  styleUrl: './entry-link.component.scss',
})
export class EntryLinkComponent extends EntryBlockBase {
  readonly layout = input<'card' | 'cover'>('card');
  private readonly firstCard = computed(() => this.entry().linkCards.at(0) ?? null);
  protected readonly pictureFailed = linkedSignal({
    source: this.firstCard,
    computation: () => false,
  });
  protected readonly shared = computed(() => {
    const card = this.firstCard();
    return card && this.pictureFailed() ? { ...card, imageUrl: null } : card;
  });
  protected readonly isCover = computed(() => {
    const card = this.shared();
    return this.layout() === 'cover' && card !== null && suitsLinkCover(card);
  });
  private readonly story = injectStory();
  /** A Trending row no followed outlet carries is the article its posts share: the card heads it (#2229). */
  protected readonly ledByItsCard = computed(() => {
    const story = this.story();
    return story ? sharedArticleCard(leadOf(story)) !== null : false;
  });
  protected readonly title = computed(() => this.withoutLinkLinesBesideCard(this.headline()));
  protected readonly dek = computed(() => this.withoutLinkLinesBesideCard(this.snippet()));

  private withoutLinkLinesBesideCard(text: string): string {
    return this.entry().linkCards.length > 0 ? withoutLinkLines(text) : text;
  }
}
