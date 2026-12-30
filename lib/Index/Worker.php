<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;
use FriendsOfRedaxo\SearchIt\SearchIt;
use InvalidArgumentException;
use rex;
use rex_addon;
use rex_config;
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

    /** A task that cannot run yet is offered again after this many seconds. */
    private const POSTPONE_SECONDS = 60;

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
     * @param int|null $minPriority only tasks with at least this priority, e.g. to leave a rebuild to the cronjob
     *
     * @return array{started: bool, done: int, failed: int}
     *      started is false if another worker is already running
     */
    public static function run(int $maxSeconds = 0, int $maxItems = 0, ?int $minPriority = null): array
    {
        $result = ['started' => false, 'done' => 0, 'failed' => 0];

        // GET_LOCK can be taken again by the same connection, so a nested call has to be caught here
        if (self::$running || !self::acquireLock()) {
            return $result;
        }
        self::$running = true;
        $result['started'] = true;

        $worker = null;
        $completed = null;
        try {
            $worker = new self();
            $start = microtime(true);
            $items = 0;
            $completed = null;

            do {
                $jobs = Queue::next(self::BATCH_SIZE, $minPriority);
                foreach ($jobs as $job) {
                    if ($maxItems > 0 && $items >= $maxItems) {
                        break 2;
                    }
                    if ($maxSeconds > 0 && microtime(true) - $start >= $maxSeconds) {
                        break 2;
                    }
                    ++$items;

                    // the attempt is counted up front: a task that kills the process must not be tried forever
                    // the previous task is removed with the same commit, commits are what makes the queue slow
                    $worker->transactional(static function () use ($job, &$completed): void {
                        if (null !== $completed) {
                            Queue::complete($completed);
                            $completed = null;
                        }
                        Queue::reserve($job);
                    });

                    try {
                        $finished = $worker->process($job);
                    } catch (Throwable $e) {
                        // a failed task must not leave a transaction open for the following ones
                        $sql = rex_sql::factory();
                        if ($sql->inTransaction()) {
                            $sql->rollBack();
                        }
                        Queue::setError($job, $e->getMessage());
                        ++$result['failed'];
                        continue;
                    }

                    if (!$finished) {
                        Queue::release($job, self::POSTPONE_SECONDS);
                        continue;
                    }

                    $completed = $job;
                    ++$result['done'];
                }
            } while ([] !== $jobs);
        } finally {
            try {
                if (null !== $completed) {
                    Queue::complete($completed);
                }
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
     *
     * @return bool false if the task cannot run yet and has to be offered again later
     */
    private function process(array $job): bool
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

            case Queue::TYPE_CLEANUP:
                // orphans are removed once everything else has been processed
                if (Queue::hasOpenBesides($job['id'])) {
                    return false;
                }
                $this->searchIt->removeOrphanedIndexEntries();
                $this->removeUnseenKeywords((int) $job['id']);
                // shown in the backend, the queue is empty once a rebuild is done
                rex_config::set('search_it', 'rebuild_finished', time());
                break;

            default:
                throw new InvalidArgumentException('Unknown queue type "' . $job['type'] . '"');
        }

        return true;
    }

    /**
     * Removes the keywords whose content is gone, at the end of a complete rebuild.
     */
    private function removeUnseenKeywords(int $cleanupId): void
    {
        // an entry that was given up has not stored its keywords again, they would be lost although it is still indexed
        if (Queue::countFailed() > 0) {
            return;
        }

        // the rebuild started when its cleanup entry was created, a second start does not change that
        $row = rex_sql::factory()->getArray('SELECT `createdate` FROM `' . Queue::getTable() . '` WHERE `id` = ?', [$cleanupId]);
        if (!isset($row[0]['createdate'])) {
            return;
        }

        $this->searchIt->removeUnseenKeywords((string) $row[0]['createdate']);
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
     * @param string $ref "table|id" for a single row, "table|from-to" for a range of row ids,
     *      the table name alone for all rows of the table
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
        $columns = is_array($include) && isset($include[$table]) && is_array($include[$table]) ? array_values($include[$table]) : [];
        $indexable = !$remove && [] !== $columns && rex_sql_table::get($table)->exists();

        if (null === $id) {
            $this->processTable($table, $columns, $indexable);
            return;
        }

        $range = null;
        if (1 === preg_match('/^(\d+)-(\d+)$/', $id, $match)) {
            $range = [(int) $match[1], (int) $match[2]];
        }

        // a table that is no longer configured or no longer exists leaves nothing to index
        if (!$indexable) {
            if (null === $range) {
                $this->searchIt->unindexColumnRow($table, $id);
            }
            // the entries of a range are removed by the cleanup
            return;
        }

        $idColumn = self::rowIdColumn($table);
        if (null === $idColumn) {
            throw new RuntimeException('Table "' . $table . '" has no single-column primary key, its rows cannot be indexed one by one');
        }

        if (null === $range) {
            foreach ($columns as $column) {
                $this->searchIt->indexColumn($table, $column, $idColumn, (int) $id);
            }
            return;
        }

        // one commit for the whole range, indexColumn() joins the open transaction
        $this->transactional(function () use ($range, $columns, $table, $idColumn): void {
            foreach ($columns as $column) {
                $this->searchIt->indexColumn($table, $column, $idColumn, $range);
            }
        });
    }

    /**
     * Indexes all rows of a table at once, for tables whose rows cannot be addressed one by one.
     *
     * @param list<string> $columns
     */
    private function processTable(string $table, array $columns, bool $indexable): void
    {
        if (!$indexable) {
            $sql = rex_sql::factory();
            $sql->setTable(rex::getTable(rex::getTempPrefix() . 'search_it_index'));
            $sql->setWhere(['ftable' => $table, 'texttype' => 'db_column']);
            $sql->delete();
            return;
        }

        // old and new entries are swapped with the commit, the table never disappears from the index
        $this->transactional(function () use ($columns, $table): void {
            foreach ($columns as $column) {
                $this->searchIt->indexColumn($table, $column);
            }
        });
    }

    private function transactional(callable $callback): void
    {
        $sql = rex_sql::factory();
        $ownTransaction = !$sql->inTransaction();
        if ($ownTransaction) {
            $sql->beginTransaction();
        }
        try {
            $callback();
            if ($ownTransaction) {
                $sql->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $sql->inTransaction()) {
                $sql->rollBack();
            }
            throw $e;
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

    /**
     * Whether a worker is processing the queue right now, in this or in another process.
     */
    public static function isRunning(): bool
    {
        if (self::$running) {
            return true;
        }
        $row = rex_sql::factory()->getArray('SELECT IS_FREE_LOCK(' . self::lockNameSql() . ') AS free', [rex::getTablePrefix()]);
        return 1 !== (int) ($row[0]['free'] ?? 1);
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
