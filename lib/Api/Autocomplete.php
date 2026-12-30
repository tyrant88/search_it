<?php

namespace FriendsOfRedaxo\SearchIt\Api;

use FriendsOfRedaxo\SearchIt\Helper\ColognePhonetic;
use FriendsOfRedaxo\SearchIt\SearchIt;
use rex;
use rex_addon;
use rex_api_function;
use rex_article;
use rex_clang;
use rex_response;
use rex_sql;

/**
 * Suggestions for a search field.
 *
 * Request parameters:
 * - q: the text typed in
 * - mode: keywords, highlightedtext or articlename
 * - max: the highest number of suggestions, at most MAX_SUGGESTIONS
 * - clang: the language, the current one without it
 * - format: json for a JSON list. Without it the answer is one suggestion per line, which is what the
 *   deprecated suggest.js expects.
 *
 * Without mode and max the values saved by the former settings page apply.
 */
class Autocomplete extends rex_api_function
{
    public const MODES = ['keywords', 'highlightedtext', 'articlename'];
    public const MAX_SUGGESTIONS = 50;

    protected $published = true;

    function execute()
    {
        $addOn = rex_addon::get('search_it');

        $q = trim(rex_request('q', 'string', ''));
        $json = 'json' === rex_request('format', 'string', '');

        // the endpoint is public: nothing from the request is used unchecked
        $mode = rex_request('mode', 'string', '');
        if (!in_array($mode, self::MODES, true)) {
            $mode = (string) $addOn->getConfig('modus');
        }
        if (!in_array($mode, self::MODES, true)) {
            $mode = 'keywords';
        }

        $max = rex_request('max', 'int', 0);
        if ($max < 1) {
            $max = (int) $addOn->getConfig('maxSuggestion');
        }
        $max = max(1, min(self::MAX_SUGGESTIONS, $max ?: 10));

        $clang = rex_request('clang', 'int', rex_clang::getCurrentId());
        if (!rex_clang::exists($clang)) {
            $clang = rex_clang::getCurrentId();
        }

        if ('' === $q) {
            $this->send($json ? [] : 'empty q', $json);
        }

        $suggestions = 'keywords' === $mode
            ? $this->getKeywords($q, $max, $clang, (int) $addOn->getConfig('similarwordsmode'))
            : $this->getHits($q, $max, $clang, $mode);

        if ($json) {
            // plain text: the client marks the typed text itself
            $suggestions = array_map(static fn (string $text): string => trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $suggestions);
            $this->send(array_values(array_unique(array_filter($suggestions, static fn (string $text): bool => '' !== $text))), true);
        }

        $this->send($suggestions ? implode("\n", $suggestions) . "\n" : '', false);
    }

    /**
     * Words of the keyword index that begin with the text or sound like it. The similarity methods are
     * those of the search settings: the keyword index only holds the codes of these.
     *
     * @return list<string>
     */
    private function getKeywords(string $q, int $max, int $clang, int $similarMode): array
    {
        $params = [
            'keyword' => str_replace(['\\', '_', '%'], ['\\\\', '\_', '\%'], $q) . '%',
            'clang' => $clang,
        ];
        $where = ['keyword LIKE :keyword'];

        if ($similarMode & SearchIt::SIMILARWORDS_SOUNDEX) {
            $where[] = 'soundex = :soundex';
            $params['soundex'] = soundex($q);
        }
        if ($similarMode & SearchIt::SIMILARWORDS_METAPHONE) {
            $where[] = 'metaphone = :metaphone';
            $params['metaphone'] = metaphone($q);
        }
        if ($similarMode & SearchIt::SIMILARWORDS_COLOGNEPHONE) {
            $where[] = 'colognephone = :colognephone';
            $params['colognephone'] = ColognePhonetic::encode($q);
        }

        $rows = rex_sql::factory()->getArray(
            sprintf(
                'SELECT keyword FROM `%s` WHERE (%s) AND (clang = -1 OR clang = :clang) GROUP BY keyword ORDER BY MAX(keyword LIKE :keyword2) DESC, MAX(`count`) DESC, keyword LIMIT %d',
                rex::getTablePrefix() . rex::getTempPrefix() . 'search_it_keywords',
                implode(' OR ', $where),
                $max,
            ),
            $params + ['keyword2' => $params['keyword']],
        );

        return array_map('strval', array_column($rows, 'keyword'));
    }

    /**
     * Text passages or article names of the hits of a search.
     *
     * @return list<string>
     */
    private function getHits(string $q, int $max, int $clang, string $mode): array
    {
        $search = new SearchIt($clang);
        $search->setMaxHighlightedTextChars(20);
        $result = $search->search($q);

        $suggestions = [];
        $seen = [];
        foreach ($result['hits'] ?? [] as $hit) {
            if (count($suggestions) >= $max) {
                break;
            }

            $key = $hit['type'] . ':' . (is_array($hit['fid']) ? json_encode($hit['fid']) : $hit['fid']);
            if (isset($seen[$key])) {
                continue;
            }

            if ('db_column' === $hit['type'] && $hit['table'] === rex::getTable('article')) {
                $text = (string) $hit['article_teaser'];
            } elseif ('articlename' === $mode) {
                // only articles have a name, other hits (files, URLs, table rows) are left out
                $article = 'article' === $hit['type'] ? rex_article::get((int) $hit['fid'], $clang) : null;
                $text = $article ? $article->getName() : '';
                $seen[$key] = true;
            } else {
                $text = $hit['highlightedtext'];
                $text = is_array($text) ? implode(' ', $text) : (string) $text;
                $seen[$key] = true;
            }

            $text = trim(str_replace(["\r", "\n"], ' ', $text));
            if ('' !== $text) {
                $suggestions[] = $text;
            }
        }

        return $suggestions;
    }

    /**
     * @param list<string>|string $content
     */
    private function send(array|string $content, bool $json): never
    {
        rex_response::cleanOutputBuffers();
        // the request names no article, depending on the setup the status is 404 by now
        rex_response::setStatus(rex_response::HTTP_OK);
        if ($json) {
            rex_response::sendJson($content);
        } else {
            rex_response::sendContent($content, 'text/html; charset=utf-8');
        }
        exit;
    }
}
