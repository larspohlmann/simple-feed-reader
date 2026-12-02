import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../button/button.component';
import { IconComponent } from '../icon/icon.component';
import { ICON_GROUPS } from '../icon-choices';
import { inputValue } from '../input-value';
import { OverlayPanelComponent } from '../overlay-panel/overlay-panel.component';
import { filterIconGroups } from './icon-group-filter';

export interface IconOverlayData {
  readonly current: string;
}

@Component({
  selector: 'app-icon-overlay',
  imports: [A11yModule, ButtonComponent, IconComponent, OverlayPanelComponent, TranslocoPipe],
  templateUrl: './icon-overlay.component.html',
  styleUrl: './icon-overlay.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class IconOverlayComponent {
  private readonly dialogRef = inject<DialogRef<string | undefined>>(DialogRef);
  protected readonly data = inject<IconOverlayData>(DIALOG_DATA);

  protected readonly query = signal('');
  protected readonly groups = computed(() => filterIconGroups(ICON_GROUPS, this.query()));

  protected search(event: Event): void {
    this.query.set(inputValue(event));
  }

  protected pick(name: string): void {
    this.dialogRef.close(name);
  }

  protected close(): void {
    this.dialogRef.close();
  }
}
