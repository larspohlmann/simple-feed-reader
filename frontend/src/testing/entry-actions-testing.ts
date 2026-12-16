import { Provider, signal } from '@angular/core';
import { LabelMenu } from '../app/reader/labels/label-menu.service';
import { LabelsStore } from '../app/reader/labels/labels.store';
import { provideConnectivityForTest } from './connectivity-testing';
import { NO_EMBED_DETAILS } from './embed-details-testing';

/** A label menu for `app-entry-actions` and the corner discs that opens nothing, online, without embed details. */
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
    NO_EMBED_DETAILS,
    ...provideConnectivityForTest(),
  ];
}
