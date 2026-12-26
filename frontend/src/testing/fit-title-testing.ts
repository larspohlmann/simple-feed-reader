import { ComponentFixture } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { FitTitleDirective } from '../app/shared/fit-title/fit-title.directive';

/** The text the element matching `title` hands to `[appFitTitle]`. */
export function fittedTextOf(fixture: ComponentFixture<unknown>, title: string): string {
  return fixture.debugElement.query(By.css(title)).injector.get(FitTitleDirective).text();
}
