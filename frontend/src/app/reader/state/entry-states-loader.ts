import { Injectable, inject } from '@angular/core';
import { defer, finalize, retry } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { EntryDto } from '../models';
import { EntryRowCache } from './entry-row-cache';
import { injectOffline } from '../../offline/connectivity.service';

/** The most ids `POST /api/entries/state` takes: a page of 100 with its duplicates and folded shares. */
export const MAX_STATE_IDS = 300;

/** Asks for the per-user state of the rows a list just showed (#2779), once per row; a row whose ask fails twice
 *  shows what it has. */
@Injectable({ providedIn: 'root' })
export class EntryStatesLoader {
  private readonly api = inject(ReaderApi);
  private readonly rows = inject(EntryRowCache);
  private readonly offline = injectOffline();
  private asking = new Set<number>();

  constructor() {
    onIdentityChange(() => (this.asking = new Set()));
  }

  load(ids: readonly number[]): void {
    this.askAbout(ids, (entry) => !entry.stateLoaded);
  }

  /** `load` for a list loaded afresh: rows already loaded are asked again too, and keep showing what they have
   *  until the answer lands; `onAdopted` then hears of it. */
  refresh(ids: readonly number[], onAdopted?: () => void): void {
    this.askAbout(ids, () => true, onAdopted);
  }

  /** Offline a failed ask would lay neutral state over the rows, wiping the Kept and labels they show. */
  private askAbout(
    ids: readonly number[],
    wanted: (entry: EntryDto) => boolean,
    onAdopted?: () => void,
  ): void {
    if (this.offline()) return;
    const unasked = [...new Set(ids)].filter((id) => {
      const entry = this.rows.entry(id);
      return entry !== null && wanted(entry) && !this.asking.has(id);
    });
    for (let start = 0; start < unasked.length; start += MAX_STATE_IDS) {
      this.ask(unasked.slice(start, start + MAX_STATE_IDS), onAdopted);
    }
  }

  /** An answer for an identity since left behind lands in its own `asking` set, never in the rows. */
  private ask(ids: number[], onAdopted?: () => void): void {
    const asking = this.asking;
    const changedSince = this.rows.changesSince(ids);
    ids.forEach((id) => asking.add(id));
    defer(() => this.api.entryStates(ids))
      .pipe(
        retry(1),
        finalize(() => ids.forEach((id) => asking.delete(id))),
      )
      .subscribe({
        next: (states) => {
          if (asking !== this.asking) return;
          this.rows.adoptStates(states, ids, changedSince);
          onAdopted?.();
        },
        error: () => {
          if (asking === this.asking) this.rows.adoptStates([], ids, changedSince);
        },
      });
  }
}
