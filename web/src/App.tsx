import { useMemo, useState } from 'react';
import {
  ActionType,
  ApplyResponse,
  buildRejectsCsv,
  previewCsv,
  PreviewResponse,
  applyImport,
} from './api';

const ACTION_COLORS: Record<ActionType, string> = {
  create: '#166534',
  update: '#1d4ed8',
  unchanged: '#4b5563',
  skip: '#b45309',
  conflict: '#b91c1c',
};

export default function App() {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [applied, setApplied] = useState<ApplyResponse | null>(null);
  const [actionFilter, setActionFilter] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState<string>('');
  const [loading, setLoading] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  const filteredRows = useMemo(() => {
    if (!preview) return [];
    const q = searchQuery.trim().toLowerCase();
    return preview.rows.filter((row) => {
      if (actionFilter !== 'all' && row.action !== actionFilter) return false;
      if (q === '') return true;
      return (
        row.email.toLowerCase().includes(q) ||
        row.course_code.toLowerCase().includes(q) ||
        row.display_name.toLowerCase().includes(q) ||
        row.reason.toLowerCase().includes(q)
      );
    });
  }, [preview, actionFilter, searchQuery]);

  const handleUploadPreview = async () => {
    if (!selectedFile) return;
    setLoading(true);
    setError(null);
    setApplied(null);
    try {
      const data = await previewCsv(selectedFile);
      setPreview(data);
      setActionFilter('all');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unexpected error');
    } finally {
      setLoading(false);
    }
  };

  const handleApply = async () => {
    if (!preview) return;
    setLoading(true);
    setError(null);
    try {
      const result = await applyImport(preview.upload_id, preview.preview_token);
      setApplied(result);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unexpected error');
    } finally {
      setLoading(false);
    }
  };

  const handleDownloadRejects = () => {
    const rejects = applied?.rejects ?? preview?.rejects ?? [];
    const csv = buildRejectsCsv(rejects);
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'rejects.csv';
    link.click();
    URL.revokeObjectURL(url);
  };

  return (
    <div style={{ fontFamily: 'system-ui, sans-serif', maxWidth: 1120, margin: '2rem auto', padding: '0 1rem' }}>
      <h1>Enrolment Sync</h1>
      <p style={{ color: '#4b5563' }}>
        Upload an SIS enrolment CSV to inspect the diff preview before applying changes to PostgreSQL.
      </p>

      <div style={{ display: 'flex', gap: '0.75rem', alignItems: 'center', marginBottom: '1.5rem' }}>
        <input
          type="file"
          accept=".csv,text/csv"
          onChange={(e) => setSelectedFile(e.target.files?.[0] ?? null)}
        />
        <button disabled={!selectedFile || loading} onClick={handleUploadPreview}>
          {loading ? 'Processing...' : 'Upload & Preview'}
        </button>
      </div>

      {error && (
        <div style={{ padding: '0.75rem 1rem', background: '#fee2e2', color: '#991b1b', borderRadius: 6, marginBottom: '1rem' }}>
          {error}
        </div>
      )}

      {applied && (
        <div style={{ padding: '1rem', background: '#dcfce7', color: '#166534', borderRadius: 6, marginBottom: '1.5rem' }}>
          <strong>Import Applied:</strong> {applied.counts.create} created, {applied.counts.update} updated,{' '}
          {applied.counts.unchanged} unchanged, {applied.counts.skip} skipped, {applied.counts.conflict} conflicts,{' '}
          {applied.deleted_stale_enrolments} stale enrolments removed.
        </div>
      )}

      {preview && (
        <>
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem', alignItems: 'center', marginBottom: '1rem' }}>
            {(['all', 'create', 'update', 'unchanged', 'skip', 'conflict'] as const).map((status) => {
              const count = status === 'all' ? preview.total_rows : preview.counts[status];
              return (
                <button
                  key={status}
                  onClick={() => setActionFilter(status)}
                  style={{
                    padding: '0.4rem 0.8rem',
                    fontWeight: actionFilter === status ? 700 : 400,
                    border: actionFilter === status ? '2px solid #111827' : '1px solid #d1d5db',
                    borderRadius: 6,
                    background: '#fff',
                    cursor: 'pointer',
                  }}
                >
                  {status.toUpperCase()} ({count})
                </button>
              );
            })}

            <input
              type="text"
              placeholder="Filter by email, course, reason..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              style={{ padding: '0.4rem 0.6rem', border: '1px solid #d1d5db', borderRadius: 6, minWidth: 220 }}
            />

            {preview.rejects.length > 0 && (
              <button onClick={handleDownloadRejects} style={{ marginLeft: 'auto' }}>
                Download rejects.csv ({preview.rejects.length})
              </button>
            )}

            {!applied && (
              <button
                onClick={handleApply}
                disabled={loading}
                style={{
                  background: '#111827',
                  color: '#fff',
                  padding: '0.5rem 1rem',
                  borderRadius: 6,
                  border: 'none',
                  cursor: 'pointer',
                }}
              >
                Apply Import
              </button>
            )}
          </div>

          <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '0.9rem' }}>
            <thead>
              <tr style={{ background: '#f3f4f6', textAlign: 'left' }}>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Line</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Action</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Reason</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Email</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Name</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Course</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Role</th>
                <th style={{ padding: '0.5rem', borderBottom: '1px solid #d1d5db' }}>Diff / Detail</th>
              </tr>
            </thead>
            <tbody>
              {filteredRows.map((row) => (
                <tr key={row.line} style={{ borderBottom: '1px solid #e5e7eb' }}>
                  <td style={{ padding: '0.5rem' }}>{row.line}</td>
                  <td style={{ padding: '0.5rem', fontWeight: 600, color: ACTION_COLORS[row.action] }}>
                    {row.action}
                  </td>
                  <td style={{ padding: '0.5rem' }}>
                    <code>{row.reason}</code>
                  </td>
                  <td style={{ padding: '0.5rem' }}>{row.email}</td>
                  <td style={{ padding: '0.5rem' }}>{row.display_name}</td>
                  <td style={{ padding: '0.5rem' }}>{row.course_code}</td>
                  <td style={{ padding: '0.5rem' }}>{row.role}</td>
                  <td style={{ padding: '0.5rem' }}>
                    {Object.keys(row.changes).length > 0 ? (
                      Object.entries(row.changes).map(([field, diff]) => (
                        <div key={field}>
                          <strong>{field}:</strong> {diff.from} → {diff.to}
                        </div>
                      ))
                    ) : (
                      <span>{row.detail}</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </>
      )}
    </div>
  );
}
