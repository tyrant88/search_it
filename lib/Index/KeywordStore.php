<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use FriendsOfRedaxo\SearchIt\Helper\ColognePhonetic;
use FriendsOfRedaxo\SearchIt\SearchIt;
use rex;
use rex_sql;
use rex_sql_exception;

class KeywordStore
{
    /**
     * "lastseen" of a keyword is only renewed when it is older than this many hours: a rebuild would
     * otherwise write every keyword of every entry again. removeUnseenKeywords() allows for the same span.
     */
    private const LASTSEEN_HOURS = 1;

    private int $similarwordsMode;
    private array $blacklist;
    private array $stopwords;
    private int $mysqlInsertChunkSize;

    public function __construct(int $similarwordsMode, array $blacklist, array $stopwords, int $mysqlInsertChunkSize = 100)
    {
        $this->similarwordsMode = $similarwordsMode;
        $this->blacklist = $blacklist;
        $this->stopwords = $stopwords;
        $this->mysqlInsertChunkSize = $mysqlInsertChunkSize;
    }

    private static function getTempTablePrefix(): string
    {
        static $tempTablePrefix = null;
        if ($tempTablePrefix === null) {
            $tempTablePrefix = rex::getTablePrefix() . rex::getTempPrefix();
        }
        return $tempTablePrefix;
    }

    /**
     * Stores keywords for similarity search.
     *
     * @param array $keywords Array of ['search' => string, 'clang' => int|false]
     * @param bool $doCount Whether to increment the count on duplicate
     *
     * A keyword that is already stored gets the codes of the current similarity settings: after the
     * settings changed the keyword index does not have to be emptied, a rebuild renews every keyword.
     */
    public function storeKeywords(array $keywords, bool $doCount = true): void
    {
        $simWordsSQL = rex_sql::factory();
        $simWords = [];
        $excluded = array_flip(array_merge($this->blacklist, $this->stopwords));
        foreach ($keywords as $keyword) {
            $clang = (isset($keyword['clang']) && $keyword['clang'] !== false) ? (int) $keyword['clang'] : -1;
            $lowerKeyword = mb_strtolower($keyword['search'], 'UTF-8');

            // without counting, repeated keywords would only produce the same row again
            $key = $clang . '|' . $lowerKeyword;
            if (!$doCount && isset($simWords[$key])) {
                continue;
            }

            if (!isset($excluded[$lowerKeyword]) && !is_numeric($keyword['search'])) {
                $soundex = ($this->similarwordsMode & SearchIt::SIMILARWORDS_SOUNDEX) ? soundex($keyword['search']) : '';
                $metaphone = ($this->similarwordsMode & SearchIt::SIMILARWORDS_METAPHONE) ? metaphone($keyword['search']) : '';
                $colognephone = ($this->similarwordsMode & SearchIt::SIMILARWORDS_COLOGNEPHONE) ? ColognePhonetic::encode($keyword['search']) : '';

                $row = sprintf(
                    "(%s, %s, %s, %s, %s, NOW())",
                    $simWordsSQL->escape($keyword['search']),
                    $simWordsSQL->escape($soundex !== '0000' ? $soundex : ''),
                    $simWordsSQL->escape($metaphone),
                    $simWordsSQL->escape($colognephone),
                    $clang
                );
                if ($doCount) {
                    $simWords[] = $row;
                } else {
                    $simWords[$key] = $row;
                }
            }
        }
        $simWords = array_values($simWords);

        if (!empty($simWords)) {
            $simWordsTeile = array_chunk($simWords, $this->mysqlInsertChunkSize);
            foreach ($simWordsTeile as $simWordsTeil) {
                $query = sprintf(
                    "INSERT INTO `%s`
                    (keyword, soundex, metaphone, colognephone, clang, lastseen)
                    VALUES
                    %s
                    ON DUPLICATE KEY UPDATE count = count + %d,
                        soundex = VALUES(soundex), metaphone = VALUES(metaphone), colognephone = VALUES(colognephone),
                        lastseen = IF(lastseen IS NULL OR lastseen < NOW() - INTERVAL %d HOUR, NOW(), lastseen)",
                    self::getTempTablePrefix() . 'search_it_keywords',
                    implode(',', $simWordsTeil),
                    $doCount ? 1 : 0,
                    self::LASTSEEN_HOURS
                );

                for ($attempt = 1; $attempt <= 3; ++$attempt) {
                    try {
                        $simWordsSQL->setQuery($query);
                        break;
                    } catch (rex_sql_exception $e) {
                        if ($attempt < 3 && str_contains($e->getMessage(), 'Deadlock')) {
                            usleep(50_000 * $attempt);
                            continue;
                        }
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * Deletes the keywords that have not been stored again since a complete rebuild started: their
     * content is gone. Words typed into the search that occur nowhere are removed as well.
     *
     * @param string $rebuildStart date and time of the database (Y-m-d H:i:s)
     * @return int number of deleted keywords
     */
    public function removeUnseenKeywords(string $rebuildStart): int
    {
        $sql = rex_sql::factory();
        $sql->setQuery(
            sprintf(
                'DELETE FROM `%s` WHERE lastseen IS NULL OR lastseen < :start - INTERVAL %d HOUR',
                self::getTempTablePrefix() . 'search_it_keywords',
                self::LASTSEEN_HOURS,
            ),
            ['start' => $rebuildStart],
        );
        return (int) $sql->getRows();
    }
}
