import { Directive, ElementRef, OnDestroy, OnInit, inject, input } from '@angular/core';
import { ArticleSelection } from './article-selection.service';
import { SelectionRegionKind } from './selection-region-kind';

/** Text the article page's selection menu offers to search and share; outside an article page it does nothing. */
@Directive({ selector: '[appSelectionRegion]' })
export class SelectionRegionDirective implements OnInit, OnDestroy {
  readonly kind = input.required<SelectionRegionKind>({ alias: 'appSelectionRegion' });
  private readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly selection = inject(ArticleSelection, { optional: true });

  ngOnInit(): void {
    this.selection?.addRegion(this.element, this.kind());
  }

  ngOnDestroy(): void {
    this.selection?.removeRegion(this.element);
  }
}
