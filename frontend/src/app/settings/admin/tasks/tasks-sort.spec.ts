import { PlannedTaskDto, PlannedTaskNameDto } from '../../../admin/admin.models';
import { TaskSortColumn, sortTasks, taskVerdict } from './tasks-sort';

function task(name: PlannedTaskNameDto, overrides: Partial<PlannedTaskDto> = {}): PlannedTaskDto {
  return {
    task: name,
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

function order(tasks: PlannedTaskDto[], column: TaskSortColumn, reversed = false): string[] {
  return sortTasks(tasks, { column, reversed }, (entry) => entry.task).map((entry) => entry.task);
}

function queued(waiting: number, oldestQueuedAt: string | null) {
  return { queue: 'due_feeds' as const, waiting, oldestQueuedAt };
}

describe('sortTasks', () => {
  it('ranks status worst first, with not-run tasks after on-time ones', () => {
    const tasks = [
      task('digests', { startedAt: null }),
      task('refresh'),
      task('trending', { status: 'piling_up' }),
      task('transcripts', { status: 'late' }),
      task('story_ai', { status: 'failing' }),
    ];

    expect(order(tasks, 'status')).toEqual([
      'story_ai',
      'transcripts',
      'trending',
      'refresh',
      'digests',
    ]);
  });

  it('keeps server order between tasks with an equal key', () => {
    expect(order([task('trending'), task('digests'), task('refresh')], 'status')).toEqual([
      'trending',
      'digests',
      'refresh',
    ]);
  });

  it('sorts names alphabetically and reverses them', () => {
    const tasks = [task('trending'), task('digests'), task('refresh')];

    expect(order(tasks, 'task')).toEqual(['digests', 'refresh', 'trending']);
    expect(order(tasks, 'task', true)).toEqual(['trending', 'refresh', 'digests']);
  });

  it('sorts the expected interval shortest first', () => {
    const tasks = [
      task('digests', { expectedSeconds: 3600 }),
      task('link_cards', { expectedSeconds: 60 }),
      task('refresh', { expectedSeconds: 300 }),
    ];

    expect(order(tasks, 'expected')).toEqual(['link_cards', 'refresh', 'digests']);
  });

  it('sorts last kept up most overdue first, never kept up last in both directions', () => {
    const tasks = [
      task('refresh', { keptUpAt: '2026-12-14T09:59:00+00:00' }),
      task('digests', { keptUpAt: null }),
      task('trending', { keptUpAt: '2026-12-14T08:00:00+00:00' }),
    ];

    expect(order(tasks, 'keptUp')).toEqual(['trending', 'refresh', 'digests']);
    expect(order(tasks, 'keptUp', true)).toEqual(['refresh', 'trending', 'digests']);
  });

  it('sorts waiting by the total across queues, most first, tasks without a queue last', () => {
    const tasks = [
      task('digests'),
      task('refresh', { backlogs: [queued(4, null)] }),
      task('link_cards', { backlogs: [queued(3, null), queued(2, null)] }),
    ];

    expect(order(tasks, 'waiting')).toEqual(['link_cards', 'refresh', 'digests']);
    expect(order(tasks, 'waiting', true)).toEqual(['refresh', 'link_cards', 'digests']);
  });

  it('sorts tasks with nothing waiting with those without a queue, last both ways', () => {
    const tasks = [
      task('transcripts', { backlogs: [queued(0, null)] }),
      task('digests'),
      task('refresh', { backlogs: [queued(4, null)] }),
      task('link_cards', { backlogs: [queued(0, null), queued(0, null)] }),
    ];

    expect(order(tasks, 'waiting')).toEqual(['refresh', 'transcripts', 'digests', 'link_cards']);
    expect(order(tasks, 'waiting', true)).toEqual([
      'refresh',
      'transcripts',
      'digests',
      'link_cards',
    ]);
  });

  it('sorts oldest by the oldest item across queues, empty queues last', () => {
    const tasks = [
      task('refresh', { backlogs: [queued(1, '2026-12-14T09:00:00+00:00')] }),
      task('digests', { backlogs: [queued(0, null)] }),
      task('link_cards', {
        backlogs: [queued(1, '2026-12-14T09:30:00+00:00'), queued(1, '2026-12-14T07:00:00+00:00')],
      }),
    ];

    expect(order(tasks, 'oldest')).toEqual(['link_cards', 'refresh', 'digests']);
  });
});

describe('taskVerdict', () => {
  it('calls an on-time task that never started not run', () => {
    expect(taskVerdict(task('digests', { startedAt: null }))).toBe('not_run');
    expect(taskVerdict(task('digests'))).toBe('on_time');
    expect(taskVerdict(task('digests', { startedAt: null, status: 'late' }))).toBe('late');
  });
});
