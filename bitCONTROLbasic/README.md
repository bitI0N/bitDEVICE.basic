# bitCONTROL

Dynamischer Variablen-Controller für IP-Symcon. Steuert Ausgangsvariablen basierend auf konfigurierbaren Triggern und drei Steuerungsmodi.

## Steuerungsmodi

### Regel-Modus

Priorisierte Regeln mit Bedingungen und Aktionen. Nutzt die Symcon-nativen SelectCondition/SelectAction-Dialoge. Die erste zutreffende Regel gewinnt (Reihenfolge per Drag & Drop konfigurierbar).

### Formel-Modus

Mathematische Ausdrücke mit Variablen-Platzhaltern — kein Programmieren nötig.

Verfügbare Funktionen: `min()`, `max()`, `clamp()`, `abs()`, `round()`, `floor()`, `ceil()`, `avg()`, `sum()`

### Expert-Modus

PHP-Code für komplexe Szenarien. Trigger-Aliase stehen als Variablen zur Verfügung, Ausgangsvariablen werden automatisch geschrieben.

- Das Skript läuft als Symcon-Skript in einem eigenen Thread und hat dieselben Rechte wie jedes Symcon-Skript. Die Prüfung beim Speichern (Syntax und Liste erlaubter Funktionen) schützt vor Versehen, sie ist keine Sandbox.
- Skripte kurz halten und kein langes Warten einbauen: Jeder Lauf belegt währenddessen zwei Skript-Threads. Ist keiner frei, wird der Lauf vorgemerkt und wenige Sekunden nach der Überlast mit den aktuellen Werten nachgeholt. Löst ein Trigger aus, während das Skript derselben Instanz noch länger als fünf Sekunden läuft, wird danach einmal mit den aktuellen Werten nachgeholt, außer innerhalb der Sperrzeit. Eine Vormerkung gilt zehn Minuten, auch über einen Neustart hinweg; danach verfällt sie mit einem Eintrag in der Debug-Ausgabe.
- `exit`, `return` und Fehler beenden den Lauf mit Status 203; es wird nichts geschrieben. Die Ursache steht in der Debug-Ausgabe, ebenso alles, was das Skript mit `echo` ausgibt (höchstens 1 MiB je Lauf).
- Ein Skript muss in PHP-Code enden. Ein Zeitlimit gibt es nicht; eine Endlosschleife blockiert die Instanz.

## Trigger

- **Ereignis-Trigger:** Bei Änderung, Bei Aktualisierung, Bei Grenzüberschreitung/-unterschreitung, Bei bestimmtem Wert
- **Zyklische Trigger:** Tages-/Wochen-/Monatsintervall mit Zeitmuster (Symcon-Standard)
- Mehrere Trigger in einer sortierbaren Liste (Drag & Drop)

## Features

- Freie Aliase entkoppeln Logik von Symcon-IDs
- Vorlauf (Heatup): Aktion erst nach stabil erfüllter Bedingung
- Nachlauf (Cooldown): Aktion bleibt nach Ende der Bedingung für die eingestellte Zeit aktiv
- Sperrzeit (Interval): Mindestabstand zwischen zwei Ausführungen derselben Regel/Formel
- „Vorlauf und Nachlauf automatisch beenden" (Plus/Pro, pro Regel/Formel zuschaltbar): Vorlauf/Nachlauf laufen per einmaligem Symcon-Event ohne neuen Trigger ab
- Drag & Drop Priorisierung
- Live-Status (aktive Regel, letzte Auswertung)
- Validierung von Formeln und Scripts vor dem Speichern

## Öffentliche API

Prefix: `BIT`

| Funktion | Beschreibung |
|----------|-------------|
| `BIT_Evaluate($InstanceID)` | Löst eine sofortige Auswertung aller Regeln/Formeln aus |
| `BIT_RetryExpert($InstanceID)` | Holt einen vorgemerkten Lauf des Expert-Modus nach (ruft der Timer `ExpertRetry` auf); ohne Vormerkung passiert nichts |
| `BIT_GetActiveRule($InstanceID)` | Gibt den Namen der aktuell aktiven Regel zurück |
| `BIT_SetMode($InstanceID, $Mode)` | Setzt den Steuerungsmodus (0 = Regel, 1 = Formel, 2 = Expert) |
| `BIT_ValidateFormula($InstanceID, $Formula)` | Validiert eine Formel und gibt Fehler oder Leerstring zurück |
| `BIT_ValidateScript($InstanceID, $Script)` | Validiert ein PHP-Script und gibt Fehler oder Leerstring zurück |

## Voraussetzungen

- IP-Symcon 7.0+
- PHP 8.1+
