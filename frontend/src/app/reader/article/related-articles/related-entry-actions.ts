import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { EntryDto, EntryListRowDto } from '../../models';
import { VoteValue } from '../../vote-pill/vote';
import { LabelPill } from '../../labels/labels.models';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { RelatedTrail } from './related-trail';

/** The shell's entry actions, with an opened related card remembered for back (#2919). */
@Injectable()
export class RelatedEntryActions extends EntryActionHandler {
  private readonly shellActions = inject(EntryActionHandler, { skipSelf: true });
  private readonly trail = inject(RelatedTrail);

  open(entry: EntryListRowDto): void {
    this.trail.record();
    this.shellActions.open(entry);
  }

  favorite(entry: EntryDto): void {
    this.shellActions.favorite(entry);
  }

  like(entry: EntryDto): Observable<void> {
    return this.shellActions.like(entry);
  }

  vote(entry: EntryDto, to: VoteValue): Observable<void> {
    return this.shellActions.vote(entry, to);
  }

  keep(entry: EntryDto): void {
    this.shellActions.keep(entry);
  }

  unshare(entry: EntryDto): void {
    this.shellActions.unshare(entry);
  }

  toggleRead(entry: EntryDto): void {
    this.shellActions.toggleRead(entry);
  }

  deletePost(entry: EntryDto): void {
    this.shellActions.deletePost(entry);
  }

  attachLabel(entry: EntryDto, label: LabelPill): void {
    this.shellActions.attachLabel(entry, label);
  }

  detachLabel(entry: EntryDto, label: LabelPill): void {
    this.shellActions.detachLabel(entry, label);
  }

  createLabel(entry: EntryDto, name: string): Observable<void> {
    return this.shellActions.createLabel(entry, name);
  }
}
