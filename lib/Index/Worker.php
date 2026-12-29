<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;
use FriendsOfRedaxo\SearchIt\SearchIt;
use InvalidArgumentException;
use rex;
use rex_addon;
use rex_sql;
use rex_sql_table;
use RuntimeException;
use Throwable;

/**
 * Processes the indexing queue. Only one worker runs at a time, further calls return immediately.
 */
class Worker
{
    /** Entries fetched per query, new urgent entries are picked up with the next batch. */
    private const BATCH_SIZE = 20;

    private static bool $running = false;

    private SearchIt $searchIt;

    private function __construct()
    {
        $this->searchIt = new SearchIt();
    }

    /**
     * Processes queue entries until the queue is empty or a budget is used up.
     *
     * @param int $maxSeconds time budget, 0 for no limit; a task that has been started is always finished
     * @param int $maxItems maximum number of tasks, 0 for no limit
     *
     * @return array{started: bool, done: int, failed: int}
     *      started is false if another worker is already running
     */
    public static function run(int $maxSeconds = 0, int $maxItems = 0): array
    {
        $result = ['started' => false, 'done' => 0, 'failed' => 0];

        // GET_LOCK can be taken again by the same connection, so a nested call has to be caught here
        if (self::$running || !self::acquireLock()) {
            return $result;
        }
        self::$running = true;
        $result['started'] = true;

        $worker = null;
        try {
            $worker = new self();
            $start = microtime(true);
            $items = 0;

            do {
                $jobs = Queue::next(self::BATCH_SIZE);
                foreach ($jobs as $job) {
                    if ($maxItems > 0 && $items >= $maxItems) {
                        break 2;
                    }
                    if ($maxSeconds > 0 && microtime(true) - $start >= $maxSeconds) {
                        break 2;
                    }
                    ++$items;

                    try {
                        $worker->process($job);
                    } catch (Throwable $e) {
                        // a failed task must not leave a transaction open for the following ones
                        $sql = rex_sql::factory();
                        if ($sql->inTransaction()) {
                            $sql->rollBack();
                        }
                        Queue::fail($job, $e->getMessage());
                        ++$result['failed'];
                        continue;
                    }

                    Queue::complete($job);
                    ++$result['done'];
                }
            } while ([] !== $jobs);
        } finally {
            try {
                // once per run instead of once per task
                if ($result['done'] > 0 && null !== $worker) {
                    $worker->searchIt->deleteCache();
                }
            } finally {
                self::releaseLock();
                self::$running = false;
            }
        }

        return $result;
    }

    /**
     * @param array{id: int, type: string, ref: string, clang: int, action: string, priority: int, revision: int, attempts: int} $job
     */
    private function process(array $job): void
    {
        $remove = Queue::ACTION_REMOVE === $job['action'];

        switch ($job['type']) {
            case Queue::TYPE_ARTICLE:
                $this->processArticle((int) $job['ref'], Queue::NO_CLANG === $job['clang'] ? false : $job['clang'], $remove);
                break;

            case Queue::TYPE_URL:
                $this->processUrl($job['ref'], $remove);
                break;

            case Queue::TYPE_COLUMN:
                $this->processColumn($job['ref'], $remove);
                break;

            case Queue::TYPE_MEDIA_FILE:
                $this->processMediaFile((int) $job['ref'], $remove);
                break;

            case Queue::TYPE_FILE:
                if ($remove) {
                    $this->searchIt->unindexFile($job['ref']);
                } else {
                    // a file that no longer exists is removed from the index by indexFile()
                    $this->searchIt->indexFile($job['ref']);
                }
                break;

            default:
                throw new InvalidArgumentException('Unknown queue type "' . $job['type'] . '"');
        }
    }

    private function processArticle(int $id, int|false $clang, bool $remove): void
    {
        if ($remove) {
            $this->searchIt->unindexArticle($id, $clang);
            return;
        }

        foreach ($this->searchIt->indexArticle($id, $clang) as $status) {
            if (SearchIt::ART_ERROR === $status || SearchIt::ART_NOTOK === $status) {
                throw new RuntimeException($this->searchIt->getLastIndexError());
            }
        }
    }

    private function processUrl(string $urlHash, bool $remove): void
    {
        $table = UrlAddon::getTableName();
        $url = [];
        if (!$remove && null !== $table && rex_addon::get('search_it')->getConfig('index_url_addon')) {
            $url = rex_sql::factory()->getArray(
                'SELECT `article_id`, `clang_id`, `profile_id`, `data_id` FROM `' . $table . '` WHERE `url_hash` = ? LIMIT 1',
                [$urlHash],
            );
        }

        if ([] === $url) {
            $this->searchIt->unindexURL($urlHash);
            return;
        }

        $result = $this->searchIt->indexURL($urlHash, (int) $url[0]['article_id'], (int) $url[0]['clang_id'], (int) $url[0]['profile_id'], (int) $url[0]['data_id']);
        foreach ($result as $status) {
            if (SearchIt::URL_ERROR === $status || SearchIt::URL_NOTOK === $status) {
                throw new RuntimeException($this->searchIt->getLastIndexError());
            }
        }
    }

    /**
     * Indexes all configured columns of one table row.
     */
    /**
     * Column that identifies a row of the table in the index, null if rows cannot be addressed one by one.
     */
    public static function rowIdColumn(string $table): ?string
    {
        if (rex::getTable('article') === $table) {
            return 'id';
        }
        $primaryKey = rex_sql_table::get($table)->getPrimaryKey();
        if (!is_array($primaryKey) || 1 !== count($primaryKey)) {
            return null;
        }
        return $primaryKey[0];
    }

    /**
     * @param string $ref "table|id" for a single row, the table name alone for all rows of the table
     */
    private function processColumn(string $ref, bool $remove): void
    {
        $parts = explode('|', $ref, 2);
        $table = $parts[0];
        $id = $parts[1] ?? null;
        if ('' === $table || '' === $id) {
            throw new InvalidArgumentException('Invalid column reference "' . $ref . '"');
        }

        $include = rex_addon::get('search_it')->getConfig('include');
        $columns = is_array($include) && isset($include[$table]) && is_array($include[$table]) ? $include[$table] : [];

        if (null === $id) {
            $this->processTable($table, $columns, $remove);
            return;
        }

        // a table that is no longer configured or no longer exists leaves nothing to index
        if ($remove || [] === $columns || !rex_sql_table::get($table)->exists()) {
            $this->searchIt->unindexColumnRow($table, $id);
            return;
        }

        $idColumn = self::rowIdColumn($table);
        if (null === $idColumn) {
            throw new RuntimeException('Table "' . $table . '" has no single-column primary key, its rows cannot be indexed one by one');
        }

        foreach ($columns as $column) {
            $this->searchIt->indexColumn($table, $column, $idColumn, (int) $id);
        }
    }

    /**
     * Indexes all rows of a table, for changes that cannot be narrowed down to a single row.
     *
     * @param list<string> $columns
     */
    private function processTable(string $table, array $columns, bool $remove): void
    {
        if ($remove || [] === $columns || !rex_sql_table::get($table)->exists()) {
            $sql = rex_sql::factory();
            $sql->setTable(rex::getTable(rex::getTempPrefix() . 'search_it_index'));
            $sql->setWhere(['ftable' => $table, 'texttype' => 'db_column']);
            $sql->delete();
            return;
        }

        foreach ($columns as $column) {
            $this->searchIt->indexColumn($table, $column);
        }
    }

    private function processMediaFile(int $id, bool $remove): void
    {
        $media = [];
        if (!$remove) {
            $media = rex_sql::factory()->getArray(
                'SELECT `filename`, `category_id` FROM `' . rex::getTable('media') . '` WHERE `id` = ? LIMIT 1',
                [$id],
            );
        }

        if ([] === $media) {
            $this->searchIt->unindexMediaFile($id);
            return;
        }

        $this->searchIt->indexFile('media/' . $media[0]['filename'], false, false, $id, (int) $media[0]['category_id']);
    }

    private static function acquireLock(): bool
    {
        $row = rex_sql::factory()->getArray('SELECT GET_LOCK(' . self::lockNameSql() . ', 0) AS acquired', [rex::getTablePrefix()]);
        return 1 === (int) ($row[0]['acquired'] ?? 0);
    }

    private static function releaseLock(): void
    {
        rex_sql::factory()->setQuery('SELECT RELEASE_LOCK(' . self::lockNameSql() . ')', [rex::getTablePrefix()]);
    }

    /**
     * Lock names are shared by all databases of the server, so database and table prefix belong into the name.
     */
    private static function lockNameSql(): string
    {
        return "CONCAT('search_it_worker_', MD5(CONCAT(DATABASE(), '.', ?)))";
    }
}
