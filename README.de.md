# Arbeitsplaner (block_workplanner)

Ein Block für das Dashboard der Lernenden. Er sammelt die Aktivitäten aus allen Kursen
und hilft, die Arbeit einzuteilen.

- **Meine Aufgaben** in drei Ansichten: *Nach Datum* (überfällig, diese Woche, nächste
  Woche, später), *Lernpfad* (Schritte in Reihenfolge, der nächste Schritt hervorgehoben)
  und *Frei* (Materialien ohne Termin und ohne Lernpfad).
- **Mein Wochenplan** in drei Ansichten:
  - *Übersicht*: sieben Tage mit den Abgabeterminen der Lehrkräfte.
  - *Woche mit Stunden*: die Schulwoche als Stundenplan, eine Zeile je Unterrichtsstunde
    und eine Zeile „Ohne feste Stunde“.
  - *Tag*: ein Tag mit seinen Unterrichtsstunden und Knöpfen für den vorherigen und
    nächsten Tag. Ist der Block schmal (z. B. auf dem Handy), zeigt der Planer diese
    Ansicht automatisch.

  Lernende ziehen Aktivitäten auf einen Tag oder eine Stunde oder nutzen das Menü
  „Einplanen“, das auch mit der Tastatur und auf Touch-Geräten funktioniert. Die gewählte
  Ansicht bleibt gespeichert.
- **Lerninformationen**: Ist ein Kurs gewählt, zeigt der Planer die Lerninformationen
  seiner Abschnitte (Lernziele, Anforderungen, Zeitraum), die ein anderes Plugin wie der
  Kursassistent über den Hook liefert (`add_sectioninfo`). Bei gewähltem Abschnitt ist sie
  aufgeklappt; der Text wird mit `format_text()` bereinigt.
- **Wartet auf Bewertung**: Eine abgegebene Aufgabe ohne (freigegebene) Bewertung zeigt
  „Abgegeben, wird bewertet“ statt „Erledigt“, auch wenn die Abschlussregel die Abgabe
  ist. Gruppenabgaben werden nicht berücksichtigt.
- **Kurs- und Abschnittsauswahl**: Lernende zeigen alle Kurse oder einen Kurs; bei einem
  Kurs können sie zusätzlich einen Abschnitt wählen. Der Lernfortschritt zeigt immer den
  ganzen Kurs.
- **Mein Stundenplan**: Lernende tragen ein, welcher ihrer Kurse in welcher Stunde
  stattfindet. Der Kurs erscheint dann in den Stundenfeldern, und das Menü „Einplanen“
  einer Aufgabe schlägt die nächsten drei Stunden ihres Kurses vor.
- **Später erledigen**: ein Ablageort für Aktivitäten ohne festen Tag.
- **Mein Lernfortschritt** je Kurs, aus dem Aktivitätsabschluss.
- **Meine Kompetenzen** und **Infos deiner Lehrkräfte**, geliefert von anderen Plugins
  über einen Hook (siehe unten).

**Rückweg:** Öffnet eine lernende Person eine Aktivität aus dem Arbeitsplaner, zeigen die
Seiten dieses Kurses einen Hinweis mit dem Knopf zurück zum Arbeitsplaner. Landet sie aus
einer Aktivität auf der Kursseite (z. B. nach „Speichern und zum Kurs“), geht es direkt
zurück in den Arbeitsplaner. Die Merkung liegt nur im Browser-Tab (sessionStorage) und
läuft nach drei Stunden ab.

Die Planung sieht nur die lernende Person selbst. Kurse, die die Person bearbeiten darf,
erscheinen nicht; Lehrkräfte sehen ihre eigenen Kurse also nicht als Aufgaben.

## Voraussetzungen

- Moodle 5.0 oder neuer
- PHP 8.2, 8.3 oder 8.4
- MariaDB, MySQL oder PostgreSQL

## Installation

1. Plugin nach `blocks/workplanner` entpacken (ab Moodle 5.1:
   `public/blocks/workplanner`).
2. *Website-Administration > Mitteilungen* aufrufen und die Installation abschließen.
3. Den Block auf dem Standard-Dashboard im mittleren Inhaltsbereich hinzufügen
   (*Website-Administration > Darstellung > Standard-Dashboard*) und die Dashboards für
   alle Nutzer/innen zurücksetzen, wenn er bei allen erscheinen soll.

## Einstellungen

*Website-Administration > Plugins > Blöcke > Arbeitsplaner > Unterrichtsstunden*: eine
Stunde je Zeile in der Form `Nummer | Beginn | Ende`, zum Beispiel:

```
1 | 07:55 | 08:40
2 | 08:40 | 09:25
3 | 09:45 | 10:30
```

Die Stunden gelten von Montag bis Freitag. Voreingestellt sind acht Stunden ab 08:00. Ein
leeres Feld schaltet die Unterrichtsstunden ab; der Planer bietet dann nur Übersicht und
Tagesansicht. Eine Einstellung mit fehlerhafter Zeile wird nicht gespeichert, die
Fehlermeldung nennt die Zeile.

Ein Abgabetermin erscheint in der Stunde, in die seine Uhrzeit fällt; Termine außerhalb
aller Stunden (z. B. 23:59 Uhr) stehen in der Zeile „Ohne feste Stunde“.

## Woher die Daten kommen

| Bereich | Quelle |
|---|---|
| Termine | Termine der Aktivität (z. B. Fälligkeit, Schließung), sonst das erwartete Abschlussdatum |
| Lernpfade | Voraussetzungen „Abschluss von“ oder „Bewertung in“ einer anderen Aktivität |
| Frei | Aktivitäten ohne Termin und außerhalb eines Lernpfads |
| Text- und Medienfelder | Nur mit Abschlussverfolgung (z. B. ein eingebettetes Video zum Abhaken); sie verlinken auf ihre Stelle auf der Kursseite |
| Fortschritt | Aktivitätsabschluss |
| Kompetenzen, Infos, Hinweise | andere Plugins über den Hook |

## Hook für andere Plugins

Plugins liefern Daten über `\block_workplanner\hook\extend_planner`. Die Anbindung steht
in `db/hooks.php` des liefernden Plugins (Beispiel im englischen README). Der Callback
erhält `$hook->userid` und `$hook->courseids` und ruft `add_info()`, `add_note()` und
`add_competency()` auf. Alle Texte sind reiner Text. Der Vertrag steht in
`docs/adr/0001-planner-hook.md`.

## Datenschutz

Gespeichert werden je geplanter Aktivität ein Datensatz (Person, Kurs, Aktivität, Tag
oder „später“, Unterrichtsstunde und Zeitstempel) und der eigene Stundenplan (Person,
Wochentag, Stunde, Kurs und Zeitstempel). Dazu kommen drei Nutzereinstellungen: der
gewählte Kurs, Abschnitt und die gewählte Ansicht des Wochenplans. Export und Löschung sind über die
Privacy-API umgesetzt. Planungen werden gelöscht, wenn die Aktivität, der Kurs oder die
Person gelöscht wird, Stundenplan-Einträge mit dem Kurs oder der Person.

## Lizenz

2026 Moodle in Niedersachsen e. V., GNU GPL v3 oder später.
