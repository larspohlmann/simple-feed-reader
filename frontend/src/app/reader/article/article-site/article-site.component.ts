import { Component, input, ChangeDetectionStrategy } from '@angular/core';
import { FaviconComponent } from '../../../shared/favicon/favicon.component';
import { ArticleSiteDto } from '../../models';
import { OwnInstanceHrefDirective } from '../../own-instance/own-instance-href.directive';

/** The site an article lives on, when that is not its feed's: its icon and a link out to it. */
@Component({
  selector: 'app-article-site',
  imports: [FaviconComponent, OwnInstanceHrefDirective],
  templateUrl: './article-site.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './article-site.component.scss',
})
export class ArticleSiteComponent {
  readonly site = input.required<ArticleSiteDto>();
}
