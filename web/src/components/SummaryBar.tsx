import { getRejectsCsvUrl } from '../api/client';
import type { BatchSummary, ImportAction } from '../types/import';

interface SummaryBarProps {
  batch: BatchSummary;
  activeAction: ImportAction | '';
  isApplying: boolean;
  onSelectAction: (action: ImportAction | '') => void;
  onApply: () => Promise<void>;
}

const STAT_CARDS: ReadonlyArray<{
  key: ImportAction | '';
  label: string;
  tone: string;
}> = [
  { key: '', label: 'Total Rows', tone: 'neutral' },
  { key: 'create', label: 'Create', tone: 'create' },
  { key: 'update', label: 'Update', tone: 'update' },
  { key: 'unchanged', label: 'Unchanged', tone: 'unchanged' },
  { key: 'skip', label: 'Skip', tone: 'skip' },
  { key: 'conflict', label: 'Conflict', tone: 'conflict' },
];

export function SummaryBar({
  batch,
  activeAction,
  isApplying,
  onSelectAction,
  onApply,
}: SummaryBarProps) {
  const rejectCount = batch.counts.skip + batch.counts.conflict;
  const writeCount = batch.counts.create + batch.counts.update;
  const isApplied = batch.status === 'applied';

  const getCount = (key: ImportAction | ''): number => {
    if (key === '') {
      return batch.total_rows;
    }
    return batch.counts[key];
  };

  return (
    <section className="summary-section" aria-label="Import summary">
      <div className="summary-header">
        <div>
          <h2>
            {batch.filename}{' '}
            <span className={`status-pill status-pill--${batch.status}`}>
              {isApplied ? 'Applied' : 'Preview Only — Nothing Written Yet'}
            </span>
          </h2>
          <p className="muted">
            Batch <code>{batch.batch_id}</code>
            {batch.applied_at ? ` · Applied at ${batch.applied_at}` : ''}
          </p>
        </div>

        <div className="summary-actions">
          {rejectCount > 0 && (
            <a
              href={getRejectsCsvUrl(batch.batch_id)}
              download="rejects.csv"
              className="btn btn--secondary"
            >
              Download rejects.csv ({rejectCount})
            </a>
          )}

          <button
            type="button"
            className="btn btn--apply"
            disabled={isApplying || isApplied}
            onClick={() => void onApply()}
          >
            {isApplied
              ? 'Import Applied'
              : isApplying
                ? 'Applying to PostgreSQL…'
                : `Apply Import (${writeCount} write${writeCount === 1 ? '' : 's'})`}
          </button>
        </div>
      </div>

      {isApplied && (
        <div className="banner banner--success" role="status">
          Import applied successfully: <strong>{batch.counts.create}</strong> created,{' '}
          <strong>{batch.counts.update}</strong> updated,{' '}
          <strong>{batch.counts.unchanged}</strong> unchanged,{' '}
          <strong>{batch.counts.skip}</strong> skipped,{' '}
          <strong>{batch.counts.conflict}</strong> conflict
          {batch.counts.conflict === 1 ? '' : 's'}.
        </div>
      )}

      <div className="stat-grid">
        {STAT_CARDS.map((card) => {
          const isSelected = activeAction === card.key;
          return (
            <button
              key={card.label}
              type="button"
              className={`stat-card stat-card--${card.tone} ${isSelected ? 'stat-card--selected' : ''}`}
              onClick={() => onSelectAction(card.key)}
            >
              <span className="stat-card__label">{card.label}</span>
              <strong className="stat-card__value">{getCount(card.key).toLocaleString()}</strong>
            </button>
          );
        })}
      </div>
    </section>
  );
}
