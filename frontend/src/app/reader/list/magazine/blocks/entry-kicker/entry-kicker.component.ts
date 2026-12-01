import { ChangeDetectionStrategy, Component } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryBlockBase } from '../../entry-block-base';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { HashtagTextComponent } from '../../../../hashtag-text/hashtag-text.component';

@Component({
  selector: 'app-entry-kicker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    HashtagTextComponent,
  ],
  templateUrl: './entry-kicker.component.html',
  styleUrl: './entry-kicker.component.scss',
})
export class EntryKickerComponent extends EntryBlockBase {}
