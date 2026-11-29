/** How many rows a sidebar list shows before its "Show more" link. */
const SIDEBAR_ROW_LIMIT = 6;

/** The first six rows, plus the active row pinned after them when it falls outside, so the
 *  current selection is always visible (#876). */
export const limitSidebarRows = <Row>(
  rows: readonly Row[],
  isActive: (row: Row) => boolean,
): Row[] => {
  const top = rows.slice(0, SIDEBAR_ROW_LIMIT);
  if (top.some(isActive)) return top;
  const active = rows.find(isActive);
  return active === undefined ? top : [...top, active];
};
