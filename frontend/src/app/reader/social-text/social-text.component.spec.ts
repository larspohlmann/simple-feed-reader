import { TestBed } from '@angular/core/testing';
import { SocialTextComponent } from './social-text.component';

function mount(text: string, terms: string[] = []): HTMLElement {
  TestBed.configureTestingModule({ imports: [SocialTextComponent] });
  const fixture = TestBed.createComponent(SocialTextComponent);
  fixture.componentRef.setInput('text', text);
  fixture.componentRef.setInput('terms', terms);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('SocialTextComponent', () => {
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

  it('shows a link short in its own muted span', () => {
    const element = mount('I really enjoy https://bubbles.town/');

    expect(element.querySelector('.link')?.textContent).toBe('bubbles.town');
    expect(element.textContent).toBe('I really enjoy bubbles.town');
  });

  it('wraps a mention in its own muted span', () => {
    const element = mount('ask @bea@m.example now');

    expect(element.querySelector('.mention')?.textContent).toBe('@bea@m.example');
    expect(element.textContent).toBe('ask @bea@m.example now');
  });

  it('keeps the line breaks of the text', () => {
    expect(mount('one #two\nthree').textContent).toBe('one #two\nthree');
  });
});
