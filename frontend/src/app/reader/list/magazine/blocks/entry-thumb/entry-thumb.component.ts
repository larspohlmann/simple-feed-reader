import { ChangeDetectionStrategy, Component } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryImageBlockBase } from '../../entry-image-block-base';
import { RenditionsDirective } from '../../../renditions.directive';
import { COVER_BOX_SIZES } from '../../../rendition-sizes';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { HashtagTextComponent } from '../../../../hashtag-text/hashtag-text.component';

@Component({
  selector: 'app-entry-thumb',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    RenditionsDirective,
    HashtagTextComponent,
  ],
  templateUrl: './entry-thumb.component.html',
  styleUrl: './entry-thumb.component.scss',
})
export class EntryThumbComponent extends EntryImageBlockBase {
  protected readonly coverBoxSizes = COVER_BOX_SIZES;
}
