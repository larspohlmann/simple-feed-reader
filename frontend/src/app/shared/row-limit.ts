/** How many rows a capped list shows before its "Show more" link. */
const ROW_LIMIT = 6;

/** The first six rows, plus each pinned row that falls outside them, in list order, so the current
 *  selection is always visible (#876). */
export const limitRows = <Row>(rows: readonly Row[], isPinned: (row: Row) => boolean): Row[] => [
  ...rows.slice(0, ROW_LIMIT),
  ...rows.slice(ROW_LIMIT).filter(isPinned),
];
