import { CdkDrag } from '@angular/cdk/drag-drop';
import { MoveFeedToTag, TagDto } from '../../models';
import { isSubscriptionDrag } from '../../drag-payload';

/** What a sidebar drop source or target represents: a tag, or the untagged bucket. */
export type DropData = { kind: 'tag'; tag: TagDto } | { kind: 'untagged' };

const tagIdOf = (data: DropData): number | null => (data.kind === 'tag' ? data.tag.id : null);

/** A feed dragged from one list to another at a dropped position. A drop back
 *  onto the list it came from is a reorder, handled before this. */
export const feedMove = (
  source: DropData,
  target: DropData,
  position: number | null,
): MoveFeedToTag => ({
  fromTagId: tagIdOf(source),
  toTagId: tagIdOf(target),
  position,
});

/** Feed lists accept only feed drags. */
export const isFeedDrag = (drag: CdkDrag): boolean => isSubscriptionDrag(drag.data);
