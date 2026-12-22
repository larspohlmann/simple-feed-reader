import { HttpClient, HttpEvent, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';
import { StagedMediaDto } from './composer-dto';
import { VideoFacts } from './video-facts';

@Injectable({ providedIn: 'root' })
export class ComposerMediaApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  stageFile(file: File): Observable<StagedMediaDto> {
    return this.http.post<StagedMediaDto>(`${this.base}/api/social/media`, file, {
      headers: { 'Content-Type': file.type },
    });
  }

  stageVideo(file: File, facts: VideoFacts): Observable<HttpEvent<StagedMediaDto>> {
    const { width, height, durationMs } = facts;
    let params = new HttpParams();
    for (const [name, value] of Object.entries({ width, height, durationMs })) {
      if (value !== null) params = params.set(name, value);
    }
    return this.http.post<StagedMediaDto>(`${this.base}/api/social/media/video`, file, {
      headers: { 'Content-Type': file.type || 'application/octet-stream' },
      params,
      observe: 'events',
      reportProgress: true,
    });
  }

  stageUrl(url: string): Observable<StagedMediaDto> {
    return this.http.post<StagedMediaDto>(`${this.base}/api/social/media/url`, { url });
  }
}
