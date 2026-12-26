import { ChangeDetectionStrategy, Component } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';

@Component({
  selector: 'app-digest-image-explanation',
  imports: [TranslocoPipe],
  templateUrl: './digest-image-explanation.component.html',
  styleUrl: './digest-image-explanation.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DigestImageExplanationComponent {}
