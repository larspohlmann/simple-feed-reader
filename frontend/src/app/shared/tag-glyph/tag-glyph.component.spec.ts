import { TestBed } from '@angular/core/testing';
import { Component, signal } from '@angular/core';
import { TagGlyphComponent } from './tag-glyph.component';

@Component({
  imports: [TagGlyphComponent],
  template: `<app-tag-glyph [name]="name()" [color]="color()" [size]="'md'" />`,
})
class Host {
  readonly name = signal<string | null>(null);
  readonly color = signal<string | null>(null);
}

@Component({
  imports: [TagGlyphComponent],
  template: `<app-tag-glyph name="public" [size]="size()" />`,
})
class SizedHost {
  readonly size = signal<'xs' | 'sm' | 'md'>('xs');
}

describe('TagGlyphComponent', () => {
  const mount = async () => {
    await TestBed.configureTestingModule({ imports: [Host] }).compileComponents();
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    return fixture;
  };

  it('renders the tinted glyph when a name is given', async () => {
    const fixture = await mount();
    fixture.componentInstance.name.set('public');
    fixture.componentInstance.color.set('#123456');
    fixture.detectChanges();

    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('.material-symbols-outlined')?.textContent?.trim()).toBe('public');
    expect(element.querySelector('.dot')).toBeNull();
    expect((element.querySelector('app-icon') as HTMLElement).style.color).toBe(
      'var(--glyph-tint, #123456)',
    );
  });

  it('falls back to the colour dot when no name is given', async () => {
    const fixture = await mount();
    fixture.componentInstance.color.set('#123456');
    fixture.detectChanges();

    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('.material-symbols-outlined')).toBeNull();
    expect((element.querySelector('.dot') as HTMLElement).style.background).toBe(
      'var(--glyph-tint, #123456)',
    );
  });

  it('falls back to the muted colour when no colour is given', async () => {
    const fixture = await mount();
    fixture.componentInstance.name.set('public');
    fixture.detectChanges();

    const icon = fixture.nativeElement.querySelector('app-icon') as HTMLElement;
    expect(icon.style.color).toBe('var(--glyph-tint, var(--text-muted))');
  });

  it('renders the dot even when both name and colour are absent', async () => {
    const fixture = await mount();
    expect((fixture.nativeElement as HTMLElement).querySelector('.dot')).not.toBeNull();
  });

  /* The layout property every consumer leans on: a dot is much smaller than a
     glyph, and lists mix tags with and without an icon, so the host must be the
     same square either way or the names beside it stop sharing a left edge. */
  it('occupies the same square whether it renders the glyph or the dot', async () => {
    const fixture = await mount();
    const host = (fixture.nativeElement as HTMLElement).querySelector(
      'app-tag-glyph',
    ) as HTMLElement;

    const withoutGlyph = host.style.getPropertyValue('--tag-glyph-size');

    fixture.componentInstance.name.set('public');
    fixture.detectChanges();

    expect(withoutGlyph).toBe('var(--icon-md)');
    expect(host.style.getPropertyValue('--tag-glyph-size')).toBe(withoutGlyph);
  });

  it.each(['xs', 'sm', 'md'] as const)('publishes its %s box without a width', async (size) => {
    await TestBed.configureTestingModule({ imports: [SizedHost] }).compileComponents();
    const fixture = TestBed.createComponent(SizedHost);
    fixture.componentInstance.size.set(size);
    fixture.detectChanges();
    const host = (fixture.nativeElement as HTMLElement).querySelector(
      'app-tag-glyph',
    ) as HTMLElement;

    expect(host.style.getPropertyValue('--tag-glyph-size')).toBe(`var(--icon-${size})`);
    expect(host.style.width).toBe('');
    expect(host.style.height).toBe('');
  });
});
