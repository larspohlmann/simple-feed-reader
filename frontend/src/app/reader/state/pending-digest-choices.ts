import { Observable, catchError, filter, map, of } from 'rxjs';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';

interface DigestRow {
  readonly id: number;
  readonly includeInDigest: boolean;
}

/** What a store supplies to have its rows' digest switches saved. */
interface DigestRowsStore {
  save(id: number, includeInDigest: boolean): Observable<unknown>;
  /** Writes a confirmed value into the rows. */
  adopt(id: number, includeInDigest: boolean): void;
  reload(): void;
}

/** The digest switches flipped here, shown over the server's rows until the latest choice settled (#3200). A row has
 *  one PATCH out at a time, as two could reach the server in either order. */
export class PendingDigestChoices {
  private readonly choices = accountSignal<ReadonlyMap<number, boolean>>(new Map());
  /** The rows with a PATCH out. A new account gets a new set, which tells an answer to the old one's PATCH apart. */
  private sending = new Set<number>();

  constructor(private readonly store: DigestRowsStore) {
    onIdentityChange(() => (this.sending = new Set()));
  }

  overlay<Row extends DigestRow>(row: Row): Row {
    const includeInDigest = this.choices().get(row.id);
    return includeInDigest === undefined ? row : { ...row, includeInDigest };
  }

  choose(id: number, includeInDigest: boolean): void {
    this.choices.update((choices) => new Map(choices).set(id, includeInDigest));
    if (!this.sending.has(id)) this.send(id, includeInDigest);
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
        if (stored) this.store.adopt(id, includeInDigest);
        const latest = this.choices().get(id);
        if (latest !== undefined && latest !== includeInDigest) {
          this.send(id, latest);
          return;
        }
        this.drop(id);
        if (!stored) this.store.reload();
      });
  }

  private drop(id: number): void {
    this.choices.update((choices) => {
      const remaining = new Map(choices);
      remaining.delete(id);
      return remaining;
    });
  }
}
