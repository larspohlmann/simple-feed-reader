import { By } from '@angular/platform-browser';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { FitTitleDirective } from '../../../shared/fit-title/fit-title.directive';
import { StoryHeadlineComponent } from './story-headline.component';

describe('StoryHeadlineComponent', () => {
  it('fits its title in three smaller sizes, watching its host, which widens past the title (#3287)', () => {
    TestBed.configureTestingModule({
      imports: [StoryHeadlineComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(StoryHeadlineComponent);
    fixture.componentRef.setInput('storyId', 12);
    fixture.componentRef.setInput('title', 'A long event headline');
    fixture.detectChanges();

    const fitTitle = fixture.debugElement.query(By.css('h3.title')).injector.get(FitTitleDirective);
    expect(fitTitle.appFitTitle()).toBe(3);
    expect(fitTitle.appFitTitleText()).toBe('A long event headline');
    expect(fitTitle.appFitTitleWithin()).toBe(fixture.nativeElement);
  });
});
