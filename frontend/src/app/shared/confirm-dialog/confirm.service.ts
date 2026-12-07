import { Injectable, inject } from '@angular/core';
import { Dialog } from '@angular/cdk/dialog';
import { Observable, map } from 'rxjs';
import { ConfirmData, ConfirmDialogComponent, ConfirmOutcome } from './confirm-dialog.component';

@Injectable({ providedIn: 'root' })
export class ConfirmService {
  private readonly dialog = inject(Dialog);

  ask(data: ConfirmData): Observable<boolean> {
    return this.open(data).pipe(
      map((outcome) => outcome === 'confirmed' || outcome === 'confirmedChecked'),
    );
  }

  askOrStopAsking(data: ConfirmData): Observable<ConfirmOutcome> {
    return this.open({ ...data, checkbox: { checked: false } });
  }

  askWithCheckbox(data: ConfirmData): Observable<ConfirmOutcome> {
    return this.open(data);
  }

  confirmThen(data: ConfirmData, action: () => void): void {
    this.ask(data).subscribe((confirmed) => {
      if (confirmed) action();
    });
  }

  private open(data: ConfirmData): Observable<ConfirmOutcome> {
    return this.dialog
      .open<ConfirmOutcome>(ConfirmDialogComponent, {
        data,
        role: 'alertdialog',
        panelClass: 'app-dialog',
      })
      .closed.pipe(map((outcome) => outcome ?? 'cancelled'));
  }
}
