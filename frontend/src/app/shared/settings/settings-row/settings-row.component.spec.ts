import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { SettingsRowComponent } from './settings-row.component';

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="T" description="D" [stackable]="true">
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class HostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="T">
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class NoDescriptionHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="T">
      <span rowTitleTip class="tip">?</span>
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class TitleTipHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="fallback">
      <a rowTitle href="/project" class="named">Project</a>
      <span class="ctl">MIT</span>
    </app-settings-row>
  `,
})
class TitleSlotHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="T">
      <a rowDescription href="/x" class="described">3 hidden</a>
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class DescriptionSlotHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="T">
      @if (true) {
        <span rowPill class="pill">Mute</span>
      }
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class PillSlotHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="Scraping">
      <span rowTitleTip class="badge" data-badge>Experimental</span>
      <button data-control>on</button>
    </app-settings-row>
  `,
})
class BadgeHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="Scraping" labelFor="scrape-toggle">
      <input id="scrape-toggle" type="checkbox" />
    </app-settings-row>
  `,
})
class LabelledHostComponent {}

@Component({
  imports: [SettingsRowComponent],
  template: `
    <app-settings-row title="t" [error]="'Bad value'">
      <button class="ctl">x</button>
    </app-settings-row>
  `,
})
class ErrorHostComponent {}

describe('SettingsRowComponent', () => {
  async function render() {
    await TestBed.configureTestingModule({ imports: [HostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement };
  }

  async function renderNoDescription() {
    await TestBed.configureTestingModule({
      imports: [NoDescriptionHostComponent],
    }).compileComponents();
    const fixture = TestBed.createComponent(NoDescriptionHostComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement };
  }

  async function renderTitleTip() {
    await TestBed.configureTestingModule({
      imports: [TitleTipHostComponent],
    }).compileComponents();
    const fixture = TestBed.createComponent(TitleTipHostComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement };
  }

  it('renders the title', async () => {
    const { el } = await render();
    expect(el.querySelector('.row-title')?.textContent).toContain('T');
  });

  it('renders the description', async () => {
    const { el } = await render();
    expect(el.querySelector('.row-desc')?.textContent).toContain('D');
  });

  it('projects the control into the control slot', async () => {
    const { el } = await render();
    expect(el.querySelector('.row-control .ctl')?.textContent).toBe('x');
  });

  it('applies the stackable class when stackable is true', async () => {
    const { el } = await render();
    expect(el.querySelector('.row')?.classList.contains('stackable')).toBe(true);
  });

  it('sets a projected pill apart from the control', () => {
    const fixture = TestBed.createComponent(PillSlotHostComponent);
    fixture.detectChanges();
    const row = fixture.nativeElement as HTMLElement;

    expect(row.querySelector('.row-pill .pill')?.textContent).toBe('Mute');
    expect(row.querySelector('.row-control')?.children).toHaveLength(1);
  });

  it('leaves the pill slot empty when there is none, for :empty to hide', async () => {
    const { el } = await render();
    expect(el.querySelector('.row-pill')?.matches(':empty')).toBe(true);
  });

  it('leaves the description empty when there is none, for :empty to hide', async () => {
    const { el } = await renderNoDescription();
    expect(el.querySelector('.row-desc:not(.row-desc-slot)')).toBeNull();
    expect(el.querySelector('.row-desc-slot')?.childNodes).toHaveLength(0);
  });

  it('sets projected description content in the description type, under the title', async () => {
    await TestBed.configureTestingModule({
      imports: [DescriptionSlotHostComponent],
    }).compileComponents();
    const fixture = TestBed.createComponent(DescriptionSlotHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.row-main > .row-desc > a.described')?.textContent).toBe(
      '3 hidden',
    );
    expect(element.querySelector('.row-control a.described')).toBeNull();
  });

  it('does not apply the stackable class by default', async () => {
    const { el } = await renderNoDescription();
    expect(el.querySelector('.row')?.classList.contains('stackable')).toBe(false);
  });

  it('takes projected title content in place of the title text', async () => {
    await TestBed.configureTestingModule({ imports: [TitleSlotHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(TitleSlotHostComponent);
    fixture.detectChanges();
    const title = (fixture.nativeElement as HTMLElement).querySelector('.row-title');

    expect(title?.querySelector('a.named')?.textContent).toBe('Project');
    expect(title?.textContent).not.toContain('fallback');
  });

  it('projects a title info-tip next to the title', async () => {
    const { el } = await renderTitleTip();
    expect(el.querySelector('.row-title .tip')?.textContent).toBe('?');
  });

  // The slot is positional, not typed: it is "an inline adornment after the
  // title". An info-tip was its first consumer; the Experimental badge on the
  // preferences page is its second (#547).
  it('places a badge in the title slot, after the title text', async () => {
    await TestBed.configureTestingModule({ imports: [BadgeHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(BadgeHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.row-title [data-badge]')?.textContent).toBe('Experimental');
    expect(element.querySelector('.row-control [data-control]')).not.toBeNull();
  });

  // A toggle row's title is a click target, not decoration: the `for` has to
  // name the control's own id, or the click lands on nothing.
  it('renders the title as a label for the control when labelFor is set', async () => {
    await TestBed.configureTestingModule({ imports: [LabelledHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(LabelledHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.row-title label')?.getAttribute('for')).toBe('scrape-toggle');
  });

  it('leaves the title as plain text when labelFor is unset', async () => {
    const { el } = await render();
    expect(el.querySelector('.row-title label')).toBeNull();
  });

  it('renders a field error with role=alert when [error] is set', async () => {
    await TestBed.configureTestingModule({ imports: [ErrorHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(ErrorHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    const alert = element.querySelector('p.error[role="alert"]');
    expect(alert?.textContent).toContain('Bad value');
  });

  it('renders no error element when [error] is null', async () => {
    const { el } = await render();
    expect(el.querySelector('p.error')).toBeNull();
  });
});
