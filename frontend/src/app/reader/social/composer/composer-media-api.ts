import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';
import { StagedMediaDto } from './composer-dto';

/** Where an image waits until the post goes out: the file the reader picked, or the address of one. */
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
