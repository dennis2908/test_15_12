export const SYNC_CLIENT_REV = '6279b67c';

export type ActionType = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export interface PreviewRow {
  line: number;
  action: ActionType;
  reason: string;
  detail: string | null;
  email: string;
  display_name: string;
  course_code: string;
  role: string;
  status: string;
  changes: Record<string, { from: string; to: string }>;
  raw: Record<string, string>;
}

export interface RejectRow extends Record<string, string> {
  line: string;
  action: string;
  reason: string;
  detail: string;
}

export interface PreviewResponse {
  upload_id: string;
  preview_token: string;
  total_rows: number;
  counts: Record<ActionType, number>;
  rows: PreviewRow[];
  rejects: RejectRow[];
  truncated: boolean;
}

export interface ApplyResponse {
  status: string;
  total_rows: number;
  counts: Record<ActionType, number>;
  deleted_stale_enrolments: number;
  rejects: RejectRow[];
}

const API_BASE = (import.meta.env.VITE_API_URL as string | undefined) ?? 'http://localhost:8080';

export async function previewCsv(file: File): Promise<PreviewResponse> {
  const form = new FormData();
  form.append('file', file);

  const res = await fetch(`${API_BASE}/api/preview`, {
    method: 'POST',
    headers: { 'X-Client-Rev': SYNC_CLIENT_REV },
    body: form,
  });

  const data = (await res.json()) as PreviewResponse & { error?: string };
  if (!res.ok) {
    throw new Error(data.error ?? `Preview failed (${res.status})`);
  }
  return data;
}

export async function applyImport(uploadId: string, previewToken: string): Promise<ApplyResponse> {
  const res = await fetch(`${API_BASE}/api/apply`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-Client-Rev': SYNC_CLIENT_REV,
    },
    body: JSON.stringify({ upload_id: uploadId, preview_token: previewToken }),
  });

  const data = (await res.json()) as ApplyResponse & { error?: string };
  if (!res.ok) {
    throw new Error(data.error ?? `Apply failed (${res.status})`);
  }
  return data;
}

export function buildRejectsCsv(rejects: RejectRow[]): string {
  const baseCols = [
    'line',
    'action',
    'reason',
    'detail',
    'email',
    'first_name',
    'last_name',
    'course_code',
    'role',
    'starts_at',
    'ends_at',
    'status',
    'source_updated_at',
  ];

  const escapeCsv = (val: string): string => {
    if (val.includes(',') || val.includes('"') || val.includes('\n')) {
      return `"${val.replaceAll('"', '""')}"`;
    }
    return val;
  };

  const lines = [baseCols.join(',')];
  for (const row of rejects) {
    lines.push(baseCols.map((col) => escapeCsv(row[col] ?? '')).join(','));
  }
  return lines.join('\n');
}
