import { Injectable, inject } from '@angular/core';
import { EntryListRowDto } from '../../models';
import { DelegatingEntryActionHandler } from '../../entry/entry-actions/delegating-entry-action-handler';
import { RelatedTrail } from './related-trail';

/** The shell's entry actions, with an opened related card remembered for back. */
@Injectable()
export class RelatedEntryActions extends DelegatingEntryActionHandler {
  private readonly trail = inject(RelatedTrail);

  override open(entry: EntryListRowDto): void {
    this.trail.record();
    super.open(entry);
  }
}
