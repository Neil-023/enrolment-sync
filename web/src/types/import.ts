export type ImportAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type ImportReason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export type BatchStatus = 'previewed' | 'applied' | 'failed';

export interface ActionCounts {
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
}

export interface ReasonBreakdownItem {
  action: ImportAction;
  reason: ImportReason;
  count: number;
}

export interface BatchSummary {
  batch_id: string;
  filename: string;
  file_sha256: string;
  preview_token: string;
  status: BatchStatus;
  total_rows: number;
  counts: ActionCounts;
  reason_breakdown: ReasonBreakdownItem[];
  created_at: string;
  applied_at: string | null;
}

export interface NormalizedRow {
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  course_code: string | null;
  role: string | null;
  starts_at_utc: string | null;
  ends_at_utc: string | null;
  status: string | null;
  source_updated_at_utc: string | null;
}

export interface PreviousState {
  first_name: string;
  last_name: string;
  applies_user_name?: boolean;
  role: string;
  starts_at: string;
  ends_at: string;
  status: string;
  source_updated_at: string;
}

export interface PreviewRowItem {
  line: number;
  action: ImportAction;
  reason: ImportReason;
  detail: string | null;
  raw: Record<string, string>;
  normalized: NormalizedRow;
  previous_state: PreviousState | null;
}

export interface PreviewRowsResponse {
  batch_id: string;
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
  items: PreviewRowItem[];
}

export interface RowFilters {
  action: ImportAction | '';
  reason: ImportReason | '';
  search: string;
  page: number;
  perPage: number;
}
