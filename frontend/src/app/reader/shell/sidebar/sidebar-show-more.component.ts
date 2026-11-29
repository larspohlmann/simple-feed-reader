import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';

/** The "Show N more" / "Show less" link under a sidebar list capped by `limitSidebarRows`. */
@Component({
  selector: 'app-sidebar-show-more',
  imports: [TranslocoPipe, IconComponent],
  templateUrl: './sidebar-show-more.component.html',
  styleUrl: './sidebar-show-more.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SidebarShowMoreComponent {
  readonly expanded = input.required<boolean>();
  readonly hiddenCount = input.required<number>();

  readonly toggled = output();
}
