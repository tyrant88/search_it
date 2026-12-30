# Klassen-Referenz

Namespace: `FriendsOfRedaxo\SearchIt\SearchIt`

```php
use FriendsOfRedaxo\SearchIt\SearchIt;
```

Der alte Klassenname `search_it` funktioniert weiterhin (deprecated).

## Indexierung

 Methode                                                                                                      | Erläuterung
--------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------
 `__construct(int\|false $clang = false, bool $loadSettings = true, bool $useStopwords = true)`               | Konstruktor
 `generateIndex(): int`                                                                                        | Baut den kompletten Index über die Warteschlange neu auf und arbeitet sie ab. Gibt 0 zurück, sonst die Zahl der noch offenen Einträge (mindestens 4).
 `removeOrphanedIndexEntries(): int`                                                                           | Entfernt Index-Einträge, deren Ziel es nicht mehr gibt oder das nicht mehr indexiert werden soll.
 `indexArticle(int $id, int\|false $clang = false): array`                                                    | Indexiert einen bestimmten Artikel sofort. Gibt je Sprache einen der Werte `SearchIt::ART_*` zurück.
 `unindexArticle(int $id, int\|false $clang = false): void`                                                   | Entfernt einen Artikel aus dem Index.
 `indexColumn(string $table, string $column, string\|false $idcol = false, int\|array\|false $id = false, ...): int\|false` | Indexiert eine Datenbankspalte sofort: alle Zeilen, eine ID oder einen ID-Bereich `[von, bis]`.
 `unindexColumnRow(string $table, int\|string $id): void`                                                     | Entfernt alle Einträge eines Datensatzes aus dem Index.
 `indexFile(string $filename, bool $doPlaintext = false, int\|false $clang = false, ...): int`                | Indexiert eine bestimmte Datei sofort.
 `unindexFile(string $filename): void`                                                                        | Entfernt eine Datei aus dem Index.
 `unindexMediaFile(int $id): void`                                                                            | Entfernt den Dateiinhalt eines Mediums aus dem Index.
 `indexURL(string $url_hash, int $article_id, int $clang_id, int $profile_id, int $data_id): array`           | Indexiert eine URL aus dem URL-Addon sofort. `$url_hash` ist die Spalte `url_hash` der URL-Tabelle.
 `unindexURL(string $url_hash): void`                                                                         | Entfernt eine URL aus dem Index.
 `getLastIndexError(): string`                                                                                | Meldung zum letzten fehlgeschlagenen Indexieren eines Artikels oder einer URL.
 `deleteIndex(): void`                                                                                         | Löscht den kompletten Suchindex.
 `deleteIndexForType(string $texttype): void`                                                                  | Löscht den Index für einen bestimmten Texttyp.
 `deleteCache(): void`                                                                                         | Löscht den Such-Cache.
 `deleteKeywords(): void`                                                                                      | Löscht den Keyword-Index.

## Warteschlange

Namespace: `FriendsOfRedaxo\SearchIt\Index`. Beispiele stehen unter
[Indexierung](02_index.md).

 Methode                                                                                                      | Erläuterung
--------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------
 `Queue::add(string $type, int\|string $ref, ?int $clang = null, string $action = Queue::ACTION_INDEX): void` | Reiht ein Ziel ein. Typen: `Queue::TYPE_ARTICLE`, `TYPE_URL`, `TYPE_COLUMN`, `TYPE_MEDIA_FILE`, `TYPE_FILE`. Aktionen: `ACTION_INDEX`, `ACTION_REMOVE`.
 `Queue::columnRef(string $table, int\|string $id): string`                                                   | Bildet die Referenz für einen Datensatz (`TYPE_COLUMN`).
 `Queue::countOpen(): int`, `Queue::countFailed(): int`                                                       | Zahl der offenen bzw. aufgegebenen Einträge.
 `Rebuild::enqueue(array $parts = []): int`                                                                   | Reiht einen Neuaufbau ein: alles oder Teile (`Rebuild::PART_ARTICLES`, `PART_URLS`, `PART_COLUMNS`, `PART_FILES`). Gibt die Zahl der Einträge zurück.
 `Worker::run(int $maxSeconds = 0, int $maxItems = 0): array`                                                 | Arbeitet die Warteschlange ab, optional begrenzt. Gibt `started`, `done` und `failed` zurück; `started` ist `false`, wenn schon ein anderer Lauf arbeitet.

## Suche einschränken

 Methode                                                        | Erläuterung
----------------------------------------------------------------|------------------------------------------------------------------------------------------
 `searchInArticles(array $ids): void`                           | Setzt die IDs der Artikel, in denen gesucht werden soll.
 `searchInCategories(array $ids): void`                         | Setzt die IDs der Kategorien, in denen gesucht werden soll.
 `searchInCategoryTree(int $id): void`                          | Setzt eine Kategorie als Wurzel — alle Artikel müssen darin enthalten sein.
 `searchNotInCategories(array $ids): void`                      | Schließt die angegebenen Kategorien von den Suchergebnissen aus.
 `searchNotInCategoryTree(int $id): void`                       | Schließt eine Kategorie inkl. aller Unterkategorien von den Suchergebnissen aus.
 `searchInFileCategories(array\|bool $ids): void`               | Setzt die IDs der Medienpool-Kategorien, in denen gesucht werden soll.
 `searchInDbColumn(string $table, string $column): void`        | Beschränkt die Suche auf bestimmte Datenbankspalten.
 `setSearchAllArticlesAnyway(bool $bool = false): void`         | Legt fest, ob Artikel durchsucht werden sollen.
 `setWhere(string $where): void`                                | Setzt eine zusätzliche WHERE-Klausel.
 `setOrder(array $order, bool $put_first = false): void`        | Setzt die Sortierung der Ergebnisse.
 `doGroupBy(bool $bool = true): void`                           | Gruppiert Ergebnisse nach ftable, fid, clang.

## Suchverhalten konfigurieren

 Methode                                                        | Erläuterung
----------------------------------------------------------------|------------------------------------------------------------------------------------------
 `setLogicalMode(string $logicalMode): void`                    | Logische Verknüpfung: `'and'` oder `'or'`.
 `setTextMode(string $textMode): void`                          | Textmodus: `'plain'`, `'unmodified'` oder `'both'`.
 `setSearchMode(string $searchMode): void`                      | MySQL-Modus: `'like'` oder `'match'`.
 `addWhitelist(array $whitelist): void`                         | Gewichtet bestimmte Wörter höher.

## Ergebnis-Darstellung

 Methode                                                        | Erläuterung
----------------------------------------------------------------|------------------------------------------------------------------------------------------
 `setSurroundTags(string\|array $tags, string\|false $endtag = false): void` | Setzt die Tags um gefundene Suchbegriffe.
 `setLimit(int\|array $limit, int\|false $countLimit = false): void` | Setzt das Maximum an Ergebnissen (Offset, Anzahl).
 `setMaxTeaserChars(int $count): void`                          | Setzt die maximale Zeichenanzahl für den Teaser.
 `setMaxHighlightedTextChars(int $count): void`                 | Setzt die maximale Zeichenanzahl um gefundene Suchbegriffe.
 `setHighlightType(string $type): void`                         | Hervorhebungstyp: `'sentence'`, `'paragraph'`, `'surroundtext'`, `'surroundtextsingle'`, `'teaser'`, `'array'`.
 `setBlacklist(array $words): void`                             | Setzt Wörter, die nicht gefunden werden dürfen.
 `setCaseInsensitive(bool $ci = true): void`                    | Groß-/Kleinschreibung ignorieren.

## Suche ausführen

 Methode                                                        | Erläuterung
----------------------------------------------------------------|------------------------------------------------------------------------------------------
 `search(string $search): array`                                | Führt die Suche aus und gibt das Ergebnis-Array zurück.
 `setSearchString(string $searchString): void`                  | Setzt den Suchbegriff.
 `parseSearchString(string $searchString): array`               | Konvertiert den Suchstring in ein Array.
 `getHighlightedText(string $text): string\|array`              | Hebt gefundene Suchbegriffe im Text hervor.
