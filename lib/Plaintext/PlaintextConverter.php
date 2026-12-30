<?php

namespace FriendsOfRedaxo\SearchIt\Plaintext;

use DOMDocument;
use DOMXPath;
use rex_addon;

class PlaintextConverter
{
    /** elements without content: the text of an attribute is put behind them, not into them */
    private const VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /**
     * @deprecated since 8.0: search_it applies the text preparation itself, this handler is not registered any more
     */
    public static function extensionPointHandler(\rex_extension_point $ep): array
    {
        $subject = $ep->getSubject();
        $subject = self::convert($subject, (string) (rex_addon::get('search_it')->getConfig('selectors') ?? ''));

        // the text is complete, search_it has nothing left to do
        return ['text' => $subject, 'process' => false];
    }

    public static function convert(string $text, string $remove): string
    {
        $pt = rex_addon::get('search_it');

        // always, before the steps that can be configured
        $text = self::removeCodeElements($text);

        // exclude areas first: an attribute of an excluded element must not get into the text
        $text = self::removeBySelectors($text, (string) preg_replace('~\s+~', ' ', $remove));
        $text = self::addAttributeTexts($text, (string) ($pt->getConfig('attributes') ?? ''));
        $text = self::applyRegex($text, (string) ($pt->getConfig('regex') ?? ''));

        // always, after the steps: only the tags are removed, their content stays as text
        return self::stripTags($text);
    }

    /**
     * Replaces by regular expressions: in the setting every first line is a pattern, every second its replacement.
     */
    private static function applyRegex(string $text, string $setting): string
    {
        $regex = [];
        $replacement = [];
        $odd = true;
        foreach (explode("\n", $setting) as $line) {
            if ('' !== $line) {
                if ($odd) {
                    $regex[] = trim($line);
                } else {
                    $replacement[] = $line;
                }
                $odd = !$odd;
            }
        }
        if ([] === $regex) {
            return $text;
        }

        // null on a broken pattern: then the text stays as it is
        return @preg_replace($regex, $replacement, $text) ?? $text;
    }

    /**
     * Removes the tags and keeps their content. Block elements end a line, so that their texts do not
     * run together and paragraphs stay recognisable. Inline elements vanish without a trace, a word with
     * markup inside stays one word. Entities become characters.
     */
    public static function stripTags(string $text): string
    {
        $text = preg_replace('~</?(?:address|article|aside|blockquote|br|caption|center|dd|details|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|isindex|li|main|menu|nav|noframes|noscript|ol|option|p|pre|section|summary|table|tr|ul)\b[^>]*>~siu', "\n", $text) ?? $text;
        // table cells and marked changes stand next to each other
        $text = preg_replace('~</?(?:td|th|del|ins)\b[^>]*>~siu', ' ', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        // a soft hyphen (&shy;) inside a word would keep the word from being found
        $text = str_replace("\u{00AD}", '', $text);
        // one space between words, one line break between lines
        $text = preg_replace('~[^\S\n]+~u', ' ', $text) ?? $text;
        $text = preg_replace('~ ?\n[ \n]*~', "\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Removes head, script and style together with their content: program code and formatting are
     * no text to search in. Tags alone are removed later, their content would stay.
     */
    public static function removeCodeElements(string $html): string
    {
        // null on invalid UTF-8: then the text stays as it is
        return preg_replace('~<(head|script|style)\b.*?</\1\s*>~siu', '', $html) ?? $html;
    }

    /**
     * Puts the values of attributes into the text, e.g. the alt text of images: they would be lost
     * when the tags are removed.
     *
     * @param string $selectors comma separated, each ending with the attribute: "img[alt], a[title], [aria-label]"
     */
    public static function addAttributeTexts(string $html, string $selectors): string
    {
        if ('' === trim($selectors) || '' === trim($html)) {
            return $html;
        }

        $rules = [];
        foreach (explode(',', $selectors) as $selector) {
            $selector = trim($selector);
            if (1 !== preg_match('~\[([a-zA-Z0-9_:-]+)\]$~', $selector, $match)) {
                continue;
            }
            $xpathExpr = self::cssToXPath($selector);
            if (null !== $xpathExpr) {
                $rules[] = [$xpathExpr, $match[1]];
            }
        }
        if ([] === $rules) {
            return $html;
        }

        $doc = self::loadHtml($html);
        $wrapper = $doc->documentElement;
        if (null === $wrapper) {
            return $html;
        }
        $xpath = new DOMXPath($doc);

        $found = false;
        foreach ($rules as [$xpathExpr, $attribute]) {
            $nodes = $xpath->query($xpathExpr);
            if (false === $nodes) {
                continue;
            }
            foreach (iterator_to_array($nodes) as $node) {
                if (!$node instanceof \DOMElement || $node->isSameNode($wrapper)) {
                    continue;
                }
                $value = trim($node->getAttribute($attribute));
                if ('' === $value) {
                    continue;
                }
                $textNode = $doc->createTextNode(' ' . $value . ' ');
                if (in_array(strtolower($node->nodeName), self::VOID_ELEMENTS, true)) {
                    $node->parentNode->insertBefore($textNode, $node->nextSibling);
                } else {
                    $node->appendChild($textNode);
                }
                $found = true;
            }
        }
        if (!$found) {
            return $html;
        }

        return self::saveHtml($doc);
    }

    /**
     * Parses a piece of HTML inside a wrapper element. Without the wrapper the parser makes the first
     * element the root of all the others, and text between the elements gets lost.
     */
    private static function loadHtml(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        // suppress warnings for malformed HTML, use UTF-8
        @$doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        return $doc;
    }

    /**
     * The HTML of a document parsed by loadHtml(), without the wrapper.
     */
    private static function saveHtml(DOMDocument $doc): string
    {
        $result = '';
        foreach ($doc->documentElement->childNodes ?? [] as $child) {
            $result .= $doc->saveHTML($child);
        }

        return $result;
    }

    /**
     * Remove HTML elements matching CSS selectors using DOMDocument.
     */
    private static function removeBySelectors(string $html, string $selectors): string
    {
        if (empty(trim($selectors)) || empty(trim($html))) {
            return $html;
        }

        $doc = self::loadHtml($html);
        $wrapper = $doc->documentElement;
        if (null === $wrapper) {
            return $html;
        }
        $xpath = new DOMXPath($doc);

        foreach (explode(',', $selectors) as $selector) {
            $selector = trim($selector);
            if ($selector === '') {
                continue;
            }

            $xpathExpr = self::cssToXPath($selector);
            if ($xpathExpr === null) {
                continue;
            }

            $nodes = $xpath->query($xpathExpr);
            if ($nodes === false) {
                continue;
            }

            // Collect nodes first, then remove (avoid modifying DOM during iteration)
            $toRemove = [];
            foreach ($nodes as $node) {
                if (!$node->isSameNode($wrapper)) {
                    $toRemove[] = $node;
                }
            }
            foreach ($toRemove as $node) {
                $node->parentNode->removeChild($node);
            }
        }

        return trim(self::saveHtml($doc));
    }

    /**
     * Convert a simple CSS selector to an XPath expression.
     *
     * Supports: tag, .class, #id, tag.class, tag#id,
     * [attr], [attr=value], tag[attr], descendant selectors (space),
     * and combinations thereof.
     */
    private static function cssToXPath(string $selector): ?string
    {
        $selector = trim($selector);
        if ($selector === '') {
            return null;
        }

        // Handle descendant selectors (space-separated parts)
        $parts = preg_split('~\s+~', $selector);
        if (count($parts) > 1) {
            $xpathParts = [];
            foreach ($parts as $part) {
                $converted = self::cssSingleToXPath($part);
                if ($converted === null) {
                    return null;
                }
                $xpathParts[] = $converted;
            }
            return '//' . implode('//', $xpathParts);
        }

        $converted = self::cssSingleToXPath($selector);
        return $converted !== null ? '//' . $converted : null;
    }

    /**
     * Convert a single CSS selector (no spaces) to XPath.
     */
    private static function cssSingleToXPath(string $selector): ?string
    {
        // Parse: tag, #id, .class, [attr], [attr=value] and combinations
        $tag = '*';
        $conditions = [];

        // Extract tag name (must be first if present)
        if (preg_match('~^([a-zA-Z][a-zA-Z0-9]*)~', $selector, $m)) {
            $tag = $m[1];
            $selector = substr($selector, strlen($m[1]));
        }

        // Extract #id
        while (preg_match('~^#([a-zA-Z0-9_-]+)~', $selector, $m)) {
            $conditions[] = '@id="' . $m[1] . '"';
            $selector = substr($selector, strlen($m[0]));
        }

        // Extract .class (multiple allowed)
        while (preg_match('~^\.([a-zA-Z0-9_-]+)~', $selector, $m)) {
            $conditions[] = 'contains(concat(" ", normalize-space(@class), " "), " ' . $m[1] . ' ")';
            $selector = substr($selector, strlen($m[0]));
        }

        // Extract [attr] and [attr=value]
        while (preg_match('~^\[([a-zA-Z0-9_-]+)(?:=["\']?([^"\'\]]*)["\']?)?\]~', $selector, $m)) {
            if (isset($m[2])) {
                $conditions[] = '@' . $m[1] . '="' . $m[2] . '"';
            } else {
                $conditions[] = '@' . $m[1];
            }
            $selector = substr($selector, strlen($m[0]));
        }

        if (!empty($conditions)) {
            return $tag . '[' . implode(' and ', $conditions) . ']';
        }

        return $tag;
    }
}
