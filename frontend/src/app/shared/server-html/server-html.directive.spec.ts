import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ServerHtmlDirective } from './server-html.directive';

@Component({
  imports: [ServerHtmlDirective],
  template: `<div [appServerHtml]="html()"></div>`,
})
class HostComponent {
  readonly html = signal('');
}

describe('ServerHtmlDirective', () => {
  let fixture: ComponentFixture<HostComponent>;

  function render(html: string): HTMLElement {
    fixture.componentInstance.html.set(html);
    fixture.detectChanges();
    return fixture.nativeElement.querySelector('div');
  }

  beforeEach(() => {
    fixture = TestBed.createComponent(HostComponent);
  });

  it('writes the server html as is, keeping data-srcset and loading', () => {
    const host = render(
      '<p><img src="https://x.test/a.jpg" data-srcset="https://x.test/a-1600.jpg 1600w" loading="lazy" alt=""></p>',
    );

    const image = host.querySelector('img');
    expect(image?.getAttribute('data-srcset')).toBe('https://x.test/a-1600.jpg 1600w');
    expect(image?.getAttribute('loading')).toBe('lazy');
  });

  it('strips nothing itself: the backend sanitizer is the barrier', () => {
    const host = render('<p onclick="void 0">x</p>');

    expect(host.querySelector('p')?.getAttribute('onclick')).toBe('void 0');
  });

  it('replaces the html when it changes', () => {
    render('<p>one</p>');

    expect(render('<p>two</p>').innerHTML).toBe('<p>two</p>');
  });

  it('empties the element for an empty string', () => {
    expect(render('<p>one</p>').innerHTML).toBe('<p>one</p>');

    expect(render('').innerHTML).toBe('');
  });
});
