import { signal } from '@angular/core';

export const UNDO_OFFER_MS = 6000;

/** What stands in for a row that just left. `undo` is null until the server took the removal; an expired offer
 *  leaves the list as a row does, and stays in it collapsed. */
export interface UndoOffer {
  readonly undo: (() => void) | null;
  readonly expired: boolean;
}

/** The undo offers of one list (#3192), by the lead id of the row each stands in for. */
export class UndoOffers {
  private readonly offers = signal<ReadonlyMap<number, UndoOffer>>(new Map());
  readonly byId = this.offers.asReadonly();

  open(id: number): void {
    this.put(id, { undo: null, expired: false });
  }

  /** Makes the open offer usable and starts its time. */
  arm(id: number, undo: () => void): void {
    if (!this.offers().has(id)) return;
    const armed: UndoOffer = { undo, expired: false };
    this.put(id, armed);
    setTimeout(() => {
      if (this.offers().get(id) === armed) this.put(id, { undo: null, expired: true });
    }, UNDO_OFFER_MS);
  }

  withdraw(id: number): void {
    this.offers.update((offers) => {
      const remaining = new Map(offers);
      remaining.delete(id);
      return remaining;
    });
  }

  clear(): void {
    this.offers.set(new Map());
  }

  private put(id: number, offer: UndoOffer): void {
    this.offers.update((offers) => new Map(offers).set(id, offer));
  }
}
