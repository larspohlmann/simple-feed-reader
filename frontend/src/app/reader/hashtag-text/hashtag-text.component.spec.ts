import { TestBed } from '@angular/core/testing';
import { HashtagTextComponent } from './hashtag-text.component';

function mount(text: string, terms: string[] = []): HTMLElement {
  TestBed.configureTestingModule({ imports: [HashtagTextComponent] });
  const fixture = TestBed.createComponent(HashtagTextComponent);
  fixture.componentRef.setInput('text', text);
  fixture.componentRef.setInput('terms', terms);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('HashtagTextComponent', () => {
  it('wraps each hashtag in its own muted span and keeps the whole text', () => {
    const element = mount('Did #Indymedia go dark? #RSS');

    expect([...element.querySelectorAll('.hashtag')].map((tag) => tag.textContent)).toEqual([
      '#Indymedia',
      '#RSS',
    ]);
    expect(element.textContent).toBe('Did #Indymedia go dark? #RSS');
  });

  it('marks a search term inside a hashtag and outside one', () => {
    const element = mount('rss feeds #RSS', ['rss']);

    expect([...element.querySelectorAll('mark')].map((mark) => mark.textContent)).toEqual([
      'rss',
      'RSS',
    ]);
    expect(element.querySelector('.hashtag mark')?.textContent).toBe('RSS');
  });

  it('keeps the line breaks of the text', () => {
    expect(mount('one #two\nthree').textContent).toBe('one #two\nthree');
  });
});
