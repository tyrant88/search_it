<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use FriendsOfRedaxo\SearchIt\Helper\FileHelper;
use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;
use rex;
use rex_addon;
use rex_config;
use rex_logger;
use rex_sql;
use rex_sql_table;
use Throwable;

/**
 * Queues everything that belongs into the index. The index is not emptied: every entry replaces its own
 * target, a final cleanup entry removes what no longer has a target.
 */
class Rebuild
{
    public const PART_ARTICLES = 'articles';
    public const PART_URLS = 'urls';
    public const PART_COLUMNS = 'columns';
    public const PART_FILES = 'files';

    /** Table rows indexed by one queue entry. */
    private const ROWS_PER_ENTRY = 200;

    /**
     * Queues all targets of the given parts, all parts if none are given. A complete rebuild ends with a cleanup.
     *
     * @param list<self::PART_*> $parts
     * @return int number of queued entries
     */
    public static function enqueue(array $parts = []): int
    {
        $complete = [] === $parts;
        if ($complete) {
            $parts = [self::PART_ARTICLES, self::PART_URLS, self::PART_COLUMNS, self::PART_FILES];
        }

        $count = 0;

        // one commit for all entries instead of one per entry
        $sql = rex_sql::factory();
        $ownTransaction = !$sql->inTransaction();
        if ($ownTransaction) {
            $sql->beginTransaction();
        }
        try {
            foreach ($parts as $part) {
                $count += match ($part) {
                    self::PART_ARTICLES => self::enqueueArticles(),
                    self::PART_URLS => self::enqueueUrls(),
                    self::PART_COLUMNS => self::enqueueColumns(),
                    self::PART_FILES => self::enqueueFiles(),
                };
            }
            if ($complete) {
                Queue::add(Queue::TYPE_CLEANUP, 'index', null, Queue::ACTION_INDEX, Queue::PRIORITY_CLEANUP);
                ++$count;
            }
            if ($ownTransaction) {
                $sql->commit();
            }
            if ($complete) {
                // basis for the progress shown in the backend
                rex_config::set('search_it', 'rebuild_total', self::countOpen());
                // not only at the end of the request, it may go on working for a while
                rex_config::save();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $sql->inTransaction()) {
                $sql->rollBack();
            }
            throw $e;
        }

        return $count;
    }

    /**
     * Number of entries of a rebuild that still have to be processed.
     */
    public static function countOpen(): int
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT COUNT(*) AS cnt FROM `' . Queue::getTable() . '` WHERE `priority` <= ' . Queue::PRIORITY_REBUILD . ' AND `attempts` < ' . Queue::MAX_ATTEMPTS,
        );
        return (int) $rows[0]['cnt'];
    }

    /**
     * Progress of a complete rebuild, null if none is running.
     *
     * @return array{total: int, open: int}|null
     */
    public static function getProgress(): ?array
    {
        $open = self::countOpen();
        if (0 === $open) {
            return null;
        }
        return ['total' => max($open, (int) rex_config::get('search_it', 'rebuild_total', 0)), 'open' => $open];
    }

    private static function enqueueArticles(): int
    {
        // offline articles are not queued one by one, the cleanup removes their entries
        $where = rex_addon::get('search_it')->getConfig('indexoffline') ? '`status` IN (0, 1)' : '`status` = 1';
        $rows = rex_sql::factory()->getArray(
            'SELECT `id`, `clang_id` FROM `' . rex::getTable('article') . '` WHERE ' . $where . ' ORDER BY `id`, `clang_id`',
        );
        foreach ($rows as $row) {
            self::add(Queue::TYPE_ARTICLE, (int) $row['id'], (int) $row['clang_id']);
        }
        return count($rows);
    }

    private static function enqueueUrls(): int
    {
        if (!rex_addon::get('search_it')->getConfig('index_url_addon') || !UrlAddon::isAvailable()) {
            return 0;
        }

        $rows = rex_sql::factory()->getArray('SELECT `url_hash` FROM `' . UrlAddon::getTableName() . '` ORDER BY `id`');
        $count = 0;
        foreach ($rows as $row) {
            $count += self::add(Queue::TYPE_URL, (string) $row['url_hash']);
        }
        return $count;
    }

    private static function enqueueColumns(): int
    {
        $include = rex_addon::get('search_it')->getConfig('include');
        if (!is_array($include)) {
            return 0;
        }

        $count = 0;
        foreach ($include as $table => $columns) {
            if (!is_array($columns) || [] === $columns || !rex_sql_table::get($table)->exists()) {
                continue;
            }

            $ids = null;
            $idColumn = Worker::rowIdColumn($table);
            if (null !== $idColumn) {
                $sql = rex_sql::factory();
                $ids = array_column($sql->getArray(
                    'SELECT DISTINCT ' . $sql->escapeIdentifier($idColumn) . ' AS id FROM ' . $sql->escapeIdentifier($table) . ' ORDER BY 1',
                ), 'id');
                foreach ($ids as $id) {
                    // ranges need whole numbers
                    if (!is_numeric($id) || (string) (int) $id !== (string) $id || (int) $id <= 0) {
                        $ids = null;
                        break;
                    }
                }
            }

            if (null === $ids) {
                // rows cannot be addressed: the table is indexed by a single entry
                $count += self::add(Queue::TYPE_COLUMN, (string) $table);
                continue;
            }

            foreach (array_chunk($ids, self::ROWS_PER_ENTRY) as $chunk) {
                $count += self::add(Queue::TYPE_COLUMN, Queue::columnRef($table, (int) $chunk[0] . '-' . (int) $chunk[count($chunk) - 1]));
            }
        }
        return $count;
    }

    private static function enqueueFiles(): int
    {
        $si = rex_addon::get('search_it');
        $extensions = is_array($si->getConfig('fileextensions')) ? $si->getConfig('fileextensions') : [];
        $count = 0;

        if ($si->getConfig('indexmediapool')) {
            $rows = rex_sql::factory()->getArray('SELECT `id`, `filename` FROM `' . rex::getTable('media') . '` ORDER BY `id`');
            foreach ($rows as $row) {
                if ([] !== $extensions && !in_array(pathinfo((string) $row['filename'], PATHINFO_EXTENSION), $extensions)) {
                    continue;
                }
                $count += self::add(Queue::TYPE_MEDIA_FILE, (int) $row['id']);
            }
        }

        $directories = is_array($si->getConfig('indexfolders')) ? $si->getConfig('indexfolders') : [];
        foreach ($directories as $directory) {
            foreach (FileHelper::getFiles($directory, $extensions) as $filename) {
                // $filename is a path starting with a slash
                $count += self::add(Queue::TYPE_FILE, substr($filename, 1));
            }
        }

        return $count;
    }

    /**
     * @return int 1 if the entry was queued, 0 if it had to be skipped
     */
    private static function add(string $type, int|string $ref, ?int $clang = null): int
    {
        try {
            Queue::add($type, $ref, $clang, Queue::ACTION_INDEX, Queue::PRIORITY_REBUILD);
            return 1;
        } catch (\InvalidArgumentException $e) {
            // e.g. a path that is too long for the queue
            rex_logger::logException($e);
            return 0;
        }
    }
}
