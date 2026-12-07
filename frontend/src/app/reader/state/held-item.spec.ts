import { WritableSignal, signal } from '@angular/core';
import { EntryDto, EntryListRowDto } from '../models';
import { anEntry } from '../../../testing/entry-testing';
import { heldItem } from './held-item';

function recordInto(records: Map<number, WritableSignal<EntryDto>>) {
  return (row: EntryListRowDto) => {
    const record = signal({ ...anEntry(), ...row });
    records.set(row.id, record);
    return record;
  };
}

describe('heldItem', () => {
  it("holds a row's shares as rows of their own (#2698)", () => {
    const records = new Map<number, WritableSignal<EntryDto>>();
    const held = heldItem(
      anEntry({ id: 1, foldedShares: [anEntry({ id: 7 }), anEntry({ id: 8 })] }),
      recordInto(records),
    );

    expect(held.ids).toEqual([1, 7, 8]);
    expect([...records.keys()]).toEqual([1, 7, 8]);
    expect(records.get(1)!().foldedShares).toBeUndefined();
    expect((held.item() as EntryDto).foldedShares?.map((share) => share.id)).toEqual([7, 8]);
  });

  it('shows a share as its record changes', () => {
    const records = new Map<number, WritableSignal<EntryDto>>();
    const held = heldItem(
      anEntry({ id: 1, foldedShares: [anEntry({ id: 7 })] }),
      recordInto(records),
    );

    records.get(7)!.update((share) => ({ ...share, isHidden: true }));

    expect((held.item() as EntryDto).foldedShares?.[0].isHidden).toBe(true);
  });
});
