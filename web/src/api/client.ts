import type {
  BatchSummary,
  PreviewRowsResponse,
  RowFilters,
} from '../types/import';

const API_BASE_URL: string =
  (import.meta.env.VITE_API_URL as string | undefined)?.replace(/\/+$/, '') ||
  'http://localhost:8080';

interface ApiErrorPayload {
  error?: string;
}

async function parseJsonOrThrow<T>(response: Response): Promise<T> {
  const text = await response.text();
  let parsed: unknown = null;

  if (text.trim() !== '') {
    try {
      parsed = JSON.parse(text);
    } catch {
      if (!response.ok) {
        throw new Error(`Request failed (${response.status}): ${text}`);
      }
      throw new Error('Server returned an invalid JSON response.');
    }
  }

  if (!response.ok) {
    const errObj = parsed as ApiErrorPayload | null;
    throw new Error(errObj?.error || `Request failed with status ${response.status}.`);
  }

  return parsed as T;
}

export async function uploadImportCsv(file: File): Promise<BatchSummary> {
  const formData = new FormData();
  formData.append('file', file);

  const response = await fetch(`${API_BASE_URL}/api/imports`, {
    method: 'POST',
    body: formData,
  });

  return parseJsonOrThrow<BatchSummary>(response);
}

export async function fetchPreviewRows(
  batchId: string,
  filters: RowFilters,
): Promise<PreviewRowsResponse> {
  const params = new URLSearchParams();
  params.set('page', String(filters.page));
  params.set('per_page', String(filters.perPage));

  if (filters.action !== '') {
    params.set('action', filters.action);
  }
  if (filters.reason !== '') {
    params.set('reason', filters.reason);
  }
  if (filters.search.trim() !== '') {
    params.set('search', filters.search.trim());
  }

  const response = await fetch(
    `${API_BASE_URL}/api/imports/${encodeURIComponent(batchId)}/rows?${params.toString()}`,
  );

  return parseJsonOrThrow<PreviewRowsResponse>(response);
}

export async function applyImportBatch(
  batchId: string,
  previewToken: string,
): Promise<BatchSummary> {
  const response = await fetch(
    `${API_BASE_URL}/api/imports/${encodeURIComponent(batchId)}/apply`,
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ preview_token: previewToken }),
    },
  );

  return parseJsonOrThrow<BatchSummary>(response);
}

export function getRejectsCsvUrl(batchId: string): string {
  return `${API_BASE_URL}/api/imports/${encodeURIComponent(batchId)}/rejects.csv`;
}
