import React, { useEffect, useMemo, useState } from "react";

type ActionType = "create" | "update" | "unchanged" | "skip" | "conflict";
type FilterTab = "ALL" | "CREATE" | "UPDATE" | "UNCHANGED" | "SKIP" | "CONFLICT";

interface PreviewRow {
  line: number;
  action: ActionType;
  reason: string;
  email: string;
  name: string;
  course: string;
  role: string;
  detail: string;
}

interface SummaryCounts {
  all: number;
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
}

interface PreviewResponse {
  summary: SummaryCounts;
  rows: PreviewRow[];
  rejects: PreviewRow[];
  applied?: boolean;
  message?: string;
}

const API_BASE = import.meta.env.VITE_API_BASE_URL || "";

export function App() {
  const [file, setFile] = useState<File | null>(null);
  const [loading, setLoading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [banner, setBanner] = useState<string | null>(null);

  const [data, setData] = useState<PreviewResponse | null>(null);
  const [activeTab, setActiveTab] = useState<FilterTab>("ALL");
  const [searchQuery, setSearchQuery] = useState("");

  // Pagination state
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(50);

  // Reset pagination whenever dataset, filter tab, or search changes
  useEffect(() => {
    setPage(1);
  }, [data, activeTab, searchQuery]);

  const filteredRows = useMemo(() => {
    if (!data) return [];
    const q = searchQuery.trim().toLowerCase();

    return data.rows.filter((row) => {
      if (activeTab !== "ALL" && row.action.toUpperCase() !== activeTab) {
        return false;
      }
      if (!q) return true;

      return (
        row.email.toLowerCase().includes(q) ||
        row.name.toLowerCase().includes(q) ||
        row.course.toLowerCase().includes(q) ||
        row.reason.toLowerCase().includes(q) ||
        row.detail.toLowerCase().includes(q)
      );
    });
  }, [data, activeTab, searchQuery]);

  const totalFiltered = filteredRows.length;
  const totalPages = Math.max(1, Math.ceil(totalFiltered / pageSize));
  const safePage = Math.min(page, totalPages);
  const startIdx = (safePage - 1) * pageSize;
  const paginatedRows = useMemo(
    () => filteredRows.slice(startIdx, startIdx + pageSize),
    [filteredRows, startIdx, pageSize]
  );

  async function handlePreview(e: React.FormEvent) {
    e.preventDefault();
    if (!file) {
      setError("Please select a CSV file first.");
      return;
    }

    setLoading(true);
    setError(null);
    setBanner(null);

    try {
      const formData = new FormData();
      formData.append("file", file);

      const res = await fetch(`${API_BASE}/api/preview`, {
        method: "POST",
        body: formData,
      });

      const text = await res.text();
      let payload: any;
      try {
        payload = JSON.parse(text);
      } catch {
        throw new Error(text || `HTTP ${res.status}`);
      }

      if (!res.ok) {
        throw new Error(payload?.error || payload?.message || `HTTP ${res.status}`);
      }

      setData(payload);
      setActiveTab("ALL");
      setSearchQuery("");
    } catch (err: any) {
      setError(err?.message || "Failed to preview CSV.");
    } finally {
      setLoading(false);
    }
  }

  async function handleApplyImport() {
    if (!file) return;

    setApplying(true);
    setError(null);
    setBanner(null);

    try {
      const formData = new FormData();
      formData.append("file", file);

      const res = await fetch(`${API_BASE}/api/apply`, {
        method: "POST",
        body: formData,
      });

      const text = await res.text();
      let payload: any;
      try {
        payload = JSON.parse(text);
      } catch {
        throw new Error(text || `HTTP ${res.status}`);
      }

      if (!res.ok) {
        throw new Error(payload?.error || payload?.message || `HTTP ${res.status}`);
      }

      setData(payload);
      setBanner(
        payload?.message ||
          `Import applied: ${payload?.summary?.create ?? 0} created, ${payload?.summary?.update ?? 0} updated.`
      );
    } catch (err: any) {
      setError(err?.message || "Failed to apply import.");
    } finally {
      setApplying(false);
    }
  }

  function handleDownloadRejects() {
    if (!data || !data.rejects || data.rejects.length === 0) return;

    const escapeCsv = (val: string | number) => {
      const str = String(val ?? "");
      if (str.includes('"') || str.includes(",") || str.includes("\n")) {
        return `"${str.replace(/"/g, '""')}"`;
      }
      return str;
    };

    const header = ["line", "action", "reason", "email", "name", "course", "role", "detail"];
    const lines = [
      header.join(","),
      ...data.rejects.map((r) =>
        [r.line, r.action, r.reason, r.email, r.name, r.course, r.role, r.detail]
          .map(escapeCsv)
          .join(",")
      ),
    ];

    const blob = new Blob([lines.join("\n")], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = "rejects.csv";
    link.click();
    URL.revokeObjectURL(url);
  }

  const summary = data?.summary;

  const tabs: { key: FilterTab; label: string; count: number }[] = summary
    ? [
        { key: "ALL", label: "ALL", count: summary.all },
        { key: "CREATE", label: "CREATE", count: summary.create },
        { key: "UPDATE", label: "UPDATE", count: summary.update },
        { key: "UNCHANGED", label: "UNCHANGED", count: summary.unchanged },
        { key: "SKIP", label: "SKIP", count: summary.skip },
        { key: "CONFLICT", label: "CONFLICT", count: summary.conflict },
      ]
    : [];

  return (
    <div style={styles.container}>
      <h1 style={styles.title}>Enrolment Sync</h1>
      <p style={styles.subtitle}>
        Upload an SIS enrolment CSV to inspect the diff preview before applying changes to PostgreSQL.
      </p>

      <form onSubmit={handlePreview} style={styles.uploadForm}>
        <input
          type="file"
          accept=".csv,text/csv"
          onChange={(e) => {
            setFile(e.target.files?.[0] ?? null);
            setError(null);
            setBanner(null);
          }}
        />
        <button type="submit" disabled={!file || loading || applying} style={styles.secondaryBtn}>
          {loading ? "Processing..." : "Upload & Preview"}
        </button>
      </form>

      {error && <div style={styles.errorBox}>{error}</div>}
      {banner && <div style={styles.successBox}>{banner}</div>}

      {data && summary && (
        <>
          <div style={styles.toolbar}>
            <div style={styles.tabGroup}>
              {tabs.map((tab) => {
                const isActive = activeTab === tab.key;
                return (
                  <button
                    key={tab.key}
                    type="button"
                    onClick={() => setActiveTab(tab.key)}
                    style={{
                      ...styles.tabBtn,
                      ...(isActive ? styles.tabBtnActive : {}),
                    }}
                  >
                    {tab.label} ({tab.count})
                  </button>
                );
              })}
            </div>

            <input
              type="text"
              placeholder="Filter by email, course, reason..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              style={styles.searchInput}
            />
          </div>

          <div style={styles.actionRow}>
            <div style={styles.paginationInfo}>
              <span>
                Showing{" "}
                <strong>{totalFiltered === 0 ? 0 : startIdx + 1}</strong>
                {"–"}
                <strong>{Math.min(startIdx + pageSize, totalFiltered)}</strong> of{" "}
                <strong>{totalFiltered}</strong> preview rows
              </span>

              <div style={styles.paginationControls}>
                <button
                  type="button"
                  disabled={safePage <= 1}
                  onClick={() => setPage(1)}
                  style={styles.pageBtn}
                >
                  First
                </button>
                <button
                  type="button"
                  disabled={safePage <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  style={styles.pageBtn}
                >
                  Previous
                </button>
                <span style={styles.pageIndicator}>
                  Page <strong>{safePage}</strong> of <strong>{totalPages}</strong>
                </span>
                <button
                  type="button"
                  disabled={safePage >= totalPages}
                  onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                  style={styles.pageBtn}
                >
                  Next
                </button>
                <button
                  type="button"
                  disabled={safePage >= totalPages}
                  onClick={() => setPage(totalPages)}
                  style={styles.pageBtn}
                >
                  Last
                </button>
                <select
                  value={pageSize}
                  onChange={(e) => {
                    setPageSize(Number(e.target.value));
                    setPage(1);
                  }}
                  style={styles.pageSelect}
                >
                  <option value={25}>25 / page</option>
                  <option value={50}>50 / page</option>
                  <option value={100}>100 / page</option>
                  <option value={250}>250 / page</option>
                </select>
              </div>
            </div>

            <div style={styles.rightActions}>
              <button
                type="button"
                onClick={handleDownloadRejects}
                disabled={!data.rejects || data.rejects.length === 0}
                style={styles.secondaryBtn}
              >
                Download rejects.csv ({data.rejects?.length ?? 0})
              </button>
              <button
                type="button"
                onClick={handleApplyImport}
                disabled={applying || loading || (summary.create === 0 && summary.update === 0)}
                style={styles.primaryBtn}
              >
                {applying ? "Applying..." : "Apply Import"}
              </button>
            </div>
          </div>

          <div style={styles.tableWrapper}>
            <table style={styles.table}>
              <thead>
                <tr style={styles.theadRow}>
                  <th style={styles.th}>Line</th>
                  <th style={styles.th}>Action</th>
                  <th style={styles.th}>Reason</th>
                  <th style={styles.th}>Email</th>
                  <th style={styles.th}>Name</th>
                  <th style={styles.th}>Course</th>
                  <th style={styles.th}>Role</th>
                  <th style={styles.th}>Diff / Detail</th>
                </tr>
              </thead>
              <tbody>
                {paginatedRows.length === 0 ? (
                  <tr>
                    <td colSpan={8} style={styles.emptyCell}>
                      No preview rows match the current filter.
                    </td>
                  </tr>
                ) : (
                  paginatedRows.map((row) => (
                    <tr key={`${row.line}-${row.email}-${row.course}`} style={styles.tr}>
                      <td style={styles.td}>{row.line}</td>
                      <td style={{ ...styles.td, ...actionColor(row.action), fontWeight: 600 }}>
                        {row.action}
                      </td>
                      <td style={{ ...styles.td, fontFamily: "monospace" }}>{row.reason}</td>
                      <td style={styles.td}>{row.email}</td>
                      <td style={styles.td}>{row.name}</td>
                      <td style={styles.td}>{row.course}</td>
                      <td style={styles.td}>{row.role}</td>
                      <td style={styles.td}>{row.detail}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </>
      )}
    </div>
  );
}

function actionColor(action: ActionType): React.CSSProperties {
  switch (action) {
    case "create":
      return { color: "#15803d" };
    case "update":
      return { color: "#1d4ed8" };
    case "skip":
      return { color: "#b45309" };
    case "conflict":
      return { color: "#b91c1c" };
    default:
      return { color: "#4b5563" };
  }
}

const styles: Record<string, React.CSSProperties> = {
  container: {
    maxWidth: "1280px",
    margin: "32px auto",
    padding: "0 24px",
    fontFamily: "system-ui, -apple-system, Segoe UI, Roboto, sans-serif",
    color: "#111827",
  },
  title: {
    fontSize: "2rem",
    fontWeight: 700,
    marginBottom: "6px",
  },
  subtitle: {
    color: "#4b5563",
    marginTop: 0,
    marginBottom: "20px",
  },
  uploadForm: {
    display: "flex",
    alignItems: "center",
    gap: "12px",
    marginBottom: "20px",
  },
  toolbar: {
    display: "flex",
    flexWrap: "wrap",
    alignItems: "center",
    justifyContent: "space-between",
    gap: "12px",
    marginBottom: "14px",
  },
  tabGroup: {
    display: "flex",
    flexWrap: "wrap",
    gap: "8px",
  },
  tabBtn: {
    padding: "6px 14px",
    borderRadius: "8px",
    border: "1px solid #d1d5db",
    background: "#ffffff",
    cursor: "pointer",
    fontSize: "0.875rem",
    fontWeight: 500,
  },
  tabBtnActive: {
    border: "2px solid #111827",
    fontWeight: 700,
  },
  searchInput: {
    padding: "7px 12px",
    borderRadius: "8px",
    border: "1px solid #d1d5db",
    minWidth: "250px",
    fontSize: "0.875rem",
  },
  actionRow: {
    display: "flex",
    flexWrap: "wrap",
    alignItems: "center",
    justifyContent: "space-between",
    gap: "12px",
    marginBottom: "14px",
  },
  paginationInfo: {
    display: "flex",
    flexWrap: "wrap",
    alignItems: "center",
    gap: "14px",
    fontSize: "0.875rem",
    color: "#374151",
  },
  paginationControls: {
    display: "flex",
    alignItems: "center",
    gap: "6px",
  },
  pageBtn: {
    padding: "5px 10px",
    borderRadius: "6px",
    border: "1px solid #d1d5db",
    background: "#ffffff",
    cursor: "pointer",
    fontSize: "0.8125rem",
  },
  pageIndicator: {
    padding: "0 6px",
  },
  pageSelect: {
    padding: "5px 8px",
    borderRadius: "6px",
    border: "1px solid #d1d5db",
    background: "#ffffff",
    fontSize: "0.8125rem",
  },
  rightActions: {
    display: "flex",
    alignItems: "center",
    gap: "10px",
  },
  secondaryBtn: {
    padding: "7px 14px",
    borderRadius: "8px",
    border: "1px solid #d1d5db",
    background: "#f9fafb",
    cursor: "pointer",
    fontWeight: 500,
  },
  primaryBtn: {
    padding: "8px 16px",
    borderRadius: "8px",
    border: "none",
    background: "#111827",
    color: "#ffffff",
    cursor: "pointer",
    fontWeight: 600,
  },
  errorBox: {
    padding: "10px 14px",
    borderRadius: "8px",
    background: "#fef2f2",
    border: "1px solid #fecaca",
    color: "#991b1b",
    marginBottom: "16px",
    whiteSpace: "pre-wrap",
  },
  successBox: {
    padding: "10px 14px",
    borderRadius: "8px",
    background: "#f0fdf4",
    border: "1px solid #bbf7d0",
    color: "#166534",
    marginBottom: "16px",
  },
  tableWrapper: {
    overflowX: "auto",
    border: "1px solid #e5e7eb",
    borderRadius: "8px",
  },
  table: {
    width: "100%",
    borderCollapse: "collapse",
    fontSize: "0.875rem",
  },
  theadRow: {
    background: "#f3f4f6",
    textAlign: "left",
  },
  th: {
    padding: "10px 12px",
    borderBottom: "1px solid #e5e7eb",
    fontWeight: 600,
  },
  tr: {
    borderBottom: "1px solid #f3f4f6",
  },
  td: {
    padding: "9px 12px",
    verticalAlign: "top",
  },
  emptyCell: {
    padding: "20px",
    textAlign: "center",
    color: "#6b7280",
  },
};

export default App;