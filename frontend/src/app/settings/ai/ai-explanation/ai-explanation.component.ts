import { ChangeDetectionStrategy, Component } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';

@Component({
  selector: 'app-ai-explanation',
  imports: [TranslocoPipe],
  templateUrl: './ai-explanation.component.html',
  styleUrl: './ai-explanation.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AiExplanationComponent {}
