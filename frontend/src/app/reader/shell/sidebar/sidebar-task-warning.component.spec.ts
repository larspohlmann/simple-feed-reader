import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { stubOverdueTasks } from '../../../../testing/feature-count-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { OverdueTasksStore } from '../../state/overdue-tasks.store';
import { SidebarTaskWarningComponent } from './sidebar-task-warning.component';

describe('SidebarTaskWarningComponent', () => {
  function mount(count: number) {
    const overdueTasks = stubOverdueTasks();
    overdueTasks.count.set(count);
    TestBed.configureTestingModule({
      imports: [SidebarTaskWarningComponent, provideTranslocoTesting()],
      providers: [provideRouter([]), { provide: OverdueTasksStore, useValue: overdueTasks }],
    });
    const fixture = TestBed.createComponent(SidebarTaskWarningComponent);
    fixture.detectChanges();
    return { element: fixture.nativeElement as HTMLElement, overdueTasks };
  }

  it('asks the store once when created', () => {
    expect(mount(0).overdueTasks.reloadIfStale).toHaveBeenCalledTimes(1);
  });

  it('renders nothing while no task is behind', () => {
    expect(mount(0).element.children).toHaveLength(0);
  });

  it('says one task is behind', () => {
    expect(mount(1).element.textContent).toContain('1 background task is behind');
  });

  it('counts several tasks', () => {
    expect(mount(19).element.textContent).toContain('19 background tasks are behind');
  });

  it('is one link to the tasks settings, named by its text alone', () => {
    const { element } = mount(2);

    const links = element.querySelectorAll('a');
    expect(links).toHaveLength(1);
    expect(links[0].getAttribute('href')).toBe('/settings/admin/tasks');
    expect(links[0].querySelector('.warning-glyph')!.getAttribute('aria-hidden')).toBe('true');
    expect(links[0].querySelector('.warning-text')!.textContent?.trim()).toBe(
      '2 background tasks are behind',
    );
  });
});
