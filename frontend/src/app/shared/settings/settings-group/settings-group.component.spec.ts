import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { SettingsGroupComponent } from './settings-group.component';

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group icon="smart_toy" title="For You" caption="How your feed is built">
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class HostComponent {}

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group icon="smart_toy" title="For You">
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class NoCaptionHostComponent {}

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group icon="sell" title="Tags">
      <button groupActions data-action>New tag</button>
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class ActionsHostComponent {}

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group headless>
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class HeadlessHostComponent {}

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group icon="smart_toy" [title]="''">
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class UntranslatedTitleHostComponent {}

@Component({
  imports: [SettingsGroupComponent],
  template: `
    <app-settings-group icon="rule" title="Rules" [bare]="true">
      <div data-projected>row</div>
    </app-settings-group>
  `,
})
class BareHostComponent {}

describe('SettingsGroupComponent', () => {
  async function render() {
    await TestBed.configureTestingModule({ imports: [HostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement, fixture };
  }

  async function renderNoCaption() {
    await TestBed.configureTestingModule({ imports: [NoCaptionHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(NoCaptionHostComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement, fixture };
  }

  it('renders the title', async () => {
    const { el } = await render();
    expect(el.querySelector('.g-title')?.textContent).toContain('For You');
  });

  it('renders the caption when provided', async () => {
    const { el } = await render();
    expect(el.querySelector('.g-caption')?.textContent).toContain('How your feed is built');
  });

  it('renders an icon in the group header', async () => {
    const { el } = await render();
    expect(el.querySelector('.g-icon app-icon')).not.toBeNull();
  });

  it('projects its content inside the panel', async () => {
    const { el } = await render();
    const projected = el.querySelector('.panel [data-projected]');
    expect(projected?.textContent).toBe('row');
  });

  it('omits the caption element when no caption is given', async () => {
    const { el } = await renderNoCaption();
    expect(el.querySelector('.g-caption')).toBeNull();
  });

  it('projects a groupActions element into the header, not the panel', async () => {
    await TestBed.configureTestingModule({ imports: [ActionsHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(ActionsHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.g-head [data-action]')).not.toBeNull();
    expect(element.querySelector('.panel [data-action]')).toBeNull();
  });

  it('still projects the body into the panel when actions are present', async () => {
    await TestBed.configureTestingModule({ imports: [ActionsHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(ActionsHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.panel [data-projected]')?.textContent).toBe('row');
  });

  it('keeps the header of a titled group whose title has not been translated yet', async () => {
    await TestBed.configureTestingModule({
      imports: [UntranslatedTitleHostComponent],
    }).compileComponents();
    const fixture = TestBed.createComponent(UntranslatedTitleHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.g-head')).not.toBeNull();
  });

  it('draws no panel around the content of a bare group, and keeps its head', async () => {
    await TestBed.configureTestingModule({ imports: [BareHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(BareHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.panel')?.classList).toContain('bare');
    expect(element.querySelector('.g-head')).not.toBeNull();
    expect(element.querySelector('.panel [data-projected]')?.textContent).toBe('row');
  });

  it('draws the panel by default', async () => {
    const { el } = await render();
    expect(el.querySelector('.panel')?.classList).not.toContain('bare');
  });

  it('omits the header of a headless group, so its panel continues the group above', async () => {
    await TestBed.configureTestingModule({ imports: [HeadlessHostComponent] }).compileComponents();
    const fixture = TestBed.createComponent(HeadlessHostComponent);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.g-head')).toBeNull();
    expect(element.querySelector('.panel [data-projected]')?.textContent).toBe('row');
  });
});
