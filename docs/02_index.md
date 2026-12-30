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

## Automatisch indexieren / Index erneuern

Seit Version 8 indexiert `Search it` Änderungen nicht mehr in dem Request, der
sie auslöst. Die Änderung wird in eine **Warteschlange** eingereiht und
abgearbeitet, nachdem die Seite ausgeliefert ist. Das Speichern im Backend
wartet damit nicht mehr auf die Indexierung.

Eingereiht wird bei folgenden Extension-Points:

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

### Reindexierung von URLs aus dem URL-Addon

Die Klasse `SearchIt` bietet die Methode `indexURL` an. Über diese Methode
können URLs neu oder wieder indexiert werden. Außerdem bietet sie die
Methode `unindexURL` an. Über diese Methode können URLs aus dem Index entfernt
werden.

Nachfolgend ein Beispiel, um den kompletten URL-Index neu aufzubauen:

```php
use FriendsOfRedaxo\SearchIt\SearchIt;
use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;

$search_it = new SearchIt();
$url_sql = rex_sql::factory();
$url_sql->setTable(UrlAddon::getTableName());
if ($url_sql->select('id, article_id, clang_id, profile_id, data_id')) {
	// index und cache zuerst löschen, damit keine alten Einträge überleben
	$search_it->deleteIndexForType("url");
    // index neu aufbauen
	foreach ($url_sql->getArray() as $url) {
		$search_it->indexUrl($url['id'], $url['article_id'], $url['clang_id'], $url['profile_id'], $url['data_id']);
	}
}
```

### Reindexierung von Datenbank-Feldern

Die Klasse `SearchIt` bietet die Methode `indexColumn` an. Über
diese Methode können Datenbankspalten neu oder wieder indexiert werden. Müssen
die Datenbankspalten nur zu einem bestimmten Datensatz indexiert werden, kann
außerdem die ID dieses Datensatzes angegeben werden. Search it wird dann auch
nur den betroffenen Datensatz reindexieren.

### Alles reindexieren

```php
use FriendsOfRedaxo\SearchIt\SearchIt;

$search_it = new SearchIt();
$includeColumns = is_array(rex_addon::get('search_it')->getConfig('include')) ? rex_addon::get('search_it')->getConfig('include') : [];

foreach ($includeColumns as $table => $columnArray) {
    foreach ($columnArray as $column) {
        $search_it->indexColumn($table, $column);
    }
}
```

### Für AddOns

Ein AddOn arbeitet mit einer eigenen Datenbank-Tabelle, hier: `table`. Search it
soll Inhalte dieses AddOns auch automatisch reindexieren. Da das AddOn selbst
weiß, wann die Beispieldatenbank-Feld `field` reindexiert werden soll, kann die
Methode `indexColumn` von diesem AddOn aufgerufen werden:

```php
use FriendsOfRedaxo\SearchIt\SearchIt;

$search_it = new SearchIt();
$search_it->indexColumn('table', 'field'[, 'id'[, $datensatz_id]]);
```

Die Methode `indexColumn` benötigt daher folgende Parameter:

* Die Namen der Datenbanktabelle (hier: `table`) und
* das Datenbank-Feld (hier: `field`),
* optional der Primärschlüssel (Standard: `id`) und
* optional die ID des Datensatzes, der reindexiert wird (Standard: alle).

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
