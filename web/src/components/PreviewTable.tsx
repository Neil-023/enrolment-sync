import { useState } from 'react';
import type { FormEvent } from 'react';
import type {
    ImportAction,
    ImportReason,
    PreviewRowItem,
    PreviewRowsResponse,
    ReasonBreakdownItem,
    RowFilters,
} from '../types/import';

interface PreviewTableProps {
    rowsResponse: PreviewRowsResponse | null;
    reasonBreakdown: ReasonBreakdownItem[];
    filters: RowFilters;
    isLoading: boolean;
    onFiltersChange: (next: Partial<RowFilters>) => void;
}

const ALL_ACTIONS: ReadonlyArray<ImportAction> = [
    'create',
    'update',
    'unchanged',
    'skip',
    'conflict',
];

const ALL_REASONS: ReadonlyArray<ImportReason> = [
    'ok',
    'invalid_email',
    'missing_field',
    'bad_date',
    'ends_before_start',
    'role_conflict_in_file',
    'stale_source',
    'duplicate_in_file',
];

interface FieldDiff {
    field: string;
    before: string;
    after: string;
}

function computeFieldDiffs(row: PreviewRowItem): FieldDiff[] {
    const prev = row.previous_state;
    const norm = row.normalized;
    if (prev === null || row.action !== 'update') {
        return [];
    }

    const pairs: Array<[string, string, string | null]> = [];
    if (prev.applies_user_name !== false) {
        pairs.push(
            ['first_name', prev.first_name, norm.first_name],
            ['last_name', prev.last_name, norm.last_name],
        );
    }
    pairs.push(
        ['role', prev.role, norm.role],
        ['status', prev.status, norm.status],
        ['starts_at', prev.starts_at, norm.starts_at_utc],
        ['ends_at', prev.ends_at, norm.ends_at_utc],
    );

    const diffs: FieldDiff[] = [];
    for (const [field, before, after] of pairs) {
        if (after !== null && before !== after) {
            diffs.push({ field, before, after });
        }
    }
    return diffs;
}

function getRawField(raw: Record<string, string>, key: string): string | undefined {
    if (key in raw) {
        return raw[key];
    }
    const lower = key.toLowerCase();
    for (const [k, v] of Object.entries(raw)) {
        if (k.toLowerCase() === lower) {
            return v;
        }
    }
    return undefined;
}

export function PreviewTable({
    rowsResponse,
    reasonBreakdown,
    filters,
    isLoading,
    onFiltersChange,
}: PreviewTableProps) {
    const [searchInput, setSearchInput] = useState(filters.search);

    const handleSearchSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        onFiltersChange({ search: searchInput, page: 1 });
    };

    const handleReset = () => {
        setSearchInput('');
        onFiltersChange({ action: '', reason: '', search: '', page: 1 });
    };

    const reasonCounts = new Map<ImportReason, number>();
    for (const entry of reasonBreakdown) {
        reasonCounts.set(entry.reason, (reasonCounts.get(entry.reason) ?? 0) + entry.count);
    }

    const hasActiveFilters =
        filters.action !== '' || filters.reason !== '' || filters.search.trim() !== '';

    return (
        <section className="table-section" aria-label="Diff preview rows">
            <div className="filter-bar">
                <label className="filter-field">
                    <span>Action</span>
                    <select
                        value={filters.action}
                        onChange={(e) =>
                            onFiltersChange({
                                action: e.target.value as ImportAction | '',
                                page: 1,
                            })
                        }
                    >
                        <option value="">All actions</option>
                        {ALL_ACTIONS.map((act) => (
                            <option key={act} value={act}>
                                {act}
                            </option>
                        ))}
                    </select>
                </label>

                <label className="filter-field">
                    <span>Reason</span>
                    <select
                        value={filters.reason}
                        onChange={(e) =>
                            onFiltersChange({
                                reason: e.target.value as ImportReason | '',
                                page: 1,
                            })
                        }
                    >
                        <option value="">All reasons</option>
                        {ALL_REASONS.map((reason) => {
                            const count = reasonCounts.get(reason);
                            return (
                                <option key={reason} value={reason}>
                                    {reason}
                                    {count !== undefined ? ` (${count})` : ''}
                                </option>
                            );
                        })}
                    </select>
                </label>

                <form className="search-form" onSubmit={handleSearchSubmit}>
                    <label className="filter-field filter-field--grow">
                        <span>Search email / course / raw row</span>
                        <input
                            type="search"
                            placeholder="e.g. user15@example.com or ENG120"
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                        />
                    </label>
                    <button type="submit" className="btn btn--secondary">
                        Search
                    </button>
                </form>

                {hasActiveFilters && (
                    <button type="button" className="btn btn--ghost" onClick={handleReset}>
                        Clear filters
                    </button>
                )}
            </div>

            <div className="table-meta">
                <span>
                    {rowsResponse
                        ? `Showing ${rowsResponse.items.length} of ${rowsResponse.total.toLocaleString()} matching row(s)`
                        : 'Loading rows…'}
                </span>

                <label className="per-page-select">
                    <span>Rows per page</span>
                    <select
                        value={filters.perPage}
                        onChange={(e) => onFiltersChange({ perPage: Number(e.target.value), page: 1 })}
                    >
                        <option value={25}>25</option>
                        <option value={50}>50</option>
                        <option value={100}>100</option>
                    </select>
                </label>
            </div>

            <div className="table-wrapper">
                <table className="preview-table">
                    <thead>
                        <tr>
                            <th>Line</th>
                            <th>Action</th>
                            <th>Reason</th>
                            <th>Person &amp; Course</th>
                            <th>Role / Status</th>
                            <th>Schedule (UTC)</th>
                            <th>What Changes / Why</th>
                        </tr>
                    </thead>
                    <tbody>
                        {isLoading && (
                            <tr>
                                <td colSpan={7} className="empty-cell">
                                    Loading preview rows…
                                </td>
                            </tr>
                        )}

                        {!isLoading && rowsResponse !== null && rowsResponse.items.length === 0 && (
                            <tr>
                                <td colSpan={7} className="empty-cell">
                                    No rows match the current filters.
                                </td>
                            </tr>
                        )}

                        {!isLoading &&
                            rowsResponse?.items.map((row) => {
                                const email = row.normalized.email ?? getRawField(row.raw, 'email') ?? '—';
                                const firstName = row.normalized.first_name ?? getRawField(row.raw, 'first_name') ?? '';
                                const lastName = row.normalized.last_name ?? getRawField(row.raw, 'last_name') ?? '';
                                const displayName = `${firstName} ${lastName}`.trim() || '—';
                                const course = row.normalized.course_code ?? getRawField(row.raw, 'course_code') ?? '—';
                                const role = row.normalized.role ?? getRawField(row.raw, 'role') ?? '—';
                                const status = row.normalized.status ?? getRawField(row.raw, 'status') ?? '—';
                                const startsAt = row.normalized.starts_at_utc ?? getRawField(row.raw, 'starts_at') ?? '—';
                                const endsAt = row.normalized.ends_at_utc ?? getRawField(row.raw, 'ends_at') ?? '—';
                                const updatedAt =
                                    row.normalized.source_updated_at_utc ??
                                    getRawField(row.raw, 'source_updated_at') ??
                                    '—';
                                const diffs = computeFieldDiffs(row);
                                return (
                                    <tr key={row.line}>
                                        <td className="mono">{row.line}</td>
                                        <td>
                                            <span className={`badge badge--${row.action}`}>{row.action}</span>
                                        </td>
                                        <td>
                                            <code className="reason-code">{row.reason}</code>
                                        </td>
                                        <td>
                                            <div className="cell-primary">{email}</div>
                                            <div className="cell-secondary">
                                                {displayName} · <strong>{course}</strong>
                                            </div>
                                        </td>
                                        <td>
                                            <div className="cell-primary">{role}</div>
                                            <div className="cell-secondary">{status}</div>
                                        </td>
                                        <td className="mono cell-dates">
                                            <div>{startsAt}</div>
                                            <div>to {endsAt}</div>
                                            <div className="cell-secondary">src: {updatedAt}</div>
                                        </td>
                                        <td>
                                            {diffs.length > 0 ? (
                                                <ul className="diff-list">
                                                    {diffs.map((d) => (
                                                        <li key={d.field}>
                                                            <code>{d.field}</code>:{' '}
                                                            <span className="diff-old">{d.before}</span> →{' '}
                                                            <span className="diff-new">{d.after}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            ) : (
                                                <span>{row.detail ?? '—'}</span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                    </tbody>
                </table>
            </div>

            {rowsResponse !== null && rowsResponse.total_pages > 1 && (
                <div className="pagination">
                    <button
                        type="button"
                        className="btn btn--secondary"
                        disabled={filters.page <= 1 || isLoading}
                        onClick={() => onFiltersChange({ page: filters.page - 1 })}
                    >
                        Previous
                    </button>
                    <span>
                        Page <strong>{rowsResponse.page}</strong> of{' '}
                        <strong>{rowsResponse.total_pages.toLocaleString()}</strong>
                    </span>
                    <button
                        type="button"
                        className="btn btn--secondary"
                        disabled={filters.page >= rowsResponse.total_pages || isLoading}
                        onClick={() => onFiltersChange({ page: filters.page + 1 })}
                    >
                        Next
                    </button>
                </div>
            )}
        </section>
    );
}
