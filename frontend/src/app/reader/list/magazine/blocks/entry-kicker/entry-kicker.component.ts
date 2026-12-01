import { ChangeDetectionStrategy, Component } from '@angular/core';
import { EntryKickerLineComponent } from '../../entry-kicker-line.component';
import { EntryMetaComponent } from '../../../entry-meta/entry-meta.component';
import { MoreSourcesComponent } from '../../more-sources.component';
import { EntryBlockBase } from '../../entry-block-base';
import { OpensEntryDirective } from '../../../opens-entry.directive';
import { SocialTextComponent } from '../../../../social-text/social-text.component';

@Component({
  selector: 'app-entry-kicker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OpensEntryDirective,
    EntryKickerLineComponent,
    EntryMetaComponent,
    MoreSourcesComponent,
    SocialTextComponent,
  ],
  templateUrl: './entry-kicker.component.html',
  styleUrl: './entry-kicker.component.scss',
})
export class EntryKickerComponent extends EntryBlockBase {}
