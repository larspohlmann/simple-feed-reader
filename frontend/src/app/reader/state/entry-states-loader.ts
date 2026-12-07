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
    this.askInChunks(ids.filter((id) => this.rows.entry(id)?.stateLoaded === false));
  }

  /** `load` for a list loaded afresh: rows already loaded are asked again too, and keep showing what they have
   *  until the answer lands. */
  refresh(ids: readonly number[]): void {
    this.askInChunks(ids.filter((id) => this.rows.entry(id) !== null));
  }

  private askInChunks(ids: readonly number[]): void {
    const unasked = [...new Set(ids)].filter((id) => !this.asking.has(id));
    for (let start = 0; start < unasked.length; start += MAX_IDS) {
      this.ask(unasked.slice(start, start + MAX_IDS));
    }
  }

  private ask(ids: number[]): void {
    const identity = this.identity;
    const current = () => identity === this.identity;
    const changedSince = this.rows.changesSince(ids);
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
          if (current()) this.rows.adoptStates(states, ids, changedSince);
        },
        error: () => {
          if (current()) this.rows.settleStates(ids);
        },
      });
  }
}
