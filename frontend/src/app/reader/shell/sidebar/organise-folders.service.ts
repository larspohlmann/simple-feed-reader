import { Injectable, Signal, computed, inject, signal } from '@angular/core';
import { FeedGroupName } from '../../../core/feed-group';
import { FolderToggle } from '../../../core/preferences/folder-toggle';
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

interface OrganisableToggle {
  folder: () => OrganiseFolder;
  organising: Signal<boolean>;
  drawer: FolderToggle;
}

/** A folder that opens and closes on its own in organise mode, and as `drawer` outside it. */
export function organisableToggle(source: OrganisableToggle): FolderToggle {
  const { folder, organising, drawer } = source;
  const organiseFolders = inject(OrganiseFolders);
  return {
    expanded: computed(() => (organising() ? organiseFolders.isOpen(folder()) : drawer.expanded())),
    toggle: () => {
      if (organising()) organiseFolders.toggle(folder());
      else drawer.toggle();
    },
  };
}
