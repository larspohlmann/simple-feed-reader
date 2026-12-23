import { Observable } from 'rxjs';
import { accountSignal } from '../../core/auth/session-identity';

interface DigestRow {
  readonly id: number;
  readonly includeInDigest: boolean;
}

/** The digest switches flipped here, shown over the server's rows until their PATCH settles (#3200). */
export class PendingDigestChoices {
  private readonly choices = accountSignal<ReadonlyMap<number, DigestRow>>(new Map());

  overlay<Row extends DigestRow>(row: Row): Row {
    const choice = this.choices().get(row.id);
    return choice === undefined ? row : { ...row, includeInDigest: choice.includeInDigest };
  }

  /** `adopt` writes a confirmed value into the rows; it runs before the choice goes, so the old one never shows. */
  send(flipped: DigestRow, request: Observable<void>, adopt: () => void): void {
    const choice: DigestRow = { ...flipped };
    const { id } = choice;
    this.choices.update((choices) => new Map(choices).set(id, choice));
    request.subscribe({
      next: () => {
        adopt();
        this.drop(id, choice);
      },
      error: () => this.drop(id, choice),
    });
  }

  private drop(id: number, settled: DigestRow): void {
    if (this.choices().get(id) !== settled) return;
    this.choices.update((choices) => {
      const remaining = new Map(choices);
      remaining.delete(id);
      return remaining;
    });
  }
}
