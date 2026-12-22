# Changelog

## Version 2.3.0

- **Gespeicherte Access-Tokens**: Tokens zentral unter einem Namen speichern und bei privaten Repositories auswählen oder weiterhin individuell eingeben. Wird ein Token ersetzt, gilt er sofort für alle Projekte, die ihn verwenden.

## Version 2.2.1

- Icons in Buttons sitzen wieder mittig.
- Karte „Installer aktualisieren“ steht jetzt unter den gespeicherten Projekten.

## Version 2.2.0

### Neu
- **Selbstaktualisierung**: Der Installer prüft und installiert Updates aus seinem eigenen Repository (Quelle editierbar).
- **Themes**: Installation und Synchronisierung von Themes.
- **Editierbare Pfade**: Unterordner im Repository und Zielordner pro Projekt; ohne Angabe gilt das bisherige Verhalten.

### Geändert
- Code in Klassen aufgeteilt (`includes/`); Formular und Projekt-Sync nutzen dieselbe Deploy-Logik.
- Neuinstallationen werden erst geklont und geprüft und dann getauscht: Bei Fehlern bleibt die laufende Version erhalten.
- Projekt-Sync installiert fehlende Plugins und ersetzt Ordner ohne passendes `.git` (mit Backup), statt abzubrechen.

### Fehlerbehebungen / Sicherheit
- Access-Token wird nicht mehr an den Browser ausgeliefert und beim Aktualisieren nicht mehr in `.git/config` geschrieben.
- Nonce-Prüfung für das Installationsformular, Rechteprüfung für alle AJAX-Aktionen.
- Bearbeiten privater Projekte verlor die gespeicherte Version, weil die Tags ohne Token abgefragt wurden.
- Versionsabfrage schlug bei Repository-Namen fehl, die auf „g“, „i“ oder „t“ enden.

## Version 2.1.3

### Fehlerbehebungen

#### "fatal: not a git repository" beim Aktualisieren/Synchronisieren
- **Ursache**: Das Plugin-Verzeichnis existierte, enthielt aber kein `.git`
  (z. B. per ZIP-Upload oder WordPress-Updater installiert). Schon der erste
  Befehl `git remote set-url` schlug fehl.
- **Fix**: `agpi_ensure_git_repository()` initialisiert das Verzeichnis bei
  fehlendem `.git` (`git init` + `git remote add origin`). Der folgende
  `fetch` + `checkout -f` / `reset --hard` überschreibt die vorhandenen Dateien
  mit dem Stand aus dem Repository. Gilt für Formular-Update und Projekt-Sync.

## Version 2.1.1

### Fehlerbehebungen

#### Git-Fehlermeldungen waren leer
- **Ursache**: In den Git-Befehlsketten hing die Umleitung `2>&1` nur am letzten
  Befehl (`… && git clean -fd 2>&1`). Git schreibt seine Fehler aber nach stderr,
  und bei einer `&&`-Kette gilt eine Umleitung immer nur für den Befehl, an dem
  sie steht. Scheiterte also `git fetch`, `git checkout` oder `git reset`, wurde
  die Fehlermeldung nirgends eingefangen — das Backend zeigte nur
  `Failed to update the plugin. Error: ` ohne jeden Hinweis auf die Ursache.
- **Fix**: Alle Git-Aufrufe laufen jetzt über `agpi_run_command()`, das die
  komplette Kette in eine Subshell klammert (`( … ) 2>&1`) und damit stdout und
  stderr jedes Einzelbefehls einfängt. Betrifft Update, Klonen und Checkout —
  beim Klonen und beim Checkout nach dem Klonen fehlte die Umleitung bisher ganz.
- **Fehlermeldungen** enthalten jetzt zusätzlich den Exit-Code und einen
  ausdrücklichen Hinweis, wenn ein Befehl gar keine Ausgabe geliefert hat.

### Sicherheit

- **Access-Token in Fehlerausgaben**: Während einer Operation enthält die
  Remote-URL den Token, und Git gibt ihn in Fehlermeldungen mit aus
  (`fatal: unable to access 'https://TOKEN@github.com/…'`). Da diese Ausgaben
  jetzt tatsächlich im Backend und im Error-Log landen, werden Zugangsdaten
  vorher durch `agpi_redact_credentials()` entfernt — sowohl der konkret
  bekannte Token als auch generisch jede `user:pass@host`-Form.

### Wartbarkeit

- **Sync-Funktion entschlackt**: Die fünf nahezu identischen Schritt-Blöcke in
  `sync_github_project()` (jeweils exec + Debug-Zeile + Error-Log + Abbruch)
  laufen jetzt über einen gemeinsamen `$run_step`-Aufruf. Gleiches Verhalten,
  rund 120 Zeilen weniger Duplikat — und die Token-Bereinigung kann nicht mehr
  an einer einzelnen Stelle vergessen werden.

## Version 2.1 - 2024

### Neue Features

#### Multi-Projekt-Unterstützung
- **Projekt-Verwaltung**: Speichern und Verwalten mehrerer GitHub-Projekte an einem Ort
- **Karten-basierte UI**: Moderne, übersichtliche Darstellung aller gespeicherten Projekte als Karten
- **Ein-Klick-Synchronisation**: Schnelle Aktualisierung einzelner Projekte mit dem "Synchronisieren"-Button
- **Projekt-Bearbeitung**: Neuer Edit-Modal zum Bearbeiten gespeicherter Projekt-Konfigurationen
- **Zeitstempel**: Anzeige der letzten Synchronisationszeit für jedes Projekt

#### Design & Benutzeroberfläche
- **Material Design 3**: Komplette Überarbeitung mit modernem Material Design 3
- **Dark Design**: Elegantes dunkles Design mit konsistenten Violett-Farbverläufen
- **Sanfte Animationen**: Flüssige Übergänge und Hover-Effekte für bessere UX
- **Responsive Layout**: Verbesserte Darstellung auf verschiedenen Bildschirmgrößen
- **Umfassende CSS-Verbesserungen**: Optimierte Styles für alle UI-Komponenten

#### Verbesserte Benutzerfreundlichkeit
- **Überarbeitete Settings-Seite**: Komplett neugestaltete Einstellungsseite mit verbesserter UX
- **Tabellen-Format**: Übersichtliche Darstellung von Projekt-Informationen
- **Checkbox für Projekt-Speicherung**: Klare Option zum Speichern von Projekten

### Fehlerbehebungen

#### Git-Operationen
- **Multi-Projekt-Sync**: Behebung von Fehlern beim gleichzeitigen Synchronisieren mehrerer Projekte
- **Merge-Konflikte**: Automatisches Verwerfen lokaler Änderungen beim Sync zur Vermeidung von Konflikten
- **Private Repositories**: Fix für Git-Fetch-Fehler bei privaten Repositories
- **Empty Pathspec**: Behebung des "empty pathspec"-Fehlers beim Plugin-Update

#### Funktionalität
- **Projekt-Speicherung**: Korrektur der Projekt-Speicher-Funktionalität
- **Stabilitätsverbesserungen**: Allgemeine Verbesserungen der Zuverlässigkeit

### Technische Änderungen

- Über 1.400 Zeilen neuer und überarbeiteter Code
- 869 Zeilen neue CSS-Styles
- Verbesserte JavaScript-Funktionalität mit über 400 Zeilen Updates
- Optimierte PHP-Backend-Logik

### Upgrade-Hinweise

Diese Version ist ein umfangreiches Update mit vielen neuen Features und Verbesserungen. Alle gespeicherten Projekte bleiben beim Update erhalten.

---

## Frühere Versionen

### Version 2.0
- Initiales Release mit grundlegender GitHub-Plugin-Installation
- Unterstützung für öffentliche und private Repositories
- Versions-Auswahl (Tags)
- Repository-Vorschau
