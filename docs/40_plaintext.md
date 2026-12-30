# Textaufbereitung

Die Textaufbereitung bestimmt, was vom Inhalt in den durchsuchten Text kommt.
Sie wirkt auf alles, was indexiert wird: Artikel, URLs des URL-Addons,
Datenbankspalten und Dateien. Bis Version 7 hieß sie „Plaintext“.

## Was immer passiert

- **Zuerst:** `head`, `<script>` und `<style>` werden samt Inhalt entfernt. Ihr
  Inhalt ist Programmcode und Formatierung, kein Text zum Durchsuchen.
- **Zum Schluss:**
    - Alle HTML-Tags werden entfernt, ihr Inhalt bleibt als Text erhalten. Aus
      `<p>Ein <b>Wort</b></p>` wird „Ein Wort“.
    - Absätze, Überschriften, Listenpunkte und Zeilenumbrüche bleiben als Zeilen
      erkennbar. Daran trennt die Hervorhebung nach Absätzen.
    - Auszeichnung innerhalb eines Wortes trennt das Wort nicht: Aus
      `REDAXO<b>-Artikel</b>` wird „REDAXO-Artikel“.
    - HTML-Entities werden in Zeichen umgewandelt, weiche Trennzeichen (`&shy;`)
      entfernt.

Dazwischen liegen drei Schritte, die sich einstellen lassen. Sie laufen in der
Reihenfolge, in der sie hier stehen, und nur, soweit sie ausgefüllt sind. Nach
einer Änderung muss der Index neu aufgebaut werden.

Bis Version 7 ließ sich die Textaufbereitung ein- und ausschalten, und es gab
zwei leicht verschiedene Umwandlungen. Seit Version 8 gibt es nur noch diese
eine.

## Bereiche per HTML-Tags und CSS-Selektoren ausschließen

Alle Elemente, auf die die Angaben passen, werden nicht indexiert, samt Inhalt.
Mehrere Angaben werden mit Komma getrennt:

```text
nav, footer, .donotsearch
```

Unterstützt werden Elementnamen, Klassen (`.klasse`), IDs (`#id`), Attribute
(`[attr]`, `[attr=wert]`), Kombinationen daraus (`div.klasse`) und Nachfahren
(`main aside`).

## Attribute mit aufnehmen

Beim Entfernen der HTML-Tags am Schluss gehen Attribute verloren, zum Beispiel der
Alt-Text eines Bildes. Hier lässt sich angeben, welche Attribute als Text mit
indexiert werden. Jede Angabe endet mit dem Attribut in eckigen Klammern:

```text
img[alt], a[title], [aria-label]
```

- `img[alt]` nimmt die Alt-Texte von Bildern auf,
- `a[title]` die Titel von Links,
- `[aria-label]` das Attribut an jedem Element.

Vor den eckigen Klammern gelten dieselben Selektoren wie oben, z. B.
`main img[alt]`.

Das Feld ist standardmäßig leer: Alt-Texte und Titel wiederholen oft den
sichtbaren Text. Attribute aus ausgeschlossenen Bereichen bleiben außen vor.

## Reguläre Ausdrücke

Immer zwei Zeilen bestimmen eine Ersetzungsregel. Die erste enthält den
regulären Ausdruck (mit Begrenzungszeichen), die zweite den einzufügenden
Inhalt.

```text
~<h1>.+</h1>~
(Leerzeile)
~abc~
d
```

Dieses Beispiel entfernt alle h1-Überschriften und ersetzt alle Vorkommen von
„abc“ durch „d“.

## Für Entwickler

Eigener Code kann sich am Extension Point `SEARCH_IT_PLAINTEXT` einklinken. Er
bekommt den unbearbeiteten Inhalt und gibt entweder geänderten Inhalt zurück,
auf den die Textaufbereitung danach wie gewohnt angewendet wird, oder ein Array
`['text' => $fertigerText, 'process' => false]`, wenn er den Text selbst fertig
aufbereitet hat.

Die Klasse hinter der Textaufbereitung ist
`FriendsOfRedaxo\SearchIt\Plaintext\PlaintextConverter`.
