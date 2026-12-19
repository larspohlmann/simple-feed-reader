import { Component, computed, input, ChangeDetectionStrategy } from '@angular/core';
import { markTerms } from './search-marks';

@Component({
  selector: 'app-marked-text',
  imports: [],
  templateUrl: './marked-text.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './marked-text.component.scss',
})
export class MarkedTextComponent {
  readonly text = input('');
  readonly terms = input<string[]>([]);
  readonly segments = computed(() => markTerms(this.text(), this.terms()));
}
