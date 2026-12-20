import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';
import { StagedMediaDto } from './composer-dto';

@Injectable({ providedIn: 'root' })
export class ComposerMediaApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  stageFile(file: File): Observable<StagedMediaDto> {
    return this.http.post<StagedMediaDto>(`${this.base}/api/social/media`, file, {
      headers: { 'Content-Type': file.type },
    });
  }

  stageUrl(url: string): Observable<StagedMediaDto> {
    return this.http.post<StagedMediaDto>(`${this.base}/api/social/media/url`, { url });
  }
}
