import { Injectable, inject } from '@angular/core';
import { defer, finalize, retry } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { EntryRowCache } from './entry-row-cache';

/** The most ids `POST /api/entries/state` takes: a page of 100 with its duplicates and folded shares. */
const MAX_IDS = 300;

/** Asks for the per-user state of the rows a list just showed (#2779), once per row; a row whose ask fails twice
 *  shows what it has. */
@Injectable({ providedIn: 'root' })
export class EntryStatesLoader {
  private readonly api = inject(ReaderApi);
  private readonly rows = inject(EntryRowCache);
  private readonly asking = new Set<number>();
  private identity = 0;

  constructor() {
    onIdentityChange(() => {
      this.identity += 1;
      this.asking.clear();
    });
  }

  load(ids: readonly number[]): void {
    const unloaded = [...new Set(ids)].filter(
      (id) => !this.asking.has(id) && this.rows.entry(id)?.stateLoaded === false,
    );
    for (let start = 0; start < unloaded.length; start += MAX_IDS) {
      this.ask(unloaded.slice(start, start + MAX_IDS));
    }
  }

  private ask(ids: number[]): void {
    const identity = this.identity;
    const current = () => identity === this.identity;
    ids.forEach((id) => this.asking.add(id));
    defer(() => this.api.entryStates(ids))
      .pipe(
        retry(1),
        finalize(() => {
          if (current()) ids.forEach((id) => this.asking.delete(id));
        }),
      )
      .subscribe({
        next: (states) => {
          if (current()) this.rows.adoptStates(states, ids);
        },
        error: () => {
          if (current()) this.rows.settleStates(ids);
        },
      });
  }
}
