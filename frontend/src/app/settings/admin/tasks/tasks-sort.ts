import { PlannedTaskDto, PlannedTaskStatusDto, TaskBacklogDto } from '../../../admin/admin.models';

export type TaskSortColumn = 'status' | 'task' | 'expected' | 'keptUp' | 'waiting' | 'oldest';

export interface TaskSort {
  column: TaskSortColumn;
  reversed: boolean;
}

export type TaskVerdict = PlannedTaskStatusDto | 'not_run';

type SortKey = number | string | null;

const SEVERITY: Record<TaskVerdict, number> = {
  failing: 0,
  late: 1,
  piling_up: 2,
  on_time: 3,
  not_run: 4,
};

export function taskVerdict(task: PlannedTaskDto): TaskVerdict {
  return task.status === 'on_time' && task.startedAt === null ? 'not_run' : task.status;
}

/** Null when nothing waits, so an idle queue shows and sorts like a task without one. */
export function waitingTotal(backlogs: readonly TaskBacklogDto[]): number | null {
  const waiting = backlogs.reduce((total, backlog) => total + backlog.waiting, 0);
  return waiting === 0 ? null : waiting;
}

export function isDescendingByDefault(column: TaskSortColumn): boolean {
  return column === 'waiting';
}

export function sortTasks(
  tasks: readonly PlannedTaskDto[],
  sort: TaskSort,
  nameOf: (task: PlannedTaskDto) => string,
): PlannedTaskDto[] {
  const collator = new Intl.Collator(undefined, { sensitivity: 'base' });
  const keyOf = (task: PlannedTaskDto): SortKey => sortKey(task, sort.column, nameOf);
  const direction = sort.reversed ? -1 : 1;

  return [...tasks].sort((left, right) => {
    const leftKey = keyOf(left);
    const rightKey = keyOf(right);
    if (leftKey === null || rightKey === null) return compareMissing(leftKey, rightKey);
    const order =
      typeof leftKey === 'string' && typeof rightKey === 'string'
        ? collator.compare(leftKey, rightKey)
        : Number(leftKey) - Number(rightKey);
    return order * direction;
  });
}

function sortKey(
  task: PlannedTaskDto,
  column: TaskSortColumn,
  nameOf: (task: PlannedTaskDto) => string,
): SortKey {
  switch (column) {
    case 'status':
      return SEVERITY[taskVerdict(task)];
    case 'task':
      return nameOf(task);
    case 'expected':
      return task.expectedSeconds;
    case 'keptUp':
      return task.keptUpAt === null ? null : Date.parse(task.keptUpAt);
    case 'waiting': {
      const waiting = waitingTotal(task.backlogs);
      return waiting === null ? null : -waiting;
    }
    case 'oldest':
      return oldestQueuedTime(task);
  }
}

function oldestQueuedTime(task: PlannedTaskDto): number | null {
  const times = task.backlogs
    .map((backlog) => backlog.oldestQueuedAt)
    .filter((queuedAt): queuedAt is string => queuedAt !== null)
    .map((queuedAt) => Date.parse(queuedAt));
  return times.length === 0 ? null : Math.min(...times);
}

function compareMissing(left: SortKey, right: SortKey): number {
  if (left === null && right === null) return 0;
  return left === null ? 1 : -1;
}
