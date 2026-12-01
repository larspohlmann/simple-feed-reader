import { ChangeDetectionStrategy, Component } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryImageBlockBase } from '../../entry-image-block-base';
import { RenditionsDirective } from '../../../renditions.directive';
import { FULL_COLUMN_SIZES } from '../../../rendition-sizes';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { HashtagTextComponent } from '../../../../hashtag-text/hashtag-text.component';

@Component({
  selector: 'app-entry-wide',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    RenditionsDirective,
    HashtagTextComponent,
  ],
  templateUrl: './entry-wide.component.html',
  styleUrl: './entry-wide.component.scss',
})
export class EntryWideComponent extends EntryImageBlockBase {
  protected readonly fullColumnSizes = FULL_COLUMN_SIZES;
}
