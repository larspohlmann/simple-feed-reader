import { ChangeDetectionStrategy, Component, computed } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryImageBlockBase } from '../../entry-image-block-base';
import { RenditionsDirective } from '../../../renditions.directive';
import { coverAspectRatio } from '../../../preview-image';
import { backdropSizes } from '../../../rendition-sizes';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { FitTitleDirective } from '../../../../../shared/fit-title/fit-title.directive';
import { SocialTextComponent } from '../../../../social-text/social-text.component';

const ASSUMED_RATIO = 1.5;

@Component({
  selector: 'app-entry-backdrop',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    FitTitleDirective,
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    RenditionsDirective,
    SocialTextComponent,
  ],
  templateUrl: './entry-backdrop.component.html',
  styleUrl: './entry-backdrop.component.scss',
})
export class EntryBackdropComponent extends EntryImageBlockBase {
  protected readonly renditionSizes = computed(() =>
    backdropSizes(coverAspectRatio(this.entry()) ?? ASSUMED_RATIO),
  );
}
