import { WritableSignal, computed } from '@angular/core';
import { Observable, catchError, filter, map, of } from 'rxjs';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { StaleGatedLoad } from './stale-gated-load';

interface DigestRow {
  readonly id: number;
  readonly includeInDigest: boolean;
}

/** What a store supplies to have its rows' digest switches saved. */
interface DigestRowsStore<Row extends DigestRow> {
  readonly rows: WritableSignal<Row[]>;
  readonly loads: StaleGatedLoad;
  save(id: number, includeInDigest: boolean): Observable<unknown>;
  load(): void;
}

/** The digest switches flipped here, shown over the server's rows until the latest choice settled (#3200). A row has
 *  one PATCH out at a time, as two could reach the server in either order. */
export class PendingDigestChoices<Row extends DigestRow> {
  private readonly choices = accountSignal<ReadonlyMap<number, boolean>>(new Map());
  /** The rows with a PATCH out. A new account gets a new set, which tells an answer to the old one's PATCH apart. */
  private sending = new Set<number>();

  readonly rows = computed(() => this.store.rows().map((row) => this.overlay(row)));

  constructor(private readonly store: DigestRowsStore<Row>) {
    onIdentityChange(() => (this.sending = new Set()));
  }

  choose(id: number, includeInDigest: boolean): void {
    if (!this.store.rows().some((row) => row.id === id)) return;
    this.choices.update((choices) => new Map(choices).set(id, includeInDigest));
    if (!this.sending.has(id)) this.send(id, includeInDigest);
  }

  private overlay(row: Row): Row {
    const includeInDigest = this.choices().get(row.id);
    return includeInDigest === undefined ? row : { ...row, includeInDigest };
  }

  private send(id: number, includeInDigest: boolean): void {
    const { sending } = this;
    sending.add(id);
    this.store
      .save(id, includeInDigest)
      .pipe(
        map(() => true),
        catchError(() => of(false)),
        filter(() => this.sending === sending),
      )
      .subscribe((stored) => {
        sending.delete(id);
        if (stored) this.confirm(id, includeInDigest);
        const latest = this.choices().get(id);
        if (latest !== undefined && latest !== includeInDigest) {
          this.send(id, latest);
          return;
        }
        this.drop(id);
        if (!stored) this.store.load();
      });
  }

  /** A load sent before the PATCH answered may have read the old value, so a new one replaces it. */
  private confirm(id: number, includeInDigest: boolean): void {
    this.store.rows.update((rows) =>
      rows.map((row) => (row.id === id ? { ...row, includeInDigest } : row)),
    );
    if (this.store.loads.isOut()) this.store.load();
  }

  private drop(id: number): void {
    this.choices.update((choices) => {
      const remaining = new Map(choices);
      remaining.delete(id);
      return remaining;
    });
  }
}
