export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const;
export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const;
export type Reason = (typeof REASONS)[number];

export interface Summary {
  total: number;
  actions: Partial<Record<Action, number>>;
  reasons: Partial<Record<Reason, number>>;
  warnings: string[];
}

export interface PreviewCreated {
  token: string;
  summary: Summary;
}

export interface PreviewRow {
  line: number;
  action: Action;
  reason: Reason;
  message: string;
  email: string;
  course: string;
  role: string;
  // The API reports changed fields; the exact value shape is rendered
  // defensively in format.ts rather than assumed here.
  changes: Record<string, unknown>;
  raw: Record<string, string>;
}

export interface RowsPage {
  total: number;
  rows: PreviewRow[];
}

export interface RowQuery {
  action: Action | '';
  reason: Reason | '';
  q: string;
  offset: number;
  limit: number;
}

export interface ApplyResult {
  summary: Summary;
}
