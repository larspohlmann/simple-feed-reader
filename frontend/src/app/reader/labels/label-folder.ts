import { TranslocoService } from '@jsverse/transloco';
import type { TitleCount } from '../list/list-header/list-header.component';
import { bySwitch, items } from '../list/list-header/title-count';
import { Selection, SelectionOf } from '../query/query';
import { LabelsStore } from './labels.store';
import { COLLECTIONS, LabelCollection, LabelGlyph, isLabelCollection } from './labels.models';

/** The label subfolder a Favorites, Kept or Labels list is narrowed to, as its heading names, counts and draws it. */
export interface LabelFolder {
  name: string;
  count: TitleCount;
  glyph: LabelGlyph;
}

const UNLABELED_GLYPH: LabelGlyph = { icon: 'label_off', color: null };

export function isCollectionSelection(
  selection: Selection,
): selection is SelectionOf<LabelCollection> {
  return isLabelCollection(selection.kind);
}

/** Whether a list narrowed to a label has no count yet; its heading shows the whole collection's meanwhile. */
export function awaitsLabelTallies(selection: Selection, labels: LabelsStore): boolean {
  return isCollectionSelection(selection) && selection.label !== undefined && !labels.loaded();
}

/** Null for the whole collection, before the tallies first load, and for a label that no longer exists. */
export function findLabelFolder(
  selection: SelectionOf<LabelCollection>,
  labels: LabelsStore,
  i18n: TranslocoService,
): LabelFolder | null {
  if (!labels.loaded()) return null;
  if (selection.kind !== 'labeled' && selection.label === 'unlabeled') {
    return {
      name: i18n.translate('reader.labels.unlabeled'),
      count: items(labels.unlabeled()[COLLECTIONS[selection.kind].countField]),
      glyph: UNLABELED_GLYPH,
    };
  }
  const label = typeof selection.label === 'number' ? labels.byId(selection.label) : null;
  if (label === null) return null;
  return {
    name: label.name,
    count:
      selection.kind === 'labeled'
        ? bySwitch(selection, label.unreadCount, label.articleCount)
        : items(label[COLLECTIONS[selection.kind].countField]),
    glyph: { icon: label.icon, color: label.color },
  };
}
