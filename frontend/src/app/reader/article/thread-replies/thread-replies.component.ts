import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { EntryDto } from '../../models';
import { mediumRatio } from '../../entry-medium';
import { LinkCardComponent } from '../../link-card/link-card.component';
import { PostMediaComponent } from '../../media/post-media/post-media.component';
import { ThreadLineComponent } from '../../../shared/thread-line/thread-line.component';
import { ThreadLinePostComponent } from '../../../shared/thread-line/thread-line-post.component';
import { ThreadCountComponent } from '../../../shared/thread-line/thread-count.component';
import { ServerHtmlDirective } from '../../../shared/server-html/server-html.directive';
import { SelectionRegionDirective } from '../selection-share/selection-region.directive';
import { LinkRegionDirective } from '../link-menu/link-region.directive';

@Component({
  selector: 'app-thread-replies',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    SelectionRegionDirective,
    LinkRegionDirective,
    LinkCardComponent,
    PostMediaComponent,
    TranslocoPipe,
    ThreadLineComponent,
    ThreadLinePostComponent,
    ThreadCountComponent,
    ServerHtmlDirective,
  ],
  templateUrl: './thread-replies.component.html',
  styleUrl: './thread-replies.component.scss',
})
export class ThreadRepliesComponent {
  readonly entry = input.required<EntryDto>();

  protected readonly total = computed(() => this.entry().threadLength);

  protected ratioOf(media: EntryDto['thread'][number]['media']): number {
    return mediumRatio(media[0]);
  }
}
