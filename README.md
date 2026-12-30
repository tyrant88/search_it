# REDAXO 5 AddOn Search it

Search it ist ein REDAXO 5-AddOn für eine Volltextsuche im Frontend.

Dabei werden Artikel, Medien, Dateien, PDF-Inhalte und Datenbank-Felder in einer
DB-Tabelle des AddOns gespeichert und ausgewertet. Suchanfragen können außerdem
in einer Cache-Tabelle gespeichert werden. Das spart Serverrechenleistung und
führt zur schnelleren Anzeige von Suchergebnissen.

## Systemvoraussetzungen

* `PHP >= 8.1`
* `REDAXO >= 5.13`
* [`pdftotext`](https://www.xpdfreader.com/pdftotext-man.html) für das
  Durchsuchen von pdf-Inhalten, optional.

## Wo finde ich weitere Hilfe?

Search it verfügt über eine umfangreiche Dokumentation im Backend, die
auch Beispiel-Module für die Suche enthält.
Fragen können auch
im [REDAXO-Channel auf Slack](https://friendsofredaxo.slack.com/messages/redaxo/)
gestellt werden.

# Installation

Die Installation erfolgt über den REDAXO-Installer, alternativ gibt es die
aktuellste Beta-Version
auf [GitHub](https://github.com/FriendsOfREDAXO/search_it).

Bei der Installation werden sechs Datenbanktabellen angelegt:

* `rex_tmp_search_it_index` für die Indexierung von Artikeln und DB-Spalten
* `rex_tmp_search_it_queue` für die Warteschlange der Indexierung
* `rex_tmp_search_it_keywords` für die Ähnlichkeitssuche
* `rex_tmp_search_it_cache` und `rex_tmp_search_it_cacheindex_ids` für den
  Suchcache
* `rex_search_it_stats_searchterms` für die Statistik

Die Tabellen werden nicht in die Datenbank-Sicherung des backup-Addons
miteinbezogen.

## First Steps

Nach der Installation sollten zunächst die Einstellungen vorgenommen werden.
Anschließend wird der Index unter `Search it` > `Warteschlange` mit
`Komplett-Neuaufbau starten` vollständig aufgebaut.

## Wie der Index aktuell bleibt

Seit Version 8 läuft die Indexierung über eine Warteschlange. Änderungen werden
eingereiht und abgearbeitet, nachdem die Seite ausgeliefert ist. Das Speichern
im Backend wartet nicht auf die Indexierung. Was länger dauert, etwa ein
Neuaufbau, bleibt in der Warteschlange und wird von den nächsten
Backend-Aufrufen, einem Cronjob oder der Console abgearbeitet. Der Index wird
dabei nie geleert, die Suche funktioniert durchgehend.

Es bleibt die Wahl, wie der Index aktuell gehalten wird:

* **Automatisch bei Änderungen:** Häkchen in den Einstellungen für Artikel,
  Tabellen (YForm und rex_form) und URLs des URL-Addons.
* **Regelmäßig per Cronjob:** Cronjob `Search it: Reindexieren`, z. B. nachts.
* **Manuell:** `Komplett-Neuaufbau starten` auf der Seite `Warteschlange` oder
  `search_it:reindex` in der Console.

Die Wege lassen sich kombinieren. Einzelheiten stehen in der Dokumentation im
Backend unter `Indexierung`.

## Lizenz

[MIT Lizenz](https://github.com/FriendsOfREDAXO/search_it/blob/main/LICENSE)

## Autor
**Friends Of REDAXO**
[Friends Of REDAXO](https://github.com/FriendsOfREDAXO)

## Credits

**Projekt-Lead**
[Norbert Micheel](https://github.com/tyrant88)

Search it basiert
auf: [RexSearch (Xong) für REDAXO 4](https://github.com/xong/rexsearch)  
[Norbert Micheel](https://github.com/tyrant88/) Portierung für R5 und aktive Entwicklung  
[Alexander Walther](https://github.com/skerbis) Dokumentation und Hilfe  
[Tobias Krais](https://github.com/tobiaskrais) URL Addon (>= 2.0) Support  
[und weitere Entwickler...](https://github.com/FriendsOfREDAXO/search_it/graphs/contributors)  
