/** What the user changed while an answer was on the wire. */
export interface MissedEdits {
  readonly rows: boolean;
  readonly totals: boolean;
}

/** Optimistic edits a store applied, kept per kind so a quiet reload drops only the counts the user overtook. */
export class LocalEdits {
  private rows = 0;
  private totals = 0;

  editRows(): void {
    ++this.rows;
  }

  editTotals(): void {
    ++this.totals;
  }

  /** Taken when a request leaves; the returned check reports what changed since. */
  since(): () => MissedEdits {
    const rowsWhenSent = this.rows;
    const totalsWhenSent = this.totals;
    return () => ({ rows: this.rows !== rowsWhenSent, totals: this.totals !== totalsWhenSent });
  }
}
