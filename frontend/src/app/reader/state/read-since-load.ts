import { accountSignal } from '../../core/auth/session-identity';

/** The entries read here since a store last learned its unread ids, so its counts fall at once (#645, #2982). */
export class ReadSinceLoad {
  private readonly readIds = accountSignal<ReadonlySet<number>>(new Set());
  readonly ids = this.readIds.asReadonly();

  countUnread(entryIds: readonly number[]): number {
    const read = this.readIds();
    return entryIds.reduce((count, id) => count + (read.has(id) ? 0 : 1), 0);
  }

  mark(entryId: number): void {
    this.readIds.update((read) => new Set(read).add(entryId));
  }

  unmark(entryId: number): void {
    this.readIds.update((read) => {
      if (!read.has(entryId)) return read;
      const next = new Set(read);
      next.delete(entryId);
      return next;
    });
  }

  markAll(entryIds: readonly number[]): void {
    this.readIds.update((read) => new Set([...read, ...entryIds]));
  }

  /** Reads made while a load was out are not in the server's answer, so a caller forgets only those it knew when
   *  it sent the load (#708). */
  forgetWhere(isForgotten: (entryId: number) => boolean): void {
    this.readIds.update((read) => {
      const kept = new Set([...read].filter((id) => !isForgotten(id)));
      return kept.size === read.size ? read : kept;
    });
  }
}
