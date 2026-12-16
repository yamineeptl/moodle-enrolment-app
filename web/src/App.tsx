import { useCallback, useState } from 'react';
import { ApiError, applyPreview, createPreview, rejectsUrl } from './api';
import { PreviewTable } from './PreviewTable';
import { SummaryBar } from './SummaryBar';
import { UploadPanel } from './UploadPanel';
import type { Summary } from './types';

type Phase = 'idle' | 'uploading' | 'preview' | 'applying' | 'applied';

interface Session {
  token: string;
  fileName: string;
  summary: Summary;
}

function messageOf(e: unknown): string {
  return e instanceof ApiError || e instanceof Error ? e.message : 'Something went wrong.';
}

export function App() {
  const [phase, setPhase] = useState<Phase>('idle');
  const [session, setSession] = useState<Session | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [confirming, setConfirming] = useState(false);

  const reset = useCallback(() => {
    setPhase('idle');
    setSession(null);
    setError(null);
    setConfirming(false);
  }, []);

  const onFile = useCallback(async (file: File) => {
    setError(null);
    setPhase('uploading');
    try {
      const created = await createPreview(file);
      setSession({ token: created.token, fileName: file.name, summary: created.summary });
      setPhase('preview');
    } catch (e) {
      setError(messageOf(e));
      setPhase('idle');
    }
  }, []);

  const onApply = useCallback(async () => {
    if (!session) return;
    setError(null);
    setConfirming(false);
    setPhase('applying');
    try {
      const result = await applyPreview(session.token);
      setSession({ ...session, summary: result.summary });
      setPhase('applied');
    } catch (e) {
      setError(messageOf(e));
      setPhase('preview');
    }
  }, [session]);

  const counts = session?.summary.actions ?? {};
  const writes = (counts.create ?? 0) + (counts.update ?? 0);
  const rejected = (counts.skip ?? 0) + (counts.conflict ?? 0);
  const applied = phase === 'applied';

  return (
    <main className="page">
      <header className="top">
        <h1>Enrolment Sync</h1>
        {session && (
          <button type="button" className="link" onClick={reset} disabled={phase === 'applying'}>
            Start over
          </button>
        )}
      </header>

      {error && (
        <div className="banner error" role="alert">
          {error}
        </div>
      )}

      {!session && <UploadPanel busy={phase === 'uploading'} onFile={onFile} />}

      {session && (
        <>
          <section aria-labelledby="sum-h" className="block">
            <h2 id="sum-h">
              {applied ? 'Import applied' : 'Preview'} <span className="muted">{session.fileName}</span>
            </h2>
            <SummaryBar summary={session.summary} />
            {session.summary.warnings.length > 0 && (
              <ul className="banner warn">
                {session.summary.warnings.map((w) => (
                  <li key={w}>{w}</li>
                ))}
              </ul>
            )}
          </section>

          <section className="actions" aria-label="Import actions">
            {!applied && !confirming && (
              <button
                type="button"
                className="primary"
                disabled={phase === 'applying'}
                onClick={() => setConfirming(true)}
              >
                Apply import
              </button>
            )}
            {!applied && confirming && (
              <div className="confirm" role="group" aria-label="Confirm import">
                <span>
                  This writes {counts.create ?? 0} new and {counts.update ?? 0} updated enrolments
                  {writes === 0 ? ' (nothing will change)' : ''}.
                </span>
                <button type="button" className="primary" onClick={onApply}>
                  Confirm and apply
                </button>
                <button type="button" onClick={() => setConfirming(false)}>
                  Cancel
                </button>
              </div>
            )}
            {phase === 'applying' && <span className="muted">Applying…</span>}
            {applied && (
              <p className="banner ok" role="status">
                Done. Importing this file again will change nothing.
              </p>
            )}
            {rejected > 0 && (
              <a className="button" href={rejectsUrl(session.token)} download="rejects.csv">
                Download rejects.csv ({rejected} {rejected === 1 ? 'row' : 'rows'})
              </a>
            )}
          </section>

          <PreviewTable token={session.token} />
        </>
      )}
    </main>
  );
}
