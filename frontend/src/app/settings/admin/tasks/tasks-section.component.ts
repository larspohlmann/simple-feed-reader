import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { AdminApi } from '../../../admin/admin-api';
import { PlannedTaskDto, StoppedDriverDto, TaskBacklogDto } from '../../../admin/admin.models';
import { Problem, parseProblem } from '../../../core/problem';
import { ActiveDictionary } from '../../../core/i18n/active-dictionary';
import { LanguageService } from '../../../core/i18n/language.service';
import { relativeTime } from '../../../reader/format';
import { OverdueTasksStore } from '../../../reader/state/overdue-tasks.store';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../../shared/settings/stack/settings-stack.component';
import { SkeletonComponent } from '../../../shared/skeleton/skeleton.component';
import { WarningBoxComponent } from '../../../shared/warning-box/warning-box.component';
import {
  TaskSort,
  TaskSortColumn,
  TaskVerdict,
  isDescendingByDefault,
  sortTasks,
  taskVerdict,
  waitingTotal,
} from './tasks-sort';

const MINUTE = 60;
const HOUR = 3_600;
const DAY = 86_400;

export interface TaskColumn {
  column: TaskSortColumn;
  cssClass: string;
}

const COLUMNS: readonly TaskColumn[] = [
  { column: 'status', cssClass: 'status' },
  { column: 'task', cssClass: 'task' },
  { column: 'expected', cssClass: 'expected' },
  { column: 'keptUp', cssClass: 'kept-up' },
  { column: 'waiting', cssClass: 'waiting' },
  { column: 'oldest', cssClass: 'oldest' },
];

export interface TranslatedText {
  key: string;
  params: Record<string, string>;
}

@Component({
  selector: 'app-tasks-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsStackComponent,
    SkeletonComponent,
    TranslocoPipe,
    WarningBoxComponent,
  ],
  templateUrl: './tasks-section.component.html',
  styleUrl: './tasks-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TasksSectionComponent {
  private readonly api = inject(AdminApi);
  private readonly dictionary = inject(ActiveDictionary);
  private readonly language = inject(LanguageService);
  private readonly overdueTasks = inject(OverdueTasksStore);
  private readonly transloco = inject(TranslocoService);

  readonly columns = COLUMNS;
  readonly tasks = signal<PlannedTaskDto[]>([]);
  readonly stopped = signal<StoppedDriverDto | null>(null);
  readonly sort = signal<TaskSort>({ column: 'status', reversed: false });
  readonly sortedTasks = computed(() =>
    sortTasks(this.tasks(), this.sort(), (task) => this.translateName(task)),
  );
  readonly warning = computed(() => this.buildWarning());
  readonly loading = signal(false);
  readonly error = signal<Problem | null>(null);

  constructor() {
    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.overdueTasks.reloadIfStale();
    this.api.tasks().subscribe({
      next: (response) => {
        this.tasks.set(response.tasks);
        this.stopped.set(response.stopped);
        this.loading.set(false);
      },
      error: (failure: HttpErrorResponse) => {
        this.error.set(parseProblem(failure));
        this.loading.set(false);
      },
    });
  }

  sortBy(column: TaskSortColumn): void {
    const current = this.sort();
    this.sort.set({ column, reversed: current.column === column && !current.reversed });
  }

  formatSortMark(column: TaskSortColumn): string {
    const current = this.sort();
    if (current.column !== column) return '⇅';
    return current.reversed ? '▴' : '▾';
  }

  ariaSort(column: TaskSortColumn): 'ascending' | 'descending' | null {
    const current = this.sort();
    if (current.column !== column) return null;
    return isDescendingByDefault(column) !== current.reversed ? 'descending' : 'ascending';
  }

  verdict(task: PlannedTaskDto): TaskVerdict {
    return taskVerdict(task);
  }

  waitingTotal(backlogs: readonly TaskBacklogDto[]): number | null {
    return waitingTotal(backlogs);
  }

  formatInterval(seconds: number): TranslatedText {
    if (seconds === DAY) return { key: 'settings.tasks.daily', params: {} };
    if (seconds === HOUR) return { key: 'settings.tasks.hourly', params: {} };
    if (seconds === MINUTE) return { key: 'settings.tasks.everyMinute', params: {} };
    return { key: 'settings.tasks.every', params: { interval: this.formatSpan(seconds) } };
  }

  formatAgo(iso: string): string {
    return relativeTime(iso, this.language.lang());
  }

  private buildWarning(): TranslatedText | null {
    const overdue = this.tasks().filter((task) => task.overdue);
    if (overdue.length === 0) return null;
    const stopped = this.stopped();
    if (stopped !== null) {
      return {
        key: `settings.tasks.warning.stopped.${stopped.driver}`,
        params: { ago: this.formatAgo(stopped.since) },
      };
    }
    return {
      key: `settings.tasks.warning.${overdue.length === 1 ? 'stuckOne' : 'stuck'}`,
      params: {
        count: String(overdue.length),
        tasks: overdue.map((task) => this.translateName(task)).join(', '),
      },
    };
  }

  private translateName(task: PlannedTaskDto): string {
    this.dictionary.loaded();
    return this.transloco.translate(`settings.tasks.name.${task.task}`);
  }

  private formatSpan(seconds: number): string {
    if (seconds % DAY === 0) return this.formatUnit(seconds / DAY, 'day');
    if (seconds % HOUR === 0) return this.formatUnit(seconds / HOUR, 'hour');
    if (seconds % MINUTE === 0) return this.formatUnit(seconds / MINUTE, 'minute');
    return this.formatUnit(seconds, 'second');
  }

  private formatUnit(value: number, unit: 'day' | 'hour' | 'minute' | 'second'): string {
    return new Intl.NumberFormat(this.language.lang(), {
      style: 'unit',
      unit,
      unitDisplay: 'short',
    }).format(value);
  }
}
