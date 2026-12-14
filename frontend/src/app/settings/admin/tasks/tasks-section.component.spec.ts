import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../../core/api';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { PlannedTaskDto } from '../../../admin/admin.models';
import { TasksSectionComponent } from './tasks-section.component';

const BASE = 'https://api.test';
const ENDPOINT = `${BASE}/api/admin/tasks`;

describe('TasksSectionComponent', () => {
  let http: HttpTestingController;

  function mount(): ComponentFixture<TasksSectionComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [TasksSectionComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: BASE },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(TasksSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  function show(tasks: PlannedTaskDto[]): ComponentFixture<TasksSectionComponent> {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush({ tasks });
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
      keptUpAt: '2026-12-14T09:59:00+00:00',
      keptUpMillis: 1200,
      missedAt: null,
      missReason: null,
      missesSinceKeptUp: 0,
      failedAt: null,
      failureMessage: null,
      backlogs: [],
      ...overrides,
    };
  }

  function text(element: Element | null): string {
    return element?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
  }

  function rows(fixture: ComponentFixture<TasksSectionComponent>): HTMLElement[] {
    return Array.from(fixture.nativeElement.querySelectorAll('tbody tr'));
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

  it('shows each further backlog on a sub-row', () => {
    const fixture = show([
      task({
        task: 'recommendation_runs_advance',
        backlogs: [
          { queue: 'recommendation_runs', waiting: 3, oldestQueuedAt: '2026-12-14T07:00:00+00:00' },
          { queue: 'profile_runs', waiting: 2, oldestQueuedAt: null },
        ],
      }),
    ]);

    const [main, sub] = rows(fixture);
    expect(rows(fixture)).toHaveLength(2);
    expect(text(main.querySelector('th[scope=row]'))).toBe(
      'Advance recommendation runs Recommendation runs',
    );
    expect(text(main.querySelector('.waiting'))).toBe('3');
    expect(text(main.querySelector('.oldest'))).toBe('3 hr. ago');
    expect(sub.classList).toContain('backlog');
    expect(text(sub.querySelector('th[scope=row]'))).toBe('Profile runs');
    expect(text(sub.querySelector('.waiting'))).toBe('2');
    expect(text(sub.querySelector('.expected'))).toBe('');
    expect(text(sub.querySelector('.oldest'))).toBe('—');
    expect(text(sub.querySelector('.status'))).toBe('');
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

  it('marks a late task and shows its misses and reason', () => {
    const fixture = show([
      task({
        status: 'late',
        missedAt: '2026-12-14T09:55:00+00:00',
        missReason: 'no_time_left',
        missesSinceKeptUp: 4,
      }),
    ]);

    const status = rows(fixture)[0].querySelector('.status')!;
    expect(status.classList).toContain('late');
    expect(text(status.querySelector('.verdict'))).toBe('Late');
    expect(text(status.querySelector('.misses'))).toBe('Missed 4× (no time left)');
  });

  it('marks a task whose backlog piles up', () => {
    const fixture = show([task({ status: 'piling_up' })]);

    const status = rows(fixture)[0].querySelector('.status')!;
    expect(status.classList).toContain('piling-up');
    expect(text(status.querySelector('.verdict'))).toBe('Piling up');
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

    const status = rows(fixture)[0].querySelector('.status')!;
    expect(status.classList).toContain('failing');
    expect(text(status.querySelector('.verdict'))).toBe('Failing');
    expect(text(status.querySelector('.failure'))).toBe('Connection refused');
    expect(status.querySelector('.misses')).toBeNull();
  });

  it('says a failing task reported a failure when it left no message', () => {
    const fixture = show([
      task({ status: 'failing', failedAt: '2026-12-14T09:59:30+00:00', failureMessage: null }),
    ]);

    expect(text(rows(fixture)[0].querySelector('.status .failure'))).toBe('Reported a failure');
  });

  it('shows not finished for a run started after its last finish', () => {
    const fixture = show([
      task({ startedAt: '2026-12-14T09:59:50+00:00', finishedAt: '2026-12-14T09:59:00+00:00' }),
      task({ task: 'digests', startedAt: '2026-12-14T09:59:50+00:00', finishedAt: null }),
      task({ task: 'trending' }),
    ]);

    const notes = rows(fixture).map((row) => text(row.querySelector('.unfinished')));
    expect(notes).toEqual(['Not finished', 'Not finished', '']);
  });

  it('says never for a task that has not kept up yet', () => {
    const fixture = show([task({ keptUpAt: null, startedAt: null, finishedAt: null })]);

    expect(text(rows(fixture)[0].querySelector('.kept-up'))).toBe('Never');
  });

  it('reloads on refresh', () => {
    const fixture = show([]);
    fixture.nativeElement.querySelector('.refresh button').click();
    http.expectOne(ENDPOINT).flush({ tasks: [task({})] });
    fixture.detectChanges();

    expect(rows(fixture)).toHaveLength(1);
  });

  it('shows an error banner when loading fails', () => {
    const fixture = mount();
    http.expectOne(ENDPOINT).flush(null, { status: 500, statusText: 'Server Error' });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-error-banner')).not.toBeNull();
  });
});
