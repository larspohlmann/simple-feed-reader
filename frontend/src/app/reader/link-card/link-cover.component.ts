import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import { FitTitleDirective } from '../../shared/fit-title/fit-title.directive';
import { ProxiedImageDirective } from '../../shared/proxied-image/proxied-image.directive';
import { OwnInstanceHrefDirective } from '../own-instance/own-instance-href.directive';
import { LinkCardDto } from './link-card';
import { OpenInReaderComponent } from './open-in-reader.component';

/** A shared link whose picture fills its card, the site, headline and description over it (#3151). */
@Component({
  selector: 'app-link-cover',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    FitTitleDirective,
    OwnInstanceHrefDirective,
    ProxiedImageDirective,
    OpenInReaderComponent,
  ],
  templateUrl: './link-cover.component.html',
  styleUrl: './link-cover.component.scss',
})
export class LinkCoverComponent {
  readonly card = input.required<LinkCardDto>();
  readonly imageFailed = output<void>();
}
