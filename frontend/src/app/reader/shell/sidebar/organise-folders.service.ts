import { Injectable, signal } from '@angular/core';
import { FeedGroupName } from '../../../core/feed-group';
import { NetworkFeedKind, SocialNetworkName } from '../../../core/social-network';
import { toggled } from '../../../core/toggled-set';
import { LabelCollection } from '../../labels/labels.models';

export type OrganiseFolder =
  | FeedGroupName
  | LabelCollection
  | 'saved-searches'
  | 'followed-stories'
  | SocialNetworkName
  | `${SocialNetworkName}-${NetworkFeedKind}`;

/** The folders open in organise mode, apart from the drawer's own open state. */
@Injectable()
export class OrganiseFolders {
  private readonly openFolders = signal<ReadonlySet<OrganiseFolder>>(new Set());
  private readonly openTagIds = signal<ReadonlySet<number>>(new Set());
  readonly openTags = this.openTagIds.asReadonly();

  isOpen(folder: OrganiseFolder): boolean {
    return this.openFolders().has(folder);
  }

  toggle(folder: OrganiseFolder): void {
    this.openFolders.update((open) => toggled(open, folder));
  }

  setOpenTags(tagIds: ReadonlySet<number>): void {
    this.openTagIds.set(tagIds);
  }

  closeAll(): void {
    this.openFolders.set(new Set());
    this.openTagIds.set(new Set());
  }
}
