# Feed Relay

**Create RSS feeds from Flarum forums — even when the source forum has no RSS extension.**

Feed Relay reads a public Flarum API or an existing RSS/Atom feed. Each source can expose an RSS subscription URL on your forum, create native discussions, or do both. Everything is configured in the admin panel; no Python script or separate static-file server is required.

**Package:** `el-choco/feed-relay` · **Version:** `0.1.0-beta.3` · **License:** MIT

[Deutsche Anleitung](#deutsch)

## Sources and outputs

| Source | RSS output | Native discussions |
| --- | --- | --- |
| Public Flarum forum without RSS | Yes, from its public API | Optional |
| Existing RSS 2.0 or Atom feed | Yes | Optional |

- Up to 20 sources, each with its own refresh interval.
- An RSS address such as `https://your-forum.example/feed-relay/feeds/1.xml` for each source you explicitly make public.
- RSS-only mode requires **no publishing author or target tags**.
- Optional native discussion creation with a separate author and target tags per source.
- Member search, category selection, preview, manual refresh and status information.
- Per-source duplicate history, safe first-import options and retry after publication errors.
- Cached feed snapshots, stable item IDs, XML escaping and HTTP ETags.
- English/German interface and responsive admin layout.

## Requirements

Flarum `^2.0.2`, PHP `^8.3` with cURL, DOM and mbstring, enabled Flarum Tags/Markdown `^2.0`, and the usual Flarum scheduler for automatic refresh. Compiled JavaScript is included; Node.js is only required to rebuild the admin interface.

## Installation and updates

Once the package is published on Packagist:

```bash
composer require el-choco/feed-relay:"^0.1@beta"
php flarum migrate
php flarum cache:clear
```

Enable Feed Relay in the admin panel. Until publication, extract the ZIP into a permanent source directory and configure a Composer path repository. Run from your forum directory as its filesystem user, adjusting the path:

```bash
composer config repositories.el-choco-feed-relay '{"type":"path","url":"/path/to/feed-relay-0.1.0-beta.3","options":{"symlink":false,"versions":{"el-choco/feed-relay":"0.1.0-beta.3"}}}'
composer require el-choco/feed-relay:"0.1.0-beta.3" --no-scripts
php flarum migrate
php flarum cache:clear
```

Keep the extracted source directory while Composer points to it. Back up your forum before installation and updates. Beta 2 includes an upgrade migration: existing Beta 1 sources keep their RSS-import behavior and are **not automatically exposed as public feeds**.

## Example: turn FlarumDE into an RSS feed

1. Add a source and select **Flarum forum (public API)**.
2. Enter a name, such as `FlarumDE`, and the forum homepage: `https://www.flarumde.com`.
3. Enable **Provide a public RSS feed**. Leave **Automatically create discussions** off.
4. Preview the source, enable it and save.
5. Enable automatic refresh globally, then click **Generate / update RSS** for the source.
6. Copy the RSS address displayed on its card into your RSS reader or another import tool.

Use the displayed address: its numeric ID depends on the source record. No RSS extension is needed at FlarumDE. Its guest-accessible API supplies up to 50 recent topics with title, link, creation date and author. The API request does not authenticate or access private topics. A plain-text excerpt is taken from the publicly available first post, up to the configured excerpt length; complete posts are not republished. Subdirectory forum installations are supported. Enter the forum homepage, not `/api/discussions`.

Preview never publishes or updates saved snapshots. RSS URLs serve the last successfully fetched snapshot; requesting a feed does not trigger a remote download. Before the first successful fetch the URL returns HTTP 503; disabled or removed exports return HTTP 404. Identical refreshes keep the RSS snapshot stable. A failed refresh preserves the last working feed.

## Optional discussion publishing

Enable **Automatically create discussions**, select a confirmed, non-suspended author and target categories, then save. Parent tags are added automatically. The forum's normal posting permissions, tag-count rules, moderation and flood controls still apply.

When publishing is first enabled, choose whether to skip the entries currently present or publish only the newest batch. This option affects **discussion creation only**, not the RSS output. A prior RSS-only refresh does not mark entries as imported or initialize the publication baseline. Later unseen entries become normal discussions with a source name, original link and optional plain-text excerpt. API sources also supply a plain-text excerpt from the public first post. If it is unavailable or hidden, the entry stays link-only.

Each entry creates one discussion, not a daily digest. Creation time is the import time. Already imported discussions are not overwritten or re-created when deleted. Pending entries remain available after publication errors and use the author/tags configured when they are published. Editing those settings does not change existing discussions. Keep API sources pointing at your own forum in RSS-only mode to avoid import loops; direct self-import from the configured forum address is rejected.

To prevent source excerpts from triggering mentions or BBCode, `@` and square brackets are displayed as full-width equivalents. External HTML, scripts and images are not embedded.

The excerpt setting is a maximum, not a target length: a 105-character post stays 105 characters even when set to 800. The limit applies to previews, RSS descriptions and newly published discussions. Beta 3 also fills missing excerpts in still-pending API imports when the entry is returned again. Already published discussions are not automatically edited.

## Scheduling

Use your existing Flarum scheduler; do not install a duplicate job. Otherwise add the usual command to the forum user's crontab, adjusting paths and log permissions:

```cron
* * * * * cd /path/to/flarum && /usr/bin/php flarum schedule:run >> /path/to/scheduler.log 2>&1
```

One due source is processed per minute. Intervals range from 15 minutes to 7 days. Discussion publishing is capped at 1–5 entries per run; successful runs with pending entries become due again after one minute. RSS-only sources use their configured interval. The admin page shows the last scheduler/console run.

Manual commands:

```bash
php flarum feed-relay:run
php flarum feed-relay:run --source=1
```

Both obey global/source enable switches. The second refreshes a specific source immediately. Manual admin refresh works without a running scheduler.

## Privacy, limits and history

The **public RSS switch** is separate from automatic fetching and discussion creation. Turning off automatic refresh or pausing a source leaves its last RSS output available. Turn off public RSS output to withdraw its subscription URL; caches may retain it for up to five minutes. Removing a source also removes its RSS snapshot and duplicate history, but leaves previously published discussions in place.

Only public HTTP(S) destinations on standard ports are supported, without login tokens or cookies. Downloads are capped at 2 MiB and three redirects, RSS/Atom input at 500 entries, API requests at 50 topics and RSS output at 50 entries. The API server may return fewer. Private/reserved destinations, TLS downgrades and DTD/entity declarations are rejected. Connections are pinned to a checked public address. TLS verification stays enabled, so PHP needs an up-to-date CA trust store.

This is a recent-entry feed, not an archive import. Entries disappearing between refreshes may be missed. Different sources have separate duplicate histories, and broken feeds with changing entry IDs can produce duplicates. Deleting and re-adding a source can import old articles again. Use reasonable intervals and source attribution.

Pending publications are limited to 2,000 per source. A full backlog can still drain while ingestion waits. Published/skipped duplicate records do not retain article excerpts. Each source separately keeps a bounded snapshot of its latest 50 public entries for RSS generation; disabling export does not immediately delete that snapshot.

The source address and type become fixed after the first successful fetch. Use a new source for a different forum/feed address. Source names and output settings can be changed while the source is idle.

## Development

```bash
cd js
npm install
npm run build
```

Isolated backend checks, using a Flarum 2 vendor directory and pdo_sqlite:

```bash
php tests/run.php /path/to/flarum/vendor/autoload.php
```

Checks cover upgrading Beta 1, parser behavior, API sources, RSS rendering and routing, RSS-only operation, publication modes, duplication, backlog/retry/rollback and admin authorization. Target-forum testing remains necessary for its specific extension combination.

---

## Deutsch

**Feed Relay erstellt aus einem Flarum-Forum einen RSS-Feed, auch wenn dort keine RSS-Erweiterung installiert ist.** Zusätzlich lassen sich Quellen als echte Diskussionen übernehmen.

Du wählst pro Quelle unabhängig:

- **Nur RSS:** Die Quelle erhält eine abonnierbare RSS-Adresse auf deinem Forum.
- **Nur Diskussionen:** Neue Einträge werden unter einem ausgewählten Benutzer in ausgewählten Kategorien veröffentlicht.
- **Beides:** RSS bereitstellen und zusätzlich Diskussionen erstellen.

Es ist kein Python-Skript und kein zusätzlicher Webserver-Ordner nötig. Die RSS-Ausgabe gehört direkt zur Extension.

### FlarumDE als RSS-Quelle einrichten

1. „Quelle hinzufügen“ wählen, Quellenart **Flarum-Forum (öffentliche API)**.
2. Name `FlarumDE`, Adresse **https://www.flarumde.com** eintragen.
3. **Öffentlichen RSS-Feed bereitstellen** eingeschaltet lassen.
4. **Automatisch Diskussionen erstellen** ausgeschaltet lassen. Autor und Kategorien sind in diesem Modus nicht erforderlich.
5. Vorschau prüfen, Quelle aktivieren und speichern.
6. Die Automatik oben aktivieren und bei der Quelle **RSS erzeugen / aktualisieren** anklicken.
7. Die angezeigte **RSS-Adresse** kopieren und im Reader oder einer anderen RSS-Erweiterung verwenden.

Beispiel einer solchen Adresse:

```text
https://dein-forum.de/feed-relay/feeds/1.xml
```

Die tatsächliche Nummer steht im Adminbereich. Verwende die dort angezeigte Adresse. Aus der API werden bis zu 50 aktuelle öffentliche Themen mit Titel, Original-Link, Datum und Autor übernommen. Der öffentliche Startbeitrag liefert den Klartextauszug, begrenzt auf die eingestellte Zeichenanzahl. Ist der Startbeitrag nicht verfügbar, bleibt der Eintrag ohne Auszug. Gastzugriff auf die API des fremden Forums muss möglich sein; dort wird nichts installiert.

### Zusätzlich Diskussionen erstellen

Den entsprechenden Schalter einschalten, Veröffentlichungsautor über die Mitgliedersuche wählen und Zielkategorien anklicken. Vorschläge erscheinen ab drei Zeichen. Der Benutzer braucht eine bestätigte E-Mail-Adresse und die normalen Rechte für die gewählten Kategorien. Übergeordnete Kategorien werden ergänzt; die zulässige Tag-Anzahl, Freigaben und Beitragslimits gelten weiterhin.

Die Einstellung zum ersten Import betrifft nur Diskussionen: Vorhandene Einträge überspringen oder nur die neuesten bis zum Durchlauf-Limit übernehmen. Die RSS-Ausgabe zeigt unabhängig davon die aktuellen Einträge. Wenn du zuerst nur RSS benutzt und später Diskussionen einschaltest, greift die Einstellung zum ersten Import erst dann.

Je Eintrag entsteht eine Diskussion, kein Tages-Sammelbeitrag. Erstellungsdatum ist der Importzeitpunkt. Bereits importierte Diskussionen werden nicht überschrieben; gelöschte Diskussionen werden bei bestehendem Importverlauf nicht erneut erzeugt. Nach Fehlern bleiben wartende Einträge für einen erneuten Versuch erhalten. Für das eigene Forum bitte nur RSS erzeugen, damit keine Importschleife entsteht.

Die Auszugslänge ist eine Obergrenze: Ein kürzerer Startbeitrag wird nicht auf 800 Zeichen aufgefüllt. Der Wert gilt für Vorschau, RSS-Ausgabe und neue Veröffentlichungen. Noch wartende API-Importe mit leerem Auszug werden beim erneuten Abruf ergänzt, sofern der Eintrag weiterhin von der Quelle geliefert wird. Bereits veröffentlichte Diskussionen werden nicht automatisch verändert.

### Automatik und RSS-Ausgabe

Der Flarum-Aufgabenplaner muss jede Minute laufen. Einen vorhandenen Scheduler weiterverwenden, keinen zweiten anlegen. Pro Minute wird eine fällige Quelle verarbeitet. RSS-only verwendet das eingestellte Intervall. Wartende Veröffentlichungen werden nach erfolgreichen Durchläufen möglichst minütlich weiter abgearbeitet.

Die RSS-Adresse liefert eine gespeicherte Ausgabe. Erst ein erfolgreicher Abruf erzeugt sie. Bei Fehlern bleibt der letzte gültige Stand erhalten. RSS-Aufrufe selbst lösen keine Anfragen beim fremden Forum aus. Beim Pausieren der Automatik bleibt die letzte RSS-Ausgabe erreichbar. Zum Zurückziehen der Adresse **öffentlichen RSS-Feed ausschalten**; Caches können ihn noch bis zu fünf Minuten behalten.

### Installation und Grenzen

Flarum ab 2.0.2, PHP ab 8.3 mit cURL/DOM/mbstring sowie aktive Tags-/Markdown-Erweiterungen 2.x werden benötigt. Der fertige Browser-Build ist enthalten. Die persönliche Docker-Anleitung mit `/tmp` liegt neben dem ZIP. Beta 2 aktualisiert vorhandene Beta-1-Installationen per Migration; bestehende Importquellen werden dabei nicht automatisch öffentlich freigegeben.

Bis zu 20 Quellen, 15 Minuten bis 7 Tage Intervall, 1–5 Veröffentlichungen je Durchlauf und 0–3.000 Auszugszeichen. RSS/Atom-Eingaben dürfen bis zu 500 Einträge und 2 MiB enthalten. Die Ausgabe enthält höchstens 50 Einträge. Die Flarum-API wird ohne Zugangsdaten als Gast abgefragt. Lokale/private Ziele und Feeds mit DTDs werden abgewiesen, die TLS-Prüfung bleibt aktiv.

Es werden aktuelle Einträge erfasst, kein vollständiges Archiv. Zwischen Abrufen verschwundene Einträge können fehlen. Unterschiedliche Quellen haben getrennte Duplikatverläufe. Wechselnde IDs in fehlerhaften Feeds können erneute Importe verursachen.

Nach dem ersten erfolgreichen Abruf bleiben Quellenart und Adresse fest. Für eine andere Adresse eine neue Quelle hinzufügen. Entfernen einer Quelle löscht ihren RSS-Stand und Importverlauf, lässt vorhandene Diskussionen aber bestehen. Erneutes Hinzufügen kann deshalb ältere Artikel erneut importieren. Vor Installation und Updates eine Forumsicherung anlegen.
