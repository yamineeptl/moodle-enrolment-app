import { useEffect, useState } from 'react';
import { ApiError, fetchRows } from './api';
import { ACTION_HELP, REASON_LABEL, formatChange } from './format';
import { ACTIONS, REASONS } from './types';
import type { Action, Reason, RowQuery, RowsPage } from './types';

const PAGE = 100;

export function PreviewTable({ token }: { token: string }) {
  const [action, setAction] = useState<Action | ''>('');
  const [reason, setReason] = useState<Reason | ''>('');
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [offset, setOffset] = useState(0);
  const [page, setPage] = useState<RowsPage | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  // Debounce free-text search so we do not query on every keystroke.
  useEffect(() => {
    const t = setTimeout(() => {
      setQ(search);
      setOffset(0);
    }, 300);
    return () => clearTimeout(t);
  }, [search]);

  useEffect(() => {
    const ctl = new AbortController();
    const query: RowQuery = { action, reason, q, offset, limit: PAGE };
    setLoading(true);
    setError(null);
    fetchRows(token, query, ctl.signal)
      .then((p) => {
        setPage(p);
        setLoading(false);
      })
      .catch((e: unknown) => {
        if (e instanceof DOMException && e.name === 'AbortError') return;
        setError(e instanceof ApiError ? e.message : 'Could not load rows.');
        setLoading(false);
      });
    return () => ctl.abort();
  }, [token, action, reason, q, offset]);

  const total = page?.total ?? 0;
  const from = total === 0 ? 0 : offset + 1;
  const to = Math.min(offset + PAGE, total);

  return (
    <section aria-labelledby="rows-h" className="block">
      <h2 id="rows-h">Rows</h2>
      <div className="filters">
        <label>
          Action
          <select
            value={action}
            onChange={(e) => {
              setAction(e.target.value as Action | '');
              setOffset(0);
            }}
          >
            <option value="">All</option>
            {ACTIONS.map((a) => (
              <option key={a} value={a}>
                {a}
              </option>
            ))}
          </select>
        </label>
        <label>
          Reason
          <select
            value={reason}
            onChange={(e) => {
              setReason(e.target.value as Reason | '');
              setOffset(0);
            }}
          >
            <option value="">All</option>
            {REASONS.map((r) => (
              <option key={r} value={r}>
                {REASON_LABEL[r]}
              </option>
            ))}
          </select>
        </label>
        <label className="grow">
          Search
          <input
            type="search"
            placeholder="Email or course code"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </label>
      </div>

      {error && (
        <div className="banner error" role="alert">
          {error}
        </div>
      )}

      <div className="scroll">
        <table>
          <thead>
            <tr>
              <th scope="col">Line</th>
              <th scope="col">Action</th>
              <th scope="col">Email</th>
              <th scope="col">Course</th>
              <th scope="col">Role</th>
              <th scope="col">What and why</th>
            </tr>
          </thead>
          <tbody>
            {page?.rows.map((r) => (
              <tr key={r.line}>
                <td className="num">{r.line}</td>
                <td>
                  <span className={`tag a-${r.action}`} title={ACTION_HELP[r.action]}>
                    {r.action}
                  </span>
                </td>
                <td>{r.email || <span className="muted">{r.raw['email'] || 'empty'}</span>}</td>
                <td>{r.course || <span className="muted">{r.raw['course_code'] || 'empty'}</span>}</td>
                <td>{r.role || <span className="muted">{r.raw['role'] || 'empty'}</span>}</td>
                <td>
                  <div>{r.message || REASON_LABEL[r.reason]}</div>
                  <div className="muted small">{r.reason}</div>
                  {Object.keys(r.changes).length > 0 && (
                    <ul className="changes">
                      {Object.entries(r.changes).map(([field, v]) => (
                        <li key={field}>
                          <strong>{field}</strong>: {formatChange(v)}
                        </li>
                      ))}
                    </ul>
                  )}
                </td>
              </tr>
            ))}
            {!loading && page?.rows.length === 0 && (
              <tr>
                <td colSpan={6} className="empty">
                  No rows match these filters.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>

      <div className="pager">
        <span className="muted" aria-live="polite">
          {loading ? 'Loading…' : `${from}–${to} of ${total}`}
        </span>
        <button type="button" disabled={offset === 0 || loading} onClick={() => setOffset(Math.max(0, offset - PAGE))}>
          Previous
        </button>
        <button type="button" disabled={to >= total || loading} onClick={() => setOffset(offset + PAGE)}>
          Next
        </button>
      </div>
    </section>
  );
}
