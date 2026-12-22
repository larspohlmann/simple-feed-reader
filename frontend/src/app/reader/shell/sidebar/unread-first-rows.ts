interface UnreadRow {
  readonly unreadCount: number;
}

/** Most unread first, a tie in the given order. */
export function unreadFirstRows<Row extends UnreadRow>(rows: readonly Row[]): readonly Row[] {
  return [...rows].sort((left, right) => right.unreadCount - left.unreadCount);
}
