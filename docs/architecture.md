# WWC Architektur

## Komponenten

- **Portal (Next.js)** spricht nur mit der API (Sanctum Bearer Token).
- **API (Laravel)** speichert Tenants, Sites, Events, Jobs, Vulns, Rechnungen.
- **WP-Agent** empfängt HMAC-signierte Commands und pusht Heartbeats/Events.

## Sicherheit

Jede Agent↔API-Nachricht:

```
X-WWC-Timestamp
X-WWC-Nonce
X-WWC-Key-Id
X-WWC-Signature = HMAC-SHA256(method\npath\ntimestamp\nnonce\nbody, secret)
```

Replay-Schutz: ±120s + Nonce in Redis. Secret-Rotation mit Previous-Key.

## Commands (Allowlist)

`ping`, `inventory`, `update_plugin`, `update_theme`, `update_core`, `run_scan`, `self_update`

## Klon → Live

Der Umzug ist ein vollständiger Tausch, kein seitenweises Zusammenführen. Der Server hält Zustand und Prüfprotokoll, bewegt aber keine Daten: der Live-Agent zieht nur die Differenz. Der Tabellentausch startet ausschließlich im wp-admin der Live-Site, wenn ein Administrator die Live-Domain eintippt. MCP kann diesen Schritt nicht auslösen. Alte Tabellen bleiben 14 Tage unter `wwcold_`, alte Ordner unter `wp-content/.wwc-old/`. Mindestversion des Agenten: 0.7.0.
