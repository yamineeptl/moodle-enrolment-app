import { ACTIONS, REASONS } from './types';
import type { Summary } from './types';
import { ACTION_HELP, REASON_LABEL } from './format';

export function SummaryBar({ summary }: { summary: Summary }) {
  const problems = REASONS.filter((r) => r !== 'ok' && (summary.reasons[r] ?? 0) > 0);
  return (
    <>
      <dl className="stats">
        <div className="stat">
          <dt>Rows</dt>
          <dd>{summary.total}</dd>
        </div>
        {ACTIONS.map((a) => (
          <div key={a} className={`stat a-${a}`} title={ACTION_HELP[a]}>
            <dt>{a}</dt>
            <dd>{summary.actions[a] ?? 0}</dd>
          </div>
        ))}
      </dl>
      {problems.length > 0 && (
        <p className="muted">
          Problems found:{' '}
          {problems.map((r) => `${REASON_LABEL[r]} (${summary.reasons[r]})`).join(', ')}
        </p>
      )}
    </>
  );
}
