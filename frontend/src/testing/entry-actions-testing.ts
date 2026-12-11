import { Provider, signal } from '@angular/core';
import { LabelMenu } from '../app/reader/labels/label-menu.service';
import { LabelsStore } from '../app/reader/labels/labels.store';
import { provideConnectivityForTest } from './connectivity-testing';

/** A label menu for `app-entry-actions` and the corner discs that opens nothing, online. */
export function provideEntryActionsContext(): Provider[] {
  return [
    {
      provide: LabelMenu,
      useValue: {
        open: () => undefined,
        openBeside: () => undefined,
        isOpenAt: () => false,
        closeWithin: () => undefined,
      },
    },
    { provide: LabelsStore, useValue: { order: signal(new Map<number, number>()) } },
    ...provideConnectivityForTest(),
  ];
}
