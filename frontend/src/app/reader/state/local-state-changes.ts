import { WritableSignal } from '@angular/core';
import { EntryDto } from '../models';

/** Whether an entry's per-user state changed here since a state request went out. */
export type ChangedSince = (entryId: number) => boolean;

export const UNCHANGED: ChangedSince = () => false;

/** Every local change to an entry's per-user state, counted, so a state answer that left before one cannot undo it
 *  once its own request has settled and left the in-flight ledgers (#2779). */
export class LocalStateChanges {
  private readonly counts = new Map<number, number>();

  /** Writes `patch` into the entry's `record`, counting it when it changes the entry. */
  write(
    entryId: number,
    record: WritableSignal<EntryDto>,
    patch: (entry: EntryDto) => EntryDto,
  ): void {
    const before = record();
    const after = patch(before);
    if (after === before) return;
    this.counts.set(entryId, this.read(entryId) + 1);
    record.set(after);
  }

  since(ids: readonly number[]): ChangedSince {
    const sent = new Map(ids.map((id) => [id, this.read(id)]));
    return (entryId) => this.read(entryId) !== (sent.get(entryId) ?? 0);
  }

  clear(): void {
    this.counts.clear();
  }

  private read(entryId: number): number {
    return this.counts.get(entryId) ?? 0;
  }
}
