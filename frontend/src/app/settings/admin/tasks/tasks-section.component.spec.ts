import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../../core/api';
import { TranslocoService } from '@jsverse/transloco';
import {
  provideFeatureCountStubs,
  stubOverdueTasks,
} from '../../../../testing/feature-count-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { PlannedTaskDto, StoppedDriverDto } from '../../../admin/admin.models';
import { TasksSectionComponent } from './tasks-section.component';

const BASE = 'https://api.test';
const ENDPOINT = `${BASE}/api/admin/tasks`;

describe('TasksSectionComponent', () => {
  let http: HttpTestingController;
  let overdueTasks: ReturnType<typeof stubOverdueTasks>;

  function mount(): ComponentFixture<TasksSectionComponent> {
    TestBed.resetTestingModule();
    overdueTasks = stubOverdueTasks();
    TestBed.configureTestingModule({
      imports: [TasksSectionComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: BASE },
        provideFeatureCountStubs({ overdueTasks }),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(TasksSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  function show(
    tasks: PlannedTaskDto[],
    stopped: StoppedDriverDto | null = null,
  ): ComponentFixture<TasksSectionComponent> {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush({ tasks, stopped });
    fixture.detectChanges();
    return fixture;
  }

  function task(overrides: Partial<PlannedTaskDto>): PlannedTaskDto {
    return {
      task: 'refresh',
      status: 'on_time',
      expectedSeconds: 300,
      driver: 'scheduler',
      startedAt: '2026-12-14T09:58:00+00:00',
      finishedAt: '2026-12-14T09:59:00+00:00',
      unfinished: false,
      keptUpAt: '2026-12-14T09:59:00+00:00',
      keptUpMillis: 1200,
      missedAt: null,
      missReason: null,
      missesSinceKeptUp: 0,
      failedAt: null,
      failureMessage: null,
      backlogs: [],
      overdue: false,
      ...overrides,
    };
  }

  function text(element: Element | null): string {
    return element?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
  }

  function rows(fixture: ComponentFixture<TasksSectionComponent>): HTMLElement[] {
    return Array.from(fixture.nativeElement.querySelectorAll('tbody tr'));
  }

  function names(fixture: ComponentFixture<TasksSectionComponent>): string[] {
    return rows(fixture)
      .filter((row) => !row.classList.contains('backlog'))
      .map((row) => text(row.querySelector('th[scope=row]')));
  }

  function header(fixture: ComponentFixture<TasksSectionComponent>, cssClass: string): HTMLElement {
    return fixture.nativeElement.querySelector(`thead th.${cssClass}`);
  }

  function clickHeader(fixture: ComponentFixture<TasksSectionComponent>, cssClass: string): void {
    header(fixture, cssClass).querySelector('button')!.click();
    fixture.detectChanges();
  }

  beforeEach(() => {
    jest.useFakeTimers({ now: new Date('2026-12-14T10:00:00Z') });
  });

  afterEach(() => {
    http.verify();
    jest.useRealTimers();
  });

  it('renders one row per task in server order', () => {
    const fixture = show([
      task({ task: 'refresh' }),
      task({ task: 'digests', expectedSeconds: 86400 }),
      task({ task: 'maintenance_tick', expectedSeconds: 60 }),
    ]);

    const names = rows(fixture).map((row) => text(row.querySelector('th[scope=row]')));
    expect(names).toEqual(['Feed refresh', 'Digests', 'Maintenance tick']);
    expect(text(rows(fixture)[0].querySelector('.expected'))).toBe('every 5 min');
    expect(text(rows(fixture)[1].querySelector('.expected'))).toBe('daily');
    expect(text(rows(fixture)[0].querySelector('.kept-up'))).toBe('1 min. ago');
  });

  it('shows the expected interval in words', () => {
    const fixture = show([
      task({ task: 'recommendation_runs_advance', expectedSeconds: 10 }),
      task({ task: 'link_cards', expectedSeconds: 60 }),
      task({ task: 'refresh', expectedSeconds: 300 }),
      task({ task: 'digests', expectedSeconds: 3600 }),
      task({ task: 'planner_statistics', expectedSeconds: 86400 }),
    ]);

    const intervals = rows(fixture).map((row) => text(row.querySelector('.expected')));
    expect(intervals).toEqual(['every 10 sec', 'every minute', 'every 5 min', 'hourly', 'daily']);
  });

  it('shows every backlog of a task with several queues on its own row', () => {
    const fixture = show([
      task({
        task: 'recommendation_runs_advance',
        backlogs: [
          { queue: 'recommendation_runs', waiting: 3, oldestQueuedAt: '2026-12-14T07:00:00+00:00' },
          { queue: 'profile_runs', waiting: 2, oldestQueuedAt: null },
        ],
      }),
    ]);

    const [main, first, second] = rows(fixture);
    expect(rows(fixture)).toHaveLength(3);
    expect(text(main.querySelector('th[scope=row]'))).toBe('Advance recommendation runs');
    expect(text(main.querySelector('.waiting'))).toBe('');
    expect(text(main.querySelector('.oldest'))).toBe('');
    expect(first.classList).toContain('backlog');
    expect(text(first.querySelector('th[scope=row]'))).toBe('Recommendation runs');
    expect(text(first.querySelector('.waiting'))).toBe('3');
    expect(text(first.querySelector('.oldest'))).toBe('3 hr. ago');
    expect(text(second.querySelector('th[scope=row]'))).toBe('Profile runs');
    expect(text(second.querySelector('.waiting'))).toBe('2');
    expect(text(second.querySelector('.oldest'))).toBe('—');
    expect(text(second.querySelector('.status'))).toBe('');
    expect(text(second.querySelector('.expected'))).toBe('');
  });

  it('shows a dash for a task without backlog', () => {
    const fixture = show([
      task({
        backlogs: [{ queue: 'due_feeds', waiting: 5, oldestQueuedAt: null }],
      }),
      task({ task: 'digests', backlogs: [] }),
    ]);

    expect(text(rows(fixture)[0].querySelector('th[scope=row]'))).toBe('Feed refresh');
    expect(text(rows(fixture)[0].querySelector('.waiting'))).toBe('5');
    expect(text(rows(fixture)[1].querySelector('.waiting'))).toBe('—');
    expect(text(rows(fixture)[1].querySelector('.oldest'))).toBe('—');
  });

  it('shows a dash where nothing is waiting', () => {
    const fixture = show([
      task({ backlogs: [{ queue: 'due_feeds', waiting: 0, oldestQueuedAt: null }] }),
      task({
        task: 'recommendation_runs_advance',
        backlogs: [
          { queue: 'recommendation_runs', waiting: 0, oldestQueuedAt: null },
          { queue: 'profile_runs', waiting: 2, oldestQueuedAt: null },
        ],
      }),
    ]);

    const [single, , emptyQueue, busyQueue] = rows(fixture);
    expect(text(single.querySelector('.waiting'))).toBe('—');
    expect(text(emptyQueue.querySelector('.waiting'))).toBe('—');
    expect(text(busyQueue.querySelector('.waiting'))).toBe('2');
  });

  it('marks a late task and shows its misses and reason', () => {
    const fixture = show([
      task({
        status: 'late',
        missedAt: '2026-12-14T09:55:00+00:00',
        missReason: 'no_time_left',
        missesSinceKeptUp: 4,
      }),
    ]);

    const row = rows(fixture)[0];
    expect(row.classList).toContain('late');
    expect(text(row.querySelector('.status .verdict'))).toBe('Late');
    expect(text(row.querySelector('.task .misses'))).toBe('Missed 4× (no time left)');
  });

  it('marks a task whose backlog piles up', () => {
    const fixture = show([task({ status: 'piling_up' })]);

    const row = rows(fixture)[0];
    expect(row.classList).toContain('piling-up');
    expect(text(row.querySelector('.status .verdict'))).toBe('Piling up');
  });

  it('shows the misses without a reason when none was recorded', () => {
    const fixture = show([task({ status: 'late', missesSinceKeptUp: 2, missReason: null })]);

    expect(text(rows(fixture)[0].querySelector('.misses'))).toBe('Missed 2×');
  });

  it('shows the failure message of a failing task', () => {
    const fixture = show([
      task({
        status: 'failing',
        failedAt: '2026-12-14T09:59:30+00:00',
        failureMessage: 'Connection refused',
      }),
    ]);

    const row = rows(fixture)[0];
    expect(row.classList).toContain('failing');
    expect(text(row.querySelector('.status .verdict'))).toBe('Failing');
    expect(text(row.querySelector('.task .failure'))).toBe('Connection refused');
    expect(row.querySelector('.misses')).toBeNull();
  });

  it('says a failing task reported a failure when it left no message', () => {
    const fixture = show([
      task({ status: 'failing', failedAt: '2026-12-14T09:59:30+00:00', failureMessage: null }),
    ]);

    expect(text(rows(fixture)[0].querySelector('.task .failure'))).toBe('Reported a failure');
  });

  it('shows not finished for a run the backend calls unfinished', () => {
    const fixture = show([task({ unfinished: true }), task({ task: 'trending' })]);

    const notes = rows(fixture).map((row) => text(row.querySelector('.unfinished')));
    expect(notes).toEqual(['Not finished', '']);
  });

  it('says not run yet for an on-time task that never started', () => {
    const fixture = show([task({ keptUpAt: null, startedAt: null, finishedAt: null })]);

    const row = rows(fixture)[0];
    expect(row.classList).toContain('not-run');
    expect(text(row.querySelector('.status .verdict'))).toBe('Not run yet');
    expect(text(row.querySelector('.kept-up'))).toBe('—');
  });

  it('keeps on time for a task that started but has not kept up yet', () => {
    const fixture = show([task({ keptUpAt: null })]);

    expect(text(rows(fixture)[0].querySelector('.status .verdict'))).toBe('On time');
    expect(text(rows(fixture)[0].querySelector('.kept-up'))).toBe('—');
  });

  it('sorts by status, worst first, until a header is clicked', () => {
    const fixture = show([
      task({ task: 'digests', startedAt: null, keptUpAt: null }),
      task({ task: 'refresh' }),
      task({ task: 'trending', status: 'piling_up' }),
      task({ task: 'story_ai', status: 'failing' }),
      task({ task: 'transcripts', status: 'late' }),
    ]);

    expect(names(fixture)).toEqual([
      'Story titles',
      'Transcripts',
      'Trending',
      'Feed refresh',
      'Digests',
    ]);
    expect(header(fixture, 'status').getAttribute('aria-sort')).toBe('ascending');
    expect(text(header(fixture, 'status').querySelector('.sort-mark'))).toBe('▾');
    expect(text(header(fixture, 'task').querySelector('.sort-mark'))).toBe('⇅');
    expect(header(fixture, 'task').hasAttribute('aria-sort')).toBe(false);
  });

  it('sorts by the clicked column and reverses on a second click', () => {
    const fixture = show([
      task({ task: 'trending', expectedSeconds: 300 }),
      task({ task: 'digests', expectedSeconds: 3600 }),
      task({ task: 'link_cards', expectedSeconds: 60 }),
    ]);

    clickHeader(fixture, 'task');
    expect(names(fixture)).toEqual(['Digests', 'Link cards', 'Trending']);
    expect(header(fixture, 'task').getAttribute('aria-sort')).toBe('ascending');

    clickHeader(fixture, 'task');
    expect(names(fixture)).toEqual(['Trending', 'Link cards', 'Digests']);
    expect(header(fixture, 'task').getAttribute('aria-sort')).toBe('descending');
    expect(text(header(fixture, 'task').querySelector('.sort-mark'))).toBe('▴');

    clickHeader(fixture, 'expected');
    expect(names(fixture)).toEqual(['Link cards', 'Trending', 'Digests']);
    expect(text(header(fixture, 'task').querySelector('.sort-mark'))).toBe('⇅');
  });

  it("keeps a task's queue rows under it when sorting by waiting", () => {
    const fixture = show([
      task({
        task: 'refresh',
        backlogs: [{ queue: 'due_feeds', waiting: 4, oldestQueuedAt: null }],
      }),
      task({
        task: 'recommendation_runs_advance',
        backlogs: [
          { queue: 'recommendation_runs', waiting: 3, oldestQueuedAt: null },
          { queue: 'profile_runs', waiting: 2, oldestQueuedAt: null },
        ],
      }),
      task({ task: 'digests' }),
    ]);

    clickHeader(fixture, 'waiting');

    expect(rows(fixture).map((row) => text(row.querySelector('th[scope=row]')))).toEqual([
      'Advance recommendation runs',
      'Recommendation runs',
      'Profile runs',
      'Feed refresh',
      'Digests',
    ]);
    expect(header(fixture, 'waiting').getAttribute('aria-sort')).toBe('descending');
  });

  it('reloads on refresh', () => {
    const fixture = show([]);
    fixture.nativeElement.querySelector('.refresh button').click();
    http.expectOne(ENDPOINT).flush({ tasks: [task({})], stopped: null });
    fixture.detectChanges();

    expect(rows(fixture)).toHaveLength(1);
  });

  it('shows an error banner when loading fails', () => {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush(null, { status: 500, statusText: 'Server Error' });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-error-banner')).not.toBeNull();
  });

  function warning(fixture: ComponentFixture<TasksSectionComponent>): Element | null {
    return fixture.nativeElement.querySelector('app-warning-box');
  }

  function stoppedBy(driver: StoppedDriverDto['driver']): StoppedDriverDto {
    return { driver, since: '2026-12-14T08:00:00+00:00' };
  }

  it('shows no warning while nothing is overdue, even when nothing runs', () => {
    const fixture = show([task({ status: 'late' })], stoppedBy('tick'));

    expect(warning(fixture)).toBeNull();
  });

  it('names the one stuck task above the table', () => {
    const fixture = show([task({ overdue: true }), task({ task: 'digests' })]);

    expect(text(warning(fixture)!.querySelector('.warning-text'))).toBe(
      '1 task has had no good run for over an hour: Feed refresh.',
    );
    expect(warning(fixture)!.nextElementSibling?.classList).toContain('scroll');
  });

  it('counts several stuck tasks and names them in the order of the answer', () => {
    const fixture = show([
      task({ task: 'refresh', overdue: true }),
      task({ task: 'digests' }),
      task({ task: 'link_cards', overdue: true, status: 'failing' }),
    ]);

    expect(text(warning(fixture))).toContain(
      '2 tasks have had no good run for over an hour: Feed refresh, Link cards.',
    );
  });

  it.each([
    ['tick', 'Check the cron job that calls the maintenance tick.'],
    ['scheduler', 'Check that the worker is running.'],
  ] as const)('says when the %s stopped instead of naming the tasks', (driver, advice) => {
    const fixture = show([task({ overdue: true })], stoppedBy(driver));

    expect(text(warning(fixture)!.querySelector('.warning-text'))).toBe(
      `The last background task ran 2 hr. ago. ${advice}`,
    );
  });

  it('keeps the menu icon in step: a load asks for the overdue count too', () => {
    const fixture = show([]);
    expect(overdueTasks.reloadIfStale).toHaveBeenCalledTimes(1);

    fixture.componentInstance.load();
    http.expectOne(ENDPOINT).flush({ tasks: [], stopped: null });

    expect(overdueTasks.reloadIfStale).toHaveBeenCalledTimes(2);
  });

  it('names the stuck tasks in a language that arrives later', () => {
    const fixture = show([task({ overdue: true })]);

    TestBed.inject(TranslocoService).setTranslation(
      { 'settings.tasks.name.refresh': 'Feed-Aktualisierung' },
      'en',
    );
    fixture.detectChanges();

    expect(text(fixture.nativeElement.querySelector('app-warning-box'))).toContain(
      'Feed-Aktualisierung',
    );
  });

  it('drops the warning once a refresh finds nothing overdue', () => {
    const fixture = show([task({ overdue: true })]);
    expect(warning(fixture)).not.toBeNull();

    fixture.nativeElement.querySelector('.refresh button').click();
    http.expectOne(ENDPOINT).flush({ tasks: [task({})], stopped: null });
    fixture.detectChanges();

    expect(rows(fixture)).toHaveLength(1);
    expect(warning(fixture)).toBeNull();
  });
});
