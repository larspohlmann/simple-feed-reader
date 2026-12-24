import { TranslocoService } from '@jsverse/transloco';
import { Selection, SelectionOf } from '../query/query';
import { LabelsStore } from './labels.store';
import { COLLECTIONS, LabelCollection, LabelGlyph, isLabelCollection } from './labels.models';

/** The label subfolder a Favorites, Kept or Labels list is narrowed to, as its heading names, counts and draws it. */
export interface LabelFolder {
  name: string;
  count: number;
  glyph: LabelGlyph;
}

const UNLABELED_GLYPH: LabelGlyph = { icon: 'label_off', color: null };

export function isCollectionSelection(
  selection: Selection,
): selection is SelectionOf<LabelCollection> {
  return isLabelCollection(selection.kind);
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
      count: labels.unlabeled()[COLLECTIONS[selection.kind].countField],
      glyph: UNLABELED_GLYPH,
    };
  }
  const label = labels.labels().find((tally) => tally.id === selection.label);
  if (label === undefined) return null;
  return {
    name: label.name,
    count: label[COLLECTIONS[selection.kind].countField],
    glyph: { icon: label.icon, color: label.color },
  };
}
