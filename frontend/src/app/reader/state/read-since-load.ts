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

  /** Reads made while the load was out are not in the server's answer, so only those known when it was sent go (#708). */
  forget(knownWhenSent: ReadonlySet<number>): void {
    this.readIds.update((read) => new Set([...read].filter((id) => !knownWhenSent.has(id))));
  }

  forgetWhere(predicate: (entryId: number) => boolean): void {
    this.readIds.update((read) => new Set([...read].filter((id) => !predicate(id))));
  }
}
