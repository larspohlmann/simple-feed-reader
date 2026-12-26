import { TestBed } from '@angular/core/testing';
import { fittedTextOf } from '../../../../testing/fit-title-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { StoryHeadlineComponent } from './story-headline.component';

describe('StoryHeadlineComponent', () => {
  it('fits its title (#3287)', () => {
    TestBed.configureTestingModule({
      imports: [StoryHeadlineComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(StoryHeadlineComponent);
    fixture.componentRef.setInput('storyId', 12);
    fixture.componentRef.setInput('title', 'A long event headline');
    fixture.detectChanges();

    expect(fittedTextOf(fixture, 'h3.title')).toBe('A long event headline');
  });
});
