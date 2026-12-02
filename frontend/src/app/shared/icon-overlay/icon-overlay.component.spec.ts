import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ICON_GROUPS } from '../icon-choices';
import { IconOverlayComponent } from './icon-overlay.component';

describe('IconOverlayComponent', () => {
  let fixture: ComponentFixture<IconOverlayComponent>;
  const dialogRef = { close: jest.fn() };

  const root = (): HTMLElement => fixture.nativeElement;
  const tiles = (): HTMLButtonElement[] => Array.from(root().querySelectorAll('.tile'));
  const tile = (name: string): HTMLButtonElement => {
    const found = tiles().find((candidate) => candidate.getAttribute('aria-label') === name);
    if (!found) throw new Error(`no tile ${name}`);
    return found;
  };
  const type = (value: string): void => {
    const input = root().querySelector('input[type=search]') as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  beforeEach(async () => {
    dialogRef.close.mockReset();
    await TestBed.configureTestingModule({
      imports: [IconOverlayComponent, provideTranslocoTesting()],
      providers: [
        { provide: DIALOG_DATA, useValue: { current: 'trophy' } },
        { provide: DialogRef, useValue: dialogRef },
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(IconOverlayComponent);
    fixture.detectChanges();
  });

  it('renders a heading per group and a named tile per icon', () => {
    expect(root().querySelectorAll('h3')).toHaveLength(ICON_GROUPS.length);
    expect(tiles()).toHaveLength(ICON_GROUPS.flatMap((group) => group.icons).length);
    const first = tiles()[0];
    expect(first.querySelector('.name')?.textContent?.trim()).toBe(
      first.getAttribute('aria-label'),
    );
  });

  it('marks the current icon', () => {
    const current = root().querySelectorAll('.tile.on');
    expect(current).toHaveLength(1);
    expect(current[0].getAttribute('aria-label')).toBe('trophy');
    expect(current[0].getAttribute('aria-pressed')).toBe('true');
  });

  it('closes with the picked icon', () => {
    tile('coffee').click();
    expect(dialogRef.close).toHaveBeenCalledWith('coffee');
  });

  it('closes without a value on cancel', () => {
    const cancel = root().querySelector('app-button[footer] button') as HTMLButtonElement;
    cancel.click();
    expect(dialogRef.close).toHaveBeenCalledWith();
  });

  it('hides groups without a match and shows the empty line', () => {
    type('zzz');
    expect(root().querySelectorAll('h3')).toHaveLength(0);
    expect(tiles()).toHaveLength(0);
    expect(root().querySelector('.empty')?.textContent?.trim()).toBe(
      'No icon name matches this search.',
    );
  });

  it('filters the tiles as you type', () => {
    type('trophy');
    expect(tiles()).toHaveLength(1);
  });
});
