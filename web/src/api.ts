import type { ApplyResult, PreviewCreated, RowQuery, RowsPage } from './types';

const BASE: string = import.meta.env.VITE_API_BASE ?? '';

export class ApiError extends Error {
  constructor(
    readonly code: string,
    message: string,
    readonly status: number,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  let res: Response;
  try {
    res = await fetch(`${BASE}${path}`, init);
  } catch (e) {
    if (e instanceof DOMException && e.name === 'AbortError') {
      throw e;
    }
    throw new ApiError('network', 'Cannot reach the API. Check that the server is running.', 0);
  }

  const text = await res.text();
  let body: unknown = null;
  try {
    body = text === '' ? null : JSON.parse(text);
  } catch {
    // Non-JSON body (e.g. a PHP fatal error page); handled below.
  }

  if (!res.ok) {
    const err = (body as { error?: { code?: string; message?: string } } | null)?.error;
    throw new ApiError(
      err?.code ?? 'http_error',
      err?.message ?? `The server returned an unexpected response (HTTP ${res.status}).`,
      res.status,
    );
  }
  if (body === null) {
    throw new ApiError('bad_response', 'The server returned an empty or invalid response.', res.status);
  }
  return body as T;
}

export function createPreview(file: File): Promise<PreviewCreated> {
  const form = new FormData();
  form.append('file', file);
  return request<PreviewCreated>('/api/previews', { method: 'POST', body: form });
}

export function fetchRows(token: string, query: RowQuery, signal?: AbortSignal): Promise<RowsPage> {
  const params = new URLSearchParams();
  if (query.action) params.set('action', query.action);
  if (query.reason) params.set('reason', query.reason);
  if (query.q.trim()) params.set('q', query.q.trim());
  params.set('offset', String(query.offset));
  params.set('limit', String(query.limit));
  return request<RowsPage>(`/api/previews/${token}/rows?${params.toString()}`, { signal });
}

export function applyPreview(token: string): Promise<ApplyResult> {
  return request<ApplyResult>(`/api/previews/${token}/apply`, { method: 'POST' });
}

export function rejectsUrl(token: string): string {
  return `${BASE}/api/previews/${token}/rejects.csv`;
}
