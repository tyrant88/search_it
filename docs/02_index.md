# Indexierung

`Search it` erstellt den Index, in dem es die Artikel der Website im Frontend
aufruft und den Artikelinhalt indexiert.
D.h. im ersten Schritt werden nur im Frontend sichtbare Inhalte gefunden.
Insbesondere werden also Passwort-geschützte Inhalte nicht im Index landen.

Über die Auswahl von Datenbanktabellenspalten im Register "Zusätzl.
Datenquellen" können auch nicht im Frontend sichtbare Inhalte indexiert werden.

> **Hinweis:** Voraussetzung für die Artikelindexierung ist, dass die Artikel im
> Frontend erreichbar sind und bspw. nicht durch Addons oder aus anderen Gründen
> der Aufruf der Seite für nicht eingeloggte Nutzer blockiert wird. Addons wie
> bspw. `maintenance` oder ein ungültiges SSL-Zertifikat können die Indexierung
> blockieren.

## Wie der Index aktuell bleibt

Es gibt drei Wege, den Index aktuell zu halten. Sie lassen sich kombinieren.

 Weg | Einrichtung | Geeignet für
 ------ | ------ | ------
 **Automatisch bei Änderungen** | Häkchen unter `Einstellungen` > `Indexierung`: Artikel, Tabellen (YForm und rex_form), URLs des URL-Addons | Inhalte, die im Backend gepflegt werden
 **Regelmäßig per Cronjob** | Cronjob `Search it: Reindexieren`, z. B. nachts | Inhalte, die sich ohne Backend ändern: Importe, direkte Datenbankzugriffe, zeitgesteuerte Artikel, Dateien in Ordnern
 **Manuell** | `Search it` > `Warteschlange` > `Komplett-Neuaufbau starten` oder Console `search_it:reindex` | Selten geänderte Websites, nach Änderungen an den Einstellungen

Ist kein Häkchen gesetzt und kein Cronjob eingerichtet, ändert sich der Index
nur durch einen manuellen Neuaufbau.

Alle drei Wege laufen seit Version 8 über dieselbe **Warteschlange**:

- **Kurze Arbeit am Ende des Requests:** Eine Änderung wird eingereiht und
  abgearbeitet, nachdem die Seite ausgeliefert ist. Das Speichern im Backend
  wartet nicht auf die Indexierung, der Index ist kurz danach aktuell.
- **Längere Arbeit über die Warteschlange:** Was in dieser Zeit nicht fertig
  wird (viele Artikel einer Kategorie, ein Neuaufbau), bleibt eingereiht. Die
  nächsten Backend-Aufrufe, die Seite `Warteschlange`, ein Cronjob oder die
  Console arbeiten es ab.
- **Der Index bleibt nutzbar:** Er wird nie geleert, jeder Eintrag ersetzt nur
  sein Ziel. Die Suche funktioniert auch während eines Neuaufbaus.

## Automatisch indexieren / Index erneuern

Seit Version 8 indexiert `Search it` Änderungen nicht mehr in dem Request, der
sie auslöst. Die Änderung wird in eine **Warteschlange** eingereiht und
abgearbeitet, nachdem die Seite ausgeliefert ist. Das Speichern im Backend
wartet damit nicht mehr auf die Indexierung.

Eingereiht wird bei folgenden Extension-Points, sofern das zugehörige Häkchen
unter `Einstellungen` > `Indexierung` gesetzt ist:

 Extension Point                                       | Eintrag in der Warteschlange
-------------------------------------------------------|------------------------------------------------------------------------------------------------
 SLICE_ADDED, SLICE_DELETED, SLICE_UPDATED             | Der Artikel wird neu indexiert.
 ART_STATUS                                            | Ein Artikel, der offline geschaltet wird, wird aus dem Index entfernt, bei online indexiert.
 ART_DELETED                                           | Der Artikel wird aus dem Index entfernt.
 ART_META_UPDATED, ART_ADDED, ART_UPDATED, CAT_ADDED, CAT_UPDATED | Die ausgewählten DB-Spalten der Tabelle rex_article werden für diesen Artikel neu indexiert.
 CAT_STATUS                                            | Alle Artikel der Kategorie werden indexiert bzw. aus dem Index entfernt.
 MEDIA_ADDED, MEDIA_UPDATED                            | Die ausgewählten DB-Spalten der Tabelle rex_media und, wenn der Medienpool indexiert wird, der Inhalt der Datei.
 MEDIA_DELETED                                         | Die Einträge des Mediums werden sofort entfernt.
 REX_FORM_SAVED, YFORM_SAVED, YFORM_DATA_DELETED       | Der gespeicherte bzw. gelöschte Datensatz (Einstellung „Reindexieren aller Spalten …“).
 URL_TABLE_UPDATED                                     | Neue, geänderte und entfernte URLs des URL-Addons.

Mehrere Änderungen am selben Ziel werden zu einem Eintrag zusammengefasst.

### Wer arbeitet die Warteschlange ab?

Es läuft immer nur ein Prozess gleichzeitig, weitere Aufrufe beenden sich sofort.

1. **Das Backend** ist der Normalfall. Der Request, der etwas einreiht,
   arbeitet nach dem Ausliefern der Seite ab (Standard: bis zu 20 Sekunden,
   einstellbar unter `Einstellungen` > `Indexierung`). Jeder weitere
   Backend-Aufruf eines angemeldeten Benutzers holt Fälliges ab, auch die
   Einträge eines Neuaufbaus. Das Frontend arbeitet nie ab.
2. **Cronjob `Search it: Warteschlange abarbeiten`** (Cronjob-AddOn) fängt auf,
   was dabei liegen bleibt. Er wird nicht automatisch angelegt.
3. **Console:** `php redaxo/bin/console search_it:work [--time=60] [--items=0]`

#### Braucht es den Cronjob?

Werden Inhalte nur im Backend gepflegt, kommt eine Installation ohne Cronjob
aus. Sinnvoll ist er in diesen Fällen:

- **Großer Neuaufbau:** Ohne Cronjob läuft er nur, solange die Seite
  `Warteschlange` offen ist oder jemand im Backend arbeitet. Sonst bleibt er
  stehen und geht beim nächsten Backend-Aufruf weiter.
- **Änderungen von außerhalb des Backends:** Schreiben Frontend-Formulare oder
  Skripte in indexierte Tabellen, werden die Einträge sonst erst beim nächsten
  Backend-Aufruf abgearbeitet.
- **Erneute Versuche:** Sie warten sonst ebenfalls auf den nächsten
  Backend-Aufruf.

Einrichtung:

 Aufruf des Cronjob-AddOns | Umgebung | Intervall | Zeitbudget | Ausführungszeitpunkt
 ------ | ------ | ------ | ------ | ------
 Echter Cron ruft das Cronjob-AddOn auf | Skript | 1 Minute | 50 Sekunden | –
 Kein echter Cron, nur Seitenaufrufe | Frontend und Backend | 1 Minute | 10 bis 15 Sekunden | Skriptende

Ohne echten Cron läuft der Cronjob nur, wenn jemand die Website aufruft. Das
Intervall ist dann ein Mindestabstand und kein fester Takt, und der Lauf belegt
für sein Zeitbudget einen PHP-Prozess des aufrufenden Requests.

#### Echter Cron direkt über die Console

Das Cronjob-AddOn schreibt für jeden Lauf eine Zeile in sein Log, auch wenn
nichts zu tun war. Bei einem Lauf pro Minute sind das 1.440 Zeilen am Tag. Wer
einen echten Cron hat, ruft die Console deshalb besser direkt auf, das füllt das
Cronjob-Log nicht:

```
* * * * * php /pfad/zu/redaxo/bin/console search_it:work --time=50 > /dev/null
```

Voraussetzungen:

- **Kein Ausführungsrecht nötig:** Mit vorangestelltem `php` muss die Datei
  `redaxo/bin/console` nur lesbar sein.
- **PHP der Kommandozeile:** Auf vielen Servern ist `php` auf der Kommandozeile
  eine andere Version als die des Webservers. Es muss PHP 8.1 oder neuer mit
  Datenbankzugriff sein, bei Bedarf den vollen Pfad angeben.
- **Derselbe Benutzer wie der Webserver:** Sonst gehören Cache-Dateien danach
  einem anderen Benutzer, und das Backend kann sie nicht mehr schreiben.
- **Adresse der Website:** Auf der Kommandozeile gibt es keinen Hostnamen aus
  dem Aufruf. Die Seiten werden über die Domain aus YRewrite abgerufen, ohne
  YRewrite über die Adresse der Website aus den Systemeinstellungen. Diese muss
  stimmen und vom Server aus erreichbar sein.

Schlägt ein Eintrag fehl (z. B. weil die Seite nicht abrufbar ist), bleibt der
bisherige Index-Eintrag erhalten. Der Eintrag wird nach 1, 5 und 30 Minuten
erneut versucht und nach fünf Versuchen aufgegeben. Unter `Search it` >
`Warteschlange` stehen die offenen und fehlgeschlagenen Einträge, dort lassen
sie sich erneut versuchen oder verwerfen.

### Index komplett neu aufbauen

Der Neuaufbau läuft ebenfalls über die Warteschlange. Der Index wird dabei
**nicht geleert**: Jeder Eintrag ersetzt nur sein Ziel, am Ende werden Einträge
entfernt, deren Ziel es nicht mehr gibt. Die Suche funktioniert währenddessen
durchgehend, Änderungen aus der Redaktion kommen vor dem Neuaufbau an die Reihe.

Am Ende eines Komplett-Neuaufbaus wird auch der Keyword-Index der
Ähnlichkeitssuche bereinigt: Wörter, die in keinem Inhalt mehr vorkommen, werden
entfernt. Das betrifft auch Suchwörter von Besuchern, die nirgends vorkommen.
Solange es aufgegebene Einträge in der Warteschlange gibt, bleibt der
Keyword-Index unverändert.
Den Knopf „Keyword-Index leeren“ gibt es deshalb nicht mehr.

- Backend: `Search it` > `Warteschlange` > `Komplett-Neuaufbau starten` reiht
  ein, `Jetzt abarbeiten` arbeitet im Browser ab.
- Console: `search_it:reindex` reiht ein und arbeitet bis zum Ende ab,
  `search_it:reindex --async` reiht nur ein.
- Cronjob `Search it: Reindexieren` reiht ein und arbeitet ab. Mit dem Feld
  „Zeitbudget in Sekunden“ lässt sich der Lauf begrenzen (0 = ohne Grenze), der
  Rest bleibt in der Warteschlange.
- PHP: `(new SearchIt())->generateIndex()` reiht ein und arbeitet ab.

Die schrittweise Indexierung aus früheren Versionen gibt es nicht mehr.

### Änderungen sofort indexieren

Für Umgebungen, in denen nach dem Ausliefern der Seite nichts mehr verarbeitet
werden kann, lässt sich unter `Einstellungen` > `Indexierung` die Option
„Änderungen sofort im Request indexieren“ aktivieren. Änderungen werden dann
wie vor Version 8 im auslösenden Request indexiert. Ein Neuaufbau läuft auch
dann über Cronjob, Console oder `Jetzt abarbeiten`.

### Eigene Einträge einreihen

```php
use FriendsOfRedaxo\SearchIt\Index\Queue;

Queue::add(Queue::TYPE_ARTICLE, $articleId, $clangId);                      // Artikel
Queue::add(Queue::TYPE_COLUMN, Queue::columnRef('rex_meine_tabelle', $id)); // Datensatz
Queue::add(Queue::TYPE_ARTICLE, $articleId, null, Queue::ACTION_REMOVE);    // aus dem Index entfernen
```

Die Methoden `indexArticle()`, `indexColumn()`, `indexFile()` und `indexURL()`
arbeiten weiterhin sofort und ohne Warteschlange.

### Teile des Index neu aufbauen

Einzelne Teile lassen sich über die Warteschlange neu aufbauen. Der Index bleibt
dabei bestehen, unveränderte Einträge werden nicht neu geschrieben.

```php
use FriendsOfRedaxo\SearchIt\Index\Rebuild;
use FriendsOfRedaxo\SearchIt\Index\Worker;

Rebuild::enqueue([Rebuild::PART_URLS]);     // alle URLs des URL-Addons
Rebuild::enqueue([Rebuild::PART_COLUMNS]);  // alle Datenbankspalten
Rebuild::enqueue([Rebuild::PART_ARTICLES]); // alle Artikel
Rebuild::enqueue([Rebuild::PART_FILES]);    // alle Dateien
Rebuild::enqueue();                         // alles, mit Abräumen verwaister Einträge

// sofort abarbeiten, optional mit Zeitgrenze in Sekunden;
// ohne diesen Aufruf übernehmen Backend, Cronjob oder Console
Worker::run(30);
```

Verwaiste Einträge (gelöschte Datensätze, entfernte URLs) räumt nur der
komplette Neuaufbau `Rebuild::enqueue()` ab.

### Für AddOns

Ein AddOn arbeitet mit einer eigenen Datenbank-Tabelle, hier:
`rex_meine_tabelle`, deren Spalten unter `Zusätzliche Datenquellen` ausgewählt
sind. Ändert das AddOn einen Datensatz, reiht es ihn ein:

```php
use FriendsOfRedaxo\SearchIt\Index\Queue;

// Datensatz neu indexieren (alle ausgewählten Spalten der Tabelle)
Queue::add(Queue::TYPE_COLUMN, Queue::columnRef('rex_meine_tabelle', $id));

// Datensatz wurde gelöscht
Queue::add(Queue::TYPE_COLUMN, Queue::columnRef('rex_meine_tabelle', $id), null, Queue::ACTION_REMOVE);
```

Mehrere Einträge zum selben Datensatz werden zusammengefasst. Wird der Datensatz
über YForm oder `rex_form` gespeichert und ist das Häkchen „Reindexieren aller
Spalten …“ gesetzt, ist das nicht nötig.

Soll sofort und ohne Warteschlange indexiert werden, gibt es weiterhin
`indexColumn()`:

```php
use FriendsOfRedaxo\SearchIt\SearchIt;

$search_it = new SearchIt();
$search_it->indexColumn('rex_meine_tabelle', 'feld', 'id', $id);         // ein Datensatz
$search_it->indexColumn('rex_meine_tabelle', 'feld', 'id', [100, 299]);  // ID-Bereich
$search_it->indexColumn('rex_meine_tabelle', 'feld');                    // ganze Spalte
```

Die Parameter sind der Name der Tabelle, das Feld, optional der Primärschlüssel
(Standard: `id`) und optional die ID oder ein ID-Bereich `[von, bis]`
(Standard: alle).

## Tipps zur Konfiguration

### Was soll durchsuchbar sein? (Artikel, Meta-Infos, Medien, Datenbanktabellen)

Standardmäßig ist Search it eine reine Volltextsuche. Begriffe, die in den
Suchergebnissen gefunden werden sollen, müssen demnach immer innerhalb eines
Artikels ausgegeben werden. Meta-Informationen, darunter der Artikelinhalt,
sowie Datenbanktabellen und Medien werden nicht durchsucht.

#### Artikelnamen und weitere Meta-Infos indexieren

1.
Unter `Search it` > `Einstellungen` > `Zusätzliche Datenquellen` > `rex_article`
die gewünschten Datenbankfelder anhaken.
2. Das Suchausgabe-Modul muss den Treffer innerhalb der `rex_article`-Tabelle
   abfangen: `if($hit['type'] == 'db_column' AND $hit['table'] == rex::getTablePrefix().'article')`

> Tipp: mit `dump($hit)` lassen sich weitere Informationen zum passenden Treffer
> einsehen, bspw. `$hit['clang']` für die Sprach-ID des Treffers

#### Datenbank-Tabellen indexieren

1. Unter `Search it` > `Einstellungen` > `Zusätzliche Datenquellen` > die
   gewünschten Datenbankfelder der Tabelle anhaken, z.B. `rex_meine_tabelle`
2. Das Suchausgabe-Modul muss den Treffer innerhalb der `rex_article`-Tabelle
   abfangen: `if($hit['type'] == 'db_column' AND $hit['table'] == rex_meine_tabelle')`

> Tipp: mit `dump($hit)` lassen sich weitere Informationen zum passenden Treffer
> ausgeben, bspw. `$hit['column']` für das Feld, in dem der Treffer ausgelöst
> wurde, oder `$hit['fid']` für die ID des Datensatzes.

> Tipp mit einer `VIEW` lassen sich die zu indexierenden Datensätze im Vorfeld
> filtern. [Weitere Informationen zu Views](https://de.wikibooks.org/wiki/Einf%C3%BChrung_in_SQL:_Erstellen_von_Views)

### Lassen sich verschiedene Suchergebnisse realisieren?

Ja! Es können unterschiedliche Sucheingabe- und Suchausgabe-Module erstellt
werden.

Zum Beispiel könnte eine Seite 2 Suchen haben: Eine Suche, die nur
Artikelinhalte als Suchergebnis ausgibt - und eine Suche, die nur Dokumente im
Medienpool durchsucht. Oder eine Suche, die nur in Kategorie A sucht - und eine
Suchergebnis-Seite, die nur in Kategorie B sucht.

Dazu werden in der Suchmodul-Ausgabe zusätzliche Parameter vor dem Aufruf
von `search()` übergeben. Beispiele:

```php
use FriendsOfRedaxo\SearchIt\SearchIt;

$search_it = new SearchIt(REX_CLANG_ID); // Nur in einer bestimmten Sprache suchen

# Artikel- / Struktur-Suche
$search_it->searchInCategories([5, 6, 13]); // durchsucht nur die Kategorien 5, 6 und 13, oder
$search_it->searchNotInCategories([8, 9]); // schließt die Kategorien 8 und 9 von den Ergebnissen aus, oder
$search_it->searchNotInCategoryTree(8); // schließt Kategorie 8 inkl. Unterkategorien aus, oder
$search_it->setSearchAllArticlesAnyway(false) // Keine Artikel durchsuchen
```

```php
# Datenbank-Suche
$search_it->searchInDbColumn('rex_article', 'name'); // Durchsucht das Meta-Info-Feld "name" (dieses muss in den Search it-Einstellungen unter "Zusätzliche Datenquellen" markiert sein!)
$search_it->searchInDbColumn('rex_meine_tabelle', 'mein_feld'); // Durchsucht das Feld "mein_feld" (dieses muss in den Search it-Einstellungen unter "Zusätzliche Datenquellen" markiert sein!)
```

```php
# Datei-Suche
$rexsearch_article->searchInFileCategories(false); // durchsucht keine Dateien
$rexsearch_article->searchInFileCategories(true); // durchsucht Dateien
```

```php
# im Medienpool in Kategorie 5 nur pdf durchsuchen
$search_it->searchInFileCategories(5);
$search_it->setWhere('fileext = "pdf"');
# im Dateisystem-Ordner /example/ alle Dateien durchsuchen
$search_it->setWhere('filename LIKE 'example/%');
```

```php
$result = $search_it->search(rex_request('search', 'string')); // Suche ausführen.
```

> Weitere Tipps und Tricks zum Filtern von Suchergebnissen in den FAQ.
