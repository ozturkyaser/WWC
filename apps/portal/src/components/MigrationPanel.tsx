"use client";

import { useState } from "react";
import { api } from "@/lib/api";

export type MigrationView = {
  status?: string;
  outcome?: string | null;
  approval?: string;
  approval_url?: string | null;
  host?: string;
  error?: string | null;
  message?: string;
  findings?: string[];
  report_path?: string;
  rollback_days_left?: number | null;
  source_url?: string | null;
  target_url?: string;
  preserve?: string[];
  settings?: { rollback_days?: number; maintenance_minutes?: number };
  backup?: { verified?: boolean; bytes?: number; created_at?: string | null; location?: string | null };
  counts?: { pull_count?: number; pull_bytes?: number; local_count?: number; local_bytes?: number };
  report?: {
    blockers?: string[];
    warnings?: string[];
    manual?: string[];
    plan?: { method?: string; chunk_bytes?: number; swap?: string; eta_seconds?: number | null };
    diff?: { pull_count?: number; pull_bytes?: number; local_count?: number; excluded_count?: number };
    preserve?: string[];
  };
};

const LABELS: Record<string, string> = {
  none: "Kein Umzug",
  pairing: "Code ausstehend",
  paired: "Gekoppelt",
  preflight_ok: "Vorprüfung in Ordnung",
  frozen: "Wartungsmodus",
  backed_up: "Sicherung geprüft",
  staged: "Vorbereitung liegt bereit",
  verified: "Geprüft, wartet auf Freigabe",
  switched: "Getauscht",
  tested: "Tests bestanden",
  completed: "Abgeschlossen",
  failed: "Beendet",
};

function formatBytes(bytes?: number) {
  if (!bytes) return "0 B";
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function MigrationPanel({
  siteId,
  migration,
  onRefresh,
}: {
  siteId: string;
  migration: MigrationView | null | undefined;
  onRefresh: () => Promise<void>;
}) {
  const [busy, setBusy] = useState(false);
  const [code, setCode] = useState("");
  const [error, setError] = useState("");
  const [preserve, setPreserve] = useState((migration?.preserve || []).join("\n"));
  const [days, setDays] = useState(String(migration?.settings?.rollback_days ?? 14));
  const [minutes, setMinutes] = useState(String(migration?.settings?.maintenance_minutes ?? 60));
  const view = migration || { status: "none" };
  const status = view.status || "none";

  async function run(path: string, options?: RequestInit) {
    setBusy(true);
    setError("");
    try {
      const result = await api<MigrationView & { code?: string }>(`/sites/${siteId}/migration${path}`, options);
      if (result?.code) setCode(result.code);
      await onRefresh();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Der Schritt ist fehlgeschlagen.");
    } finally {
      setBusy(false);
    }
  }

  const report = view.report;
  const diff = report?.diff || view.counts;

  return (
    <div className="surface surface-pad">
      <h3 style={{ marginTop: 0 }}>Klon auf die Live-Site übernehmen</h3>
      <p className="muted">
        Die Live-Site zieht nur geänderte Dateien. Konten, Adresse und Zugänge bleiben.
        Der eigentliche Wechsel passiert ausschließlich im wp-admin der Live-Site, nachdem die Domain eingetippt wurde.
      </p>
      <p>
        Zustand: <strong>{LABELS[status] || status}</strong>
        {view.outcome ? ` (${view.outcome})` : ""}
      </p>
      {view.message && <p>{view.message}</p>}
      {view.error && <p className="error">{view.error}</p>}
      {error && <p className="error">{error}</p>}
      {code && (
        <p>
          Einmalcode: <code>{code}</code>. Im wp-admin unter Einstellungen → WWC Umzug eintragen. Er gilt 10 Minuten und erscheint nur dieses eine Mal.
        </p>
      )}
      {view.backup?.verified && (
        <p>
          Sicherung geprüft{view.backup.created_at ? `, ${new Date(view.backup.created_at).toLocaleString("de-DE")}` : ""}, {formatBytes(view.backup.bytes)}
          {view.backup.location === "outside" ? ", außerhalb des Webroots" : view.backup.location === "protected_random" ? ", in einem gesperrten Ordner" : ""}.
        </p>
      )}
      {diff && (
        <p>
          Übertragung: {diff.pull_count ?? 0} geänderte Dateien ({formatBytes(diff.pull_bytes)}), {diff.local_count ?? 0} lokale Kopien.
          {report?.plan?.method ? ` Weg: ${report.plan.method}.` : ""}
          {report?.plan?.swap ? ` Tausch: ${report.plan.swap}.` : ""}
        </p>
      )}
      {report?.blockers && report.blockers.length > 0 && (
        <>
          <h4>Sperre</h4>
          <ul>{report.blockers.map((line) => <li key={line}>{line}</li>)}</ul>
        </>
      )}
      {report?.warnings && report.warnings.length > 0 && (
        <>
          <h4>Warnungen</h4>
          <ul>{report.warnings.map((line) => <li key={line}>{line}</li>)}</ul>
        </>
      )}
      {report?.manual && report.manual.length > 0 && (
        <>
          <h4>Von Hand</h4>
          <ul>{report.manual.map((line) => <li key={line}>{line}</li>)}</ul>
        </>
      )}
      {view.source_url && <p>Quelle: <code>{view.source_url}</code></p>}
      {view.approval_url && <p>Freigabe: <a href={view.approval_url}>{view.approval_url}</a></p>}
      {view.rollback_days_left != null && status === "completed" && (
        <p>Rücknahme noch {view.rollback_days_left} Tage möglich.</p>
      )}

      <div style={{ display: "flex", flexWrap: "wrap", gap: 8, margin: "16px 0" }}>
        <button className="btn" type="button" disabled={busy} onClick={() => run("/pair", { method: "POST" })}>Koppeln</button>
        <button className="btn secondary" type="button" disabled={busy} onClick={() => run("/preflight", { method: "POST" })}>Vorprüfung</button>
        <button className="btn secondary" type="button" disabled={busy} onClick={() => run("/acknowledge", { method: "POST" })}>Warnungen bestätigen</button>
        <button className="btn secondary" type="button" disabled={busy} onClick={() => run("/prepare", { method: "POST" })}>Sichern und vorbereiten</button>
        <button className="btn" type="button" disabled={busy} onClick={() => run("/request-switch", { method: "POST" })}>Freigabe anfordern</button>
        <button className="btn secondary" type="button" disabled={busy} onClick={() => run("/abort", { method: "POST" })}>Abbrechen</button>
        <button className="btn secondary" type="button" disabled={busy} onClick={() => run("/rollback", { method: "POST" })}>Rücknahme anfordern</button>
      </div>
      <p className="muted">Die Schaltfläche „Freigabe anfordern“ wechselt die Live-Inhalte nicht. Sie öffnet nur den Dialog auf der Live-Site.</p>

      <div className="field">
        <label htmlFor="preserve-keys">Schlüssel, die von der Live-Site bleiben</label>
        <textarea id="preserve-keys" rows={6} value={preserve} onChange={(e) => setPreserve(e.target.value)} />
      </div>
      <button
        className="btn secondary"
        type="button"
        disabled={busy}
        onClick={() => run("/preserve", { method: "PUT", body: JSON.stringify({ keys: preserve.split("\n").map((line) => line.trim()).filter(Boolean) }) })}
      >
        Liste speichern
      </button>

      <div style={{ display: "flex", gap: 12, marginTop: 16 }}>
        <div className="field">
          <label htmlFor="rollback-days">Rücknahme in Tagen</label>
          <input id="rollback-days" value={days} onChange={(e) => setDays(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="maintenance-minutes">Wartung höchstens (Minuten)</label>
          <input id="maintenance-minutes" value={minutes} onChange={(e) => setMinutes(e.target.value)} />
        </div>
      </div>
      <button
        className="btn secondary"
        type="button"
        disabled={busy}
        onClick={() => run("/settings", {
          method: "PUT",
          body: JSON.stringify({ rollback_days: Number(days), maintenance_minutes: Number(minutes) }),
        })}
      >
        Fristen speichern
      </button>
    </div>
  );
}
