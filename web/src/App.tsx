import { useRef, useState } from 'react';
import { applyImportBatch, fetchPreviewRows, uploadImportCsv } from './api/client';
import { FileUpload } from './components/FileUpload';
import { PreviewTable } from './components/PreviewTable';
import { SummaryBar } from './components/SummaryBar';
import type {
  BatchSummary,
  ImportAction,
  PreviewRowsResponse,
  RowFilters,
} from './types/import';
import './App.css';

const DEFAULT_FILTERS: RowFilters = {
  action: '',
  reason: '',
  search: '',
  page: 1,
  perPage: 50,
};

export function App() {
  const [batch, setBatch] = useState<BatchSummary | null>(null);
  const [rowsResponse, setRowsResponse] = useState<PreviewRowsResponse | null>(null);
  const [filters, setFilters] = useState<RowFilters>(DEFAULT_FILTERS);
  const [isUploading, setIsUploading] = useState(false);
  const [isLoadingRows, setIsLoadingRows] = useState(false);
  const [isApplying, setIsApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const requestIdRef = useRef(0);

  const loadRows = async (batchId: string, activeFilters: RowFilters) => {
    const requestId = ++requestIdRef.current;
    setError(null);
    setIsLoadingRows(true);
    try {
      const data = await fetchPreviewRows(batchId, activeFilters);
      if (requestId === requestIdRef.current) {
        setRowsResponse(data);
      }
    } catch (err: unknown) {
      if (requestId === requestIdRef.current) {
        setError(err instanceof Error ? err.message : 'Failed to load preview rows.');
      }
    } finally {
      if (requestId === requestIdRef.current) {
        setIsLoadingRows(false);
      }
    }
  };

  const handleUpload = async (file: File) => {
    setError(null);
    setIsUploading(true);
    try {
      const summary = await uploadImportCsv(file);
      setFilters(DEFAULT_FILTERS);
      setRowsResponse(null);
      setBatch(summary);
      await loadRows(summary.batch_id, DEFAULT_FILTERS);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Upload failed.');
    } finally {
      setIsUploading(false);
    }
  };

  const handleApply = async () => {
    if (batch === null || isApplying) {
      return;
    }
    setError(null);
    setIsApplying(true);
    try {
      const updated = await applyImportBatch(batch.batch_id, batch.preview_token);
      const resetFilters: RowFilters = { ...filters, page: 1 };
      setBatch(updated);
      setFilters(resetFilters);
      await loadRows(updated.batch_id, resetFilters);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Failed to apply import.');
    } finally {
      setIsApplying(false);
    }
  };

  const handleSelectAction = (action: ImportAction | '') => {
    if (batch === null) {
      return;
    }
    const nextFilters: RowFilters = { ...filters, action, page: 1 };
    setFilters(nextFilters);
    void loadRows(batch.batch_id, nextFilters);
  };

  const handleFiltersChange = (patch: Partial<RowFilters>) => {
    if (batch === null) {
      return;
    }
    const nextFilters: RowFilters = { ...filters, ...patch };
    setFilters(nextFilters);
    void loadRows(batch.batch_id, nextFilters);
  };

  return (
    <div className="app-shell">
      <header className="app-header">
        <h1>Enrolment Sync</h1>
        <p className="muted">
          Upload an SIS CSV export to validate, review the diff preview, download rejects, and apply
          changes to PostgreSQL.
        </p>
      </header>

      <main className="app-main">
        <FileUpload isUploading={isUploading} onUpload={handleUpload} />

        {error !== null && (
          <div className="banner banner--error" role="alert">
            <strong>Error:</strong> {error}
          </div>
        )}

        {batch !== null && (
          <>
            <SummaryBar
              batch={batch}
              activeAction={filters.action}
              isApplying={isApplying}
              onSelectAction={handleSelectAction}
              onApply={handleApply}
            />
            <PreviewTable
              key={batch.batch_id}
              rowsResponse={rowsResponse}
              reasonBreakdown={batch.reason_breakdown}
              filters={filters}
              isLoading={isLoadingRows}
              onFiltersChange={handleFiltersChange}
            />
          </>
        )}
      </main>
    </div>
  );
}

export default App;
