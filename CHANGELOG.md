# Changelog

## 0.1.0-beta.3 — 2026-12-06

### English

- Request public first posts from Flarum APIs and build plain-text excerpts for RSS, previews and discussion imports.
- Apply the configured excerpt limit consistently, including Unicode and link-only mode at zero.
- Fill missing excerpts in still-pending API imports when the source returns the entry again.
- Exclude hidden/unapproved posts, replies and posts belonging to another discussion from excerpt extraction.
- Keep already published discussions untouched; no new database migration from Beta 2.

### Deutsch

- Öffentliche Startbeiträge über die Flarum-API abrufen und Klartextauszüge für RSS, Vorschau und Diskussionsimporte erzeugen.
- Eingestellte Auszugslänge durchgehend berücksichtigen, einschließlich Unicode und Link-only bei Wert 0.
- Fehlende Auszüge noch wartender API-Importe ergänzen, wenn die Quelle den Eintrag erneut liefert.
- Versteckte/nicht freigegebene Beiträge, Antworten und Beiträge anderer Diskussionen nicht als Startauszug verwenden.
- Bereits veröffentlichte Diskussionen unverändert lassen; keine neue Datenbankmigration gegenüber Beta 2.

## 0.1.0-beta.2 — 2026-12-06

### English

- Read public Flarum APIs directly, including forums without an RSS extension.
- Expose an RSS 2.0 subscription URL per explicitly enabled source; no external script or static-file hosting needed.
- Separate RSS output from native discussion publishing. RSS-only sources need no author or tags.
- Keep bounded snapshots, stable RSS item IDs and ETags; failed refreshes preserve the last working feed.
- Keep RSS-only refreshes independent from the first-publication baseline.
- Upgrade Beta 1 sources without automatically making them public; add admin controls and RSS addresses.

### Deutsch

- Öffentliche Flarum-APIs direkt lesen, auch ohne RSS-Erweiterung im Quellforum.
- Pro freigegebener Quelle eine abonnierbare RSS-2.0-Adresse bereitstellen; kein externes Skript oder Webserver-Ordner nötig.
- RSS-Ausgabe und Diskussionserstellung getrennt schalten. RSS-only benötigt weder Autor noch Kategorien.
- Begrenzte Momentaufnahmen, stabile Eintrags-IDs und ETags; bei Fehlern bleibt der letzte gültige Feed erhalten.
- RSS-only-Abrufe vom ersten Veröffentlichungsimport trennen.
- Bestehende Beta-1-Quellen per Migration übernehmen, ohne sie automatisch öffentlich freizugeben; Admin-Steuerung und RSS-Adressen ergänzen.

## 0.1.0-beta.1 — 2026-12-06

### English

- Import public RSS 2.0 and Atom feeds as native Flarum 2 discussions.
- Configure author, tags, interval, excerpt length and publishing limit for each source.
- Search existing members from the admin interface and select target tags with automatic parent inclusion.
- Preview feeds, fetch manually, pause imports and inspect recent publications.
- Choose whether the first fetch skips existing entries or imports only the newest batch.
- Keep per-source deduplication history and retry pending entries after publication errors.
- Use normal Flarum API publishing with the chosen author's permissions.
- Provide English and German translations and compiled admin assets.

### Deutsch

- Öffentliche RSS-2.0- und Atom-Feeds als echte Flarum-2-Diskussionen importieren.
- Autor, Kategorien, Intervall, Auszugslänge und Veröffentlichungslimit je Quelle einstellen.
- Vorhandene Mitglieder im Adminbereich suchen und Kategorien mit automatischer Ergänzung ihrer Eltern wählen.
- Vorschau, manueller Abruf, Pausieren und Übersicht der zuletzt erstellten Diskussionen.
- Beim ersten Abruf vorhandene Einträge überspringen oder nur die neuesten übernehmen.
- Duplikatverlauf je Quelle speichern und wartende Einträge nach Veröffentlichungsfehlern erneut versuchen.
- Normale Flarum-API mit den Rechten des gewählten Autors verwenden.
- Deutsche und englische Übersetzungen sowie fertiger Admin-Build enthalten.
