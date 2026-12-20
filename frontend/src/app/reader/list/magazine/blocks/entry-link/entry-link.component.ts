import { ChangeDetectionStrategy, Component, computed } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryBlockBase } from '../../entry-block-base';
import { LinkCardComponent } from '../../../../link-card/link-card.component';
import { LinkCardPlaceholderComponent } from '../../../../link-card/link-card-placeholder.component';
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
    LinkCardPlaceholderComponent,
    SocialTextComponent,
  ],
  templateUrl: './entry-link.component.html',
  styleUrl: './entry-link.component.scss',
})
export class EntryLinkComponent extends EntryBlockBase {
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
