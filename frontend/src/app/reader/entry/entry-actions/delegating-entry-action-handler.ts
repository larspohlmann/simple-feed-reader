import { inject } from '@angular/core';
import { Observable } from 'rxjs';
import { EntryDto, EntryListRowDto } from '../../models';
import { VoteValue } from '../../vote-pill/vote';
import { LabelPill } from '../../labels/labels.models';
import { EntryActionHandler } from './entry-action-handler';

/** Hands every entry action to the handler above it; a subclass overrides only the actions it adds to. */
export abstract class DelegatingEntryActionHandler extends EntryActionHandler {
  protected readonly parentActions = inject(EntryActionHandler, { skipSelf: true });

  open(entry: EntryListRowDto): void {
    this.parentActions.open(entry);
  }

  favorite(entry: EntryDto): void {
    this.parentActions.favorite(entry);
  }

  like(entry: EntryDto): Observable<void> {
    return this.parentActions.like(entry);
  }

  vote(entry: EntryDto, to: VoteValue): Observable<void> {
    return this.parentActions.vote(entry, to);
  }

  keep(entry: EntryDto): void {
    this.parentActions.keep(entry);
  }

  unshare(entry: EntryDto): void {
    this.parentActions.unshare(entry);
  }

  toggleRead(entry: EntryDto): void {
    this.parentActions.toggleRead(entry);
  }

  deletePost(entry: EntryDto): void {
    this.parentActions.deletePost(entry);
  }

  attachLabel(entry: EntryDto, label: LabelPill): void {
    this.parentActions.attachLabel(entry, label);
  }

  detachLabel(entry: EntryDto, label: LabelPill): void {
    this.parentActions.detachLabel(entry, label);
  }

  createLabel(entry: EntryDto, name: string): Observable<void> {
    return this.parentActions.createLabel(entry, name);
  }
}
