import type { Action, Reason } from './types';

export const REASON_LABEL: Record<Reason, string> = {
  ok: 'Valid',
  invalid_email: 'Invalid email',
  missing_field: 'Missing field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before start',
  role_conflict_in_file: 'Role conflict in file',
  stale_source: 'Older than earlier row',
  duplicate_in_file: 'Duplicate in file',
};

export const ACTION_HELP: Record<Action, string> = {
  create: 'New enrolment will be added',
  update: 'Stored enrolment will change',
  unchanged: 'Already matches the database',
  skip: 'Row is invalid or superseded and will not be written',
  conflict: 'Rows contradict each other; fix the file',
};

function show(v: unknown): string {
  if (v === null || v === undefined || v === '') return 'empty';
  if (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean') return String(v);
  return JSON.stringify(v);
}

/** Renders one entry of a row's `changes` map as "old → new" when it has that shape. */
export function formatChange(value: unknown): string {
  if (value !== null && typeof value === 'object') {
    // Shape is not guaranteed by the API contract, so check keys before reading.
    const o = value as Record<string, unknown>;
    if ('from' in o && 'to' in o) return `${show(o.from)} → ${show(o.to)}`;
    if ('old' in o && 'new' in o) return `${show(o.old)} → ${show(o.new)}`;
    if ('stored' in o && 'incoming' in o) return `${show(o.stored)} → ${show(o.incoming)}`;
  }
  return show(value);
}
