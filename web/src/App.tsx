import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
type Counts = Partial<Record<Action, number>>;

interface UploadResult {
  run_id: string;
  file_name: string;
  counts: Counts;
}

interface Line {
  line: number;
  action: Action;
  reason: string;
  email: string | null;
  course_code: string | null;
  role: string | null;
}

interface LinesResult {
  run_id: string;
  page: number;
  per_page: number;
  total: number;
  pages: number;
  rows: Line[];
}

const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

async function api<T>(path: string, init?: RequestInit): Promise<T> {
  const res = await fetch(path, init);
  const body: unknown = await res.json().catch(() => null);
  if (!res.ok) {
    const error =
      body !== null && typeof body === 'object' && 'error' in body && typeof body.error === 'string'
        ? body.error
        : `HTTP ${res.status}`;
    throw new Error(error);
  }
  return body as T;
}

function message(err: unknown): string {
  return err instanceof Error ? err.message : String(err);
}

export default function App(): React.JSX.Element {
  const [file, setFile] = useState<File | null>(null);
  const [run, setRun] = useState<UploadResult | null>(null);
  const [applied, setApplied] = useState<Counts | null>(null);
  const [busy, setBusy] = useState<'upload' | 'apply' | null>(null);
  const [error, setError] = useState<string | null>(null);

  const [action, setAction] = useState<Action | ''>('');
  const [reasonInput, setReasonInput] = useState('');
  const [reason, setReason] = useState('');
  const [page, setPage] = useState(1);
  const [lines, setLines] = useState<LinesResult | null>(null);
  const [reload, setReload] = useState(0); // bump to force a re-fetch even when no other dep changes

  // Reload the preview whenever the run, filters or page change.
  useEffect(() => {
    if (run === null) {
      return;
    }
    const params = new URLSearchParams({ page: String(page) });
    if (action !== '') {
      params.set('action', action);
    }
    if (reason !== '') {
      params.set('reason', reason);
    }
    let cancelled = false;
    api<LinesResult>(`/api/imports/${run.run_id}/lines?${params.toString()}`)
      .then((data) => {
        if (!cancelled) {
          setLines(data);
        }
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(message(err));
        }
      });
    return () => {
      cancelled = true;
    };
  }, [run, action, reason, page, reload]);

  const onUpload = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    if (file === null) {
      return;
    }
    setBusy('upload');
    setError(null);
    setApplied(null);
    setLines(null);
    setPage(1);
    const form = new FormData();
    form.append('file', file);
    try {
      setRun(await api<UploadResult>('/api/imports', { method: 'POST', body: form }));
    } catch (err) {
      setError(message(err));
      setRun(null);
    } finally {
      setBusy(null);
    }
  };

  const onApply = async (): Promise<void> => {
    if (run === null) {
      return;
    }
    setBusy('apply');
    setError(null);
    try {
      const result = await api<{ run_id: string; counts: Counts }>(
        `/api/imports/${run.run_id}/apply`,
        { method: 'POST' },
      );
      setApplied(result.counts);
      setPage(1); // re-fetch the preview so actions reflect what was applied
      setLines(null);
      setReload((n) => n + 1);
    } catch (err) {
      setError(message(err));
    } finally {
      setBusy(null);
    }
  };

  const onFilterSubmit = (event: FormEvent): void => {
    event.preventDefault();
    setPage(1);
    setReason(reasonInput.trim());
  };

  return (
    <main>
      <h1>Enrolment Sync</h1>

      <form onSubmit={onUpload} className="card">
        <label htmlFor="csv">Enrolment CSV export</label>
        <div className="row">
          <input
            id="csv"
            type="file"
            accept=".csv,text/csv"
            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          />
          <button type="submit" disabled={file === null || busy !== null}>
            {busy === 'upload' ? 'Uploading…' : 'Upload & preview'}
          </button>
        </div>
      </form>

      {error !== null && <p className="error" role="alert">{error}</p>}

      {run !== null && (
        <>
          <section className="card">
            <h2>
              {run.file_name} <span className="muted">(run {run.run_id.slice(0, 8)}…)</span>
            </h2>
            <ul className="counts">
              {ACTIONS.map((name) => (
                <li key={name} className={`badge ${name}`}>
                  {name}: {run.counts[name] ?? 0}
                </li>
              ))}
            </ul>
            <div className="row">
              <button type="button" onClick={onApply} disabled={busy !== null}>
                {busy === 'apply' ? 'Applying…' : 'Apply to database'}
              </button>
              <a href={`/api/imports/${run.run_id}/rejects.csv`} download>
                Download rejects.csv
              </a>
            </div>
            {applied !== null && (
              <p className="applied">
                Applied:{' '}
                {ACTIONS.map((name) => `${name} ${applied[name] ?? 0}`).join(', ')}
              </p>
            )}
          </section>

          <section className="card">
            <div className="row filters">
              <label htmlFor="action">Action</label>
              <select
                id="action"
                value={action}
                onChange={(e) => {
                  setAction(e.target.value as Action | '');
                  setPage(1);
                }}
              >
                <option value="">all</option>
                {ACTIONS.map((name) => (
                  <option key={name} value={name}>
                    {name}
                  </option>
                ))}
              </select>
              <form onSubmit={onFilterSubmit} className="row">
                <label htmlFor="reason">Reason</label>
                <input
                  id="reason"
                  type="text"
                  placeholder="e.g. invalid_email"
                  value={reasonInput}
                  onChange={(e) => setReasonInput(e.target.value)}
                />
                <button type="submit">Filter</button>
              </form>
            </div>

            {lines === null ? (
              <p className="muted">Loading…</p>
            ) : (
              <>
                <table>
                  <thead>
                    <tr>
                      <th>Line</th>
                      <th>Action</th>
                      <th>Reason</th>
                      <th>Email</th>
                      <th>Course</th>
                      <th>Role</th>
                    </tr>
                  </thead>
                  <tbody>
                    {lines.rows.map((row) => (
                      <tr key={row.line}>
                        <td>{row.line}</td>
                        <td>
                          <span className={`badge ${row.action}`}>{row.action}</span>
                        </td>
                        <td>{row.reason}</td>
                        <td>{row.email ?? ''}</td>
                        <td>{row.course_code ?? ''}</td>
                        <td>{row.role ?? ''}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                <div className="row pager">
                  <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                    ← Prev
                  </button>
                  <span>
                    Page {lines.page} of {Math.max(lines.pages, 1)} — {lines.total} rows
                  </span>
                  <button
                    type="button"
                    disabled={page >= lines.pages}
                    onClick={() => setPage(page + 1)}
                  >
                    Next →
                  </button>
                </div>
              </>
            )}
          </section>
        </>
      )}
    </main>
  );
}
