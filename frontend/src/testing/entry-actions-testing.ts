import { Provider } from '@angular/core';
import { LabelMenu } from '../app/reader/labels/label-menu.service';

/** A label menu for `app-entry-actions` and the corner discs that opens nothing. */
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
  ];
}
