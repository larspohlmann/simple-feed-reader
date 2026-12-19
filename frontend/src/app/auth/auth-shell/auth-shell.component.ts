import { Component, Input, ChangeDetectionStrategy } from '@angular/core';

@Component({
  selector: 'app-auth-shell',
  templateUrl: './auth-shell.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './auth-shell.component.scss',
})
export class AuthShellComponent {
  @Input({ required: true }) title!: string;
  @Input() subtitle: string | null = null;
}
