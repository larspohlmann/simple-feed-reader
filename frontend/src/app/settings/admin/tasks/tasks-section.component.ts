import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { AdminApi } from '../../../admin/admin-api';
import { PlannedTaskDto, TaskBacklogDto } from '../../../admin/admin.models';
import { Problem, parseProblem } from '../../../core/problem';
import { LanguageService } from '../../../core/i18n/language.service';
import { relativeTime } from '../../../reader/format';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../../shared/settings/stack/settings-stack.component';
import { SkeletonComponent } from '../../../shared/skeleton/skeleton.component';

const MINUTE = 60;
const HOUR = 3_600;
const DAY = 86_400;

export interface IntervalLabel {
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
  ],
  templateUrl: './tasks-section.component.html',
  styleUrl: './tasks-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TasksSectionComponent {
  private readonly api = inject(AdminApi);
  private readonly language = inject(LanguageService);

  readonly tasks = signal<PlannedTaskDto[]>([]);
  readonly loading = signal(false);
  readonly error = signal<Problem | null>(null);

  constructor() {
    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.api.tasks().subscribe({
      next: (response) => {
        this.tasks.set(response.tasks);
        this.loading.set(false);
      },
      error: (failure: HttpErrorResponse) => {
        this.error.set(parseProblem(failure));
        this.loading.set(false);
      },
    });
  }

  formatInterval(seconds: number): IntervalLabel {
    if (seconds === DAY) return { key: 'settings.tasks.daily', params: {} };
    if (seconds === HOUR) return { key: 'settings.tasks.hourly', params: {} };
    if (seconds === MINUTE) return { key: 'settings.tasks.everyMinute', params: {} };
    return { key: 'settings.tasks.every', params: { interval: this.formatSpan(seconds) } };
  }

  formatAgo(iso: string | null): string {
    return iso === null ? '—' : relativeTime(iso, this.language.lang());
  }

  isUnfinished(task: PlannedTaskDto): boolean {
    if (task.startedAt === null) return false;
    return task.finishedAt === null || Date.parse(task.startedAt) > Date.parse(task.finishedAt);
  }

  furtherBacklogs(task: PlannedTaskDto): TaskBacklogDto[] {
    return task.backlogs.slice(1);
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
