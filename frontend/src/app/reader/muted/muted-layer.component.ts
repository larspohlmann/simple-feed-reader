import { ChangeDetectionStrategy, Component, DestroyRef, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconButtonDirective } from '../../shared/icon-button/icon-button.directive';
import { IconComponent } from '../../shared/icon/icon.component';
import { EntryRowComponent } from '../list/entry-row/entry-row.component';
import { SubscriptionTagDto } from '../models';
import { ListCover } from '../shell/list-cover';
import { ListHeading } from '../shell/list-heading.service';
import { MutedOverlay } from '../shell/muted-overlay.service';
import { ListContext } from '../state/list-context';
import { MutedListContext } from './muted-list-context';

/** What a feed list's mutes hide, over that list (#2649): a plain column of rows, each naming its term. It covers the
 *  route's list, so an article opened from it reads its rows and Back returns here. */
@Component({
  selector: 'app-muted-layer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ButtonComponent,
    EntryRowComponent,
    ErrorBannerComponent,
    IconButtonDirective,
    IconComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './muted-layer.component.html',
  styleUrl: './muted-layer.component.scss',
  providers: [
    MutedListContext,
    { provide: ListContext, useExisting: MutedListContext },
    ListHeading,
  ],
})
export class MutedLayerComponent {
  readonly feedTags = input<Map<number, SubscriptionTagDto[]>>(new Map());

  protected readonly overlay = inject(MutedOverlay);
  protected readonly context = inject(MutedListContext);
  protected readonly heading = inject(ListHeading);

  constructor() {
    inject(ListCover).coverWith(
      { context: this.context, heading: this.heading, open: this.overlay.open },
      inject(DestroyRef),
    );
  }
}
