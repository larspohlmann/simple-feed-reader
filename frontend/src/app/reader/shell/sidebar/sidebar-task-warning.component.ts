import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { WarningBoxComponent } from '../../../shared/warning-box/warning-box.component';
import { OverdueTasksStore } from '../../state/overdue-tasks.store';

/** The sidebar's line about background tasks without a good run, linking to their settings (#3342). */
@Component({
  selector: 'app-sidebar-task-warning',
  imports: [RouterLink, TranslocoPipe, WarningBoxComponent],
  templateUrl: './sidebar-task-warning.component.html',
  styleUrl: './sidebar-task-warning.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SidebarTaskWarningComponent {
  protected readonly overdueTasks = inject(OverdueTasksStore);

  constructor() {
    this.overdueTasks.reloadIfStale();
  }
}
