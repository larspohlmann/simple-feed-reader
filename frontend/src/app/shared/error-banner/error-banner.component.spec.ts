import { TestBed } from '@angular/core/testing';
import { Component, signal } from '@angular/core';
import { ErrorBannerComponent } from './error-banner.component';

@Component({
  imports: [ErrorBannerComponent],
  template: `
    <app-error-banner
      [message]="message()"
      [actionLabel]="actionLabel()"
      [dismissLabel]="dismissLabel()"
      [secondaryActionLabel]="secondaryActionLabel()"
      [actionDisabled]="actionDisabled()"
      (action)="onAction()"
      (dismiss)="onDismiss()"
      (secondaryAction)="onSecondaryAction()"
    />
  `,
})
class Host {
  readonly message = signal('Something went wrong');
  readonly actionLabel = signal<string | null>(null);
  readonly dismissLabel = signal<string | null>(null);
  readonly secondaryActionLabel = signal<string | null>(null);
  readonly actionDisabled = signal(false);
  readonly onAction = jest.fn();
  readonly onSecondaryAction = jest.fn();
  readonly onDismiss = jest.fn();
}

describe('ErrorBannerComponent', () => {
  const mount = async () => {
    await TestBed.configureTestingModule({ imports: [Host] }).compileComponents();
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    return fixture;
  };

  it('renders the message inside an alert region', async () => {
    const fixture = await mount();
    const element: HTMLElement = fixture.nativeElement;
    const banner = element.querySelector('[role="alert"]') as HTMLElement;
    expect(banner).not.toBeNull();
    expect(banner.textContent).toContain('Something went wrong');
  });

  it('renders no button when no action label is given', async () => {
    const fixture = await mount();
    expect(fixture.nativeElement.querySelector('button')).toBeNull();
  });

  it('renders the action button with the given label and emits on click', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.detectChanges();

    const button = fixture.nativeElement.querySelector('.action') as HTMLButtonElement;
    expect(button.textContent?.trim()).toBe('Retry');

    button.click();
    expect(fixture.componentInstance.onAction).toHaveBeenCalledTimes(1);
  });

  it('renders no dismiss control when no dismiss label is given', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dismiss')).toBeNull();
  });

  it('renders the dismiss control with the given label and emits on click', async () => {
    const fixture = await mount();
    fixture.componentInstance.dismissLabel.set('Dismiss');
    fixture.detectChanges();

    const button = fixture.nativeElement.querySelector('.dismiss') as HTMLButtonElement;
    expect(button).not.toBeNull();
    expect(button.getAttribute('aria-label')).toBe('Dismiss');

    button.click();
    expect(fixture.componentInstance.onDismiss).toHaveBeenCalledTimes(1);
  });

  it('offers retry and dismiss together', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.componentInstance.dismissLabel.set('Dismiss');
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.action') as HTMLButtonElement).click();
    (fixture.nativeElement.querySelector('.dismiss') as HTMLButtonElement).click();
    expect(fixture.componentInstance.onAction).toHaveBeenCalledTimes(1);
    expect(fixture.componentInstance.onDismiss).toHaveBeenCalledTimes(1);
  });

  it('greys out the action when asked', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.componentInstance.actionDisabled.set(true);
    fixture.detectChanges();
    expect((fixture.nativeElement.querySelector('.action') as HTMLButtonElement).disabled).toBe(
      true,
    );
  });

  it('renders no second action without its label', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.secondary')).toBeNull();
  });

  it('renders the second action before the first and emits it', async () => {
    const fixture = await mount();
    fixture.componentInstance.actionLabel.set('Retry');
    fixture.componentInstance.secondaryActionLabel.set('Switch to offline mode');
    fixture.detectChanges();

    const buttons = [...fixture.nativeElement.querySelectorAll('.controls button')].map((button) =>
      (button as HTMLButtonElement).textContent?.trim(),
    );
    expect(buttons).toEqual(['Switch to offline mode', 'Retry']);
    (fixture.nativeElement.querySelector('.secondary') as HTMLButtonElement).click();
    expect(fixture.componentInstance.onSecondaryAction).toHaveBeenCalledTimes(1);
    expect(fixture.componentInstance.onAction).not.toHaveBeenCalled();
  });
});
