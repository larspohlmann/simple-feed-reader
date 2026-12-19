import { Component, Input, ChangeDetectionStrategy } from '@angular/core';

@Component({
  selector: 'app-form-error',
  templateUrl: './form-error.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './form-error.component.scss',
})
export class FormErrorComponent {
  @Input() message: string | null = null;
}
