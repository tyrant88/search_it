# Autocomplete

Search it bringt das HTML-Element `<search-it-suggest>` mit. Es wird um das
Eingabefeld der Suche gelegt und zeigt beim Tippen Vorschläge an. Eingestellt
wird es über Attribute direkt im Template, eine Einstellungsseite gibt es dafür
nicht.

## Einbinden

1. Skript und Stylesheet im Template laden:

```php
<link rel="stylesheet" href="<?= rex_url::addonAssets('search_it', 'search-it-suggest.css') ?>">
<script src="<?= rex_url::addonAssets('search_it', 'search-it-suggest.js') ?>" defer></script>
```

2. Das Eingabefeld der Suche mit dem Element umschließen:

```php
<form action="<?= rex_getUrl($article_id) ?>" method="get">
    <search-it-suggest mode="keywords" max="10" clang="<?= rex_clang::getCurrentId() ?>" autosubmit>
        <input type="search" name="search" value="<?= rex_escape(rex_request('search', 'string')) ?>">
    </search-it-suggest>
    <button type="submit">Suchen</button>
</form>
```

Name und Klassen von Formular und Eingabefeld sind frei. Mehrere Suchfelder auf
einer Seite können unterschiedlich eingestellt sein.

## Attribute

Alle Attribute sind optional.

 Attribut     | Erläuterung
--------------|------------------------------------------------------------------------------------------
 `mode`       | Was vorgeschlagen wird, siehe unten. Standard: `keywords`.
 `max`        | Höchstzahl der Vorschläge. Standard: 10, höchstens 50.
 `min-chars`  | Ab so vielen Zeichen wird vorgeschlagen. Standard: 2.
 `clang`      | ID der Sprache. Ohne Angabe die Standardsprache der Website.
 `autosubmit` | Sendet das Formular ab, sobald ein Vorschlag gewählt wird.
 `source`     | Adresse der API. Nur nötig, wenn das Skript nicht aus dem Assets-Ordner des AddOns geladen wird, z. B. aus einem eigenen Bundle: `source="/index.php?rex-api-call=search_it_autocomplete"`.

### Modus

 Wert              | Vorgeschlagen werden
-------------------|-----------------------------------------------------------------------------------
 `keywords`        | Wörter aus dem Keyword-Index, die mit dem Getippten beginnen. Ist unter „Einstellungen → Index und Suchmodus“ eine Ähnlichkeitssuche gewählt, auch ähnlich klingende Wörter. Ergänzt wird das Wort, das gerade getippt wird, die Wörter davor bleiben stehen.
 `articlename`     | Namen der Artikel, die die Suche findet.
 `highlightedtext` | Textstellen der Treffer, so wie die Suche sie hervorhebt.

Die Modi `articlename` und `highlightedtext` führen bei jeder Anfrage eine
vollständige Suche aus und sind damit langsamer als `keywords`.

## Aussehen

Die Liste ist eine `<ul class="search-it-suggest__list">` mit Einträgen
`<li class="search-it-suggest__option">`, das Getippte steht darin in `<mark>`.
Der gewählte Eintrag trägt `aria-selected="true"`. Das mitgelieferte Stylesheet
ist klein und lässt sich über CSS-Variablen anpassen oder ganz durch eigenes CSS
ersetzen:

```css
search-it-suggest {
    --search-it-suggest-color: #333;
    --search-it-suggest-background: #fff;
    --search-it-suggest-border: #999;
    --search-it-suggest-active-color: #fff;
    --search-it-suggest-active-background: #008979;
}
```

## Bedienung

Pfeil nach unten und oben wählen einen Vorschlag, Enter übernimmt ihn, Escape
schließt die Liste. Ohne gewählten Vorschlag sendet Enter das Formular wie
gewohnt ab. Das Eingabefeld bekommt die ARIA-Angaben einer Combobox.

## Ereignis

Bei der Wahl eines Vorschlags löst das Element `search-it-suggest:select` aus.
Wird das Ereignis abgebrochen, unterbleibt das automatische Absenden:

```js
document.addEventListener('search-it-suggest:select', function (event) {
    console.log(event.detail.value);
});
```

## API

Das Element fragt die Vorschläge über
`index.php?rex-api-call=search_it_autocomplete` ab. Die Parameter `q`, `mode`,
`max` und `clang` entsprechen den Attributen, mit `format=json` kommt die
Antwort als JSON-Liste. Die API lässt sich damit auch aus eigenem JavaScript
nutzen.

## Bisherige Einbindung (deprecated)

Bis Version 7 wurde Autocomplete über den Reiter „Autocomplete“ eingestellt und
mit `suggest.js` und `suggest.css` eingebunden. Beide Dateien werden weiter
mitgeliefert, bestehende Websites funktionieren ohne Änderung. Die zuletzt
gespeicherten Einstellungen (Modus, Höchstzahl, automatisches Absenden) gelten
für diese Einbindung weiter, lassen sich aber nicht mehr ändern. Mit Version 9
entfallen die beiden Dateien.

Umstellen: die beiden alten Dateien im Template durch die neuen ersetzen und das
Eingabefeld mit `<search-it-suggest>` umschließen. Die Klasse `search_it-form`
und der Feldname `search` sind dafür nicht mehr nötig.
