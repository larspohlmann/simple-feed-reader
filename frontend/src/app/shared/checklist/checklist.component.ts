import { NgTemplateOutlet } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  TemplateRef,
  contentChild,
  input,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../icon/icon.component';
import { inputValue } from '../input-value';
import { Checklist, ChecklistOption } from './checklist';

/** Removable chips, a filter box and a checkbox per option; the projected `<ng-template>` renders
 *  what stands after each checkbox. `--checklist-max-h` caps the options' height (20rem). */
@Component({
  selector: 'app-checklist',
  imports: [IconComponent, NgTemplateOutlet, TranslocoPipe],
  templateUrl: './checklist.component.html',
  styleUrl: './checklist.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ChecklistComponent<K, O extends ChecklistOption<K>> {
  readonly list = input.required<Checklist<K, O>>();
  readonly filterLabel = input.required<string>();
  readonly removeLabelKey = input.required<string>();

  protected readonly optionContent = contentChild.required<TemplateRef<unknown>>(TemplateRef);
  protected readonly inputValue = inputValue;
}
