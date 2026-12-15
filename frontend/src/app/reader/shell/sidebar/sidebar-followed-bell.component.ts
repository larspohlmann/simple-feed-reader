import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { pluralKey } from '../../../core/i18n/plural-key';
import { badgeCount } from '../../../shared/badge-count';
import { IconComponent } from '../../../shared/icon/icon.component';

/** The bell leading a followed story, or their head, with what joined since the last visit as a bubble (#2982). */
@Component({
  selector: 'app-sidebar-followed-bell',
  imports: [TranslocoPipe, IconComponent],
  templateUrl: './sidebar-followed-bell.component.html',
  styleUrl: './sidebar-followed-bell.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SidebarFollowedBellComponent {
  readonly newCount = input.required<number>();

  protected readonly badgeText = computed(() => badgeCount(this.newCount()));
  protected readonly labelKey = computed(() =>
    pluralKey('reader.followedStoryNew', this.newCount()),
  );
}
