import { ChangeDetectionStrategy, Component, input, output, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { EntryCommentDto } from '../../entry-comment';
import { VotePillComponent } from '../../vote-pill/vote-pill.component';
import { ConnectivityService } from '../../../offline/connectivity.service';

/** A comment's byline extras: its read-only score, and the delete for the reader's own reply. */
@Component({
  selector: 'app-comment-actions',
  imports: [TranslocoPipe, IconComponent, IconButtonDirective, VotePillComponent],
  templateUrl: './comment-actions.component.html',
  styleUrl: './comment-actions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CommentActionsComponent {
  protected readonly offline = inject(ConnectivityService).offline;
  readonly comment = input.required<EntryCommentDto>();
  readonly deletable = input(false);
  readonly deleteRequested = output<void>();
}
