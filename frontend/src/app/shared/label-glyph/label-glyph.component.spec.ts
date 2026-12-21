import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { LabelGlyphComponent } from './label-glyph.component';

@Component({
  imports: [LabelGlyphComponent],
  template: `<app-label-glyph [icon]="icon()" [color]="color()" size="sm" />`,
})
class Host {
  readonly icon = signal<string | null>(null);
  readonly color = signal<string | null>(null);
}

describe('LabelGlyphComponent', () => {
  const mount = () => {
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    return fixture;
  };
  const icon = (root: HTMLElement) => root.querySelector<HTMLElement>('app-icon')!;

  it('draws the plain label icon, inheriting the row colour, when unstyled', () => {
    const fixture = mount();

    expect(icon(fixture.nativeElement).textContent?.trim()).toBe('label');
    expect(icon(fixture.nativeElement).style.color).toBe('');
    expect(fixture.nativeElement.querySelector('.user-colour')).toBeNull();
    expect(fixture.nativeElement.querySelector('.dot')).toBeNull();
  });

  it('keeps an icon-only label inheriting the row colour', () => {
    const fixture = mount();
    fixture.componentInstance.icon.set('restaurant');
    fixture.detectChanges();

    expect(icon(fixture.nativeElement).textContent?.trim()).toBe('restaurant');
    expect(icon(fixture.nativeElement).style.color).toBe('');
  });

  it('tints with its own colour, never a dot, when styled', () => {
    const fixture = mount();
    fixture.componentInstance.color.set('#ff8800');
    fixture.detectChanges();

    expect(icon(fixture.nativeElement).textContent?.trim()).toBe('label');
    expect(icon(fixture.nativeElement).style.color).toBe('var(--glyph-tint, #ff8800)');
    expect(fixture.nativeElement.querySelector('.dot')).toBeNull();
  });
});
