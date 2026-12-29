<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use InvalidArgumentException;
use rex;
use rex_sql;
use Throwable;

/**
 * Persistent queue of indexing tasks.
 *
 * Every target (article, URL, table row, file) is queued only once: adding it again merges into the open entry.
 */
class Queue
{
    public const TYPE_ARTICLE = 'article';
    public const TYPE_URL = 'url';
    public const TYPE_COLUMN = 'column';
    public const TYPE_MEDIA_FILE = 'media_file';
    public const TYPE_FILE = 'file';
    public const TYPE_CLEANUP = 'cleanup';

    public const ACTION_INDEX = 'index';
    public const ACTION_REMOVE = 'remove';

    /** Changes made by editors are processed before a full rebuild. */
    public const PRIORITY_EDIT = 10;
    public const PRIORITY_REBUILD = 5;
    public const PRIORITY_CLEANUP = 0;

    /** After this many failed attempts an entry stays in the queue as failed. */
    public const MAX_ATTEMPTS = 5;

    /** Stored in the clang column for targets without a language, NULL would defeat the unique key. */
    public const NO_CLANG = -1;

    /** Error text of an entry that is being processed, it stays if the process dies. */
    public const RESERVED_ERROR = 'Processing was started but did not finish (timeout or fatal error?)';

    private const MAX_REF_LENGTH = 191;

    /** Minutes to wait after the first, second, third ... failed attempt. */
    private const BACKOFF_MINUTES = [1, 5, 30];

    public static function getTable(): string
    {
        return rex::getTable(rex::getTempPrefix() . 'search_it_queue');
    }

    /**
     * Reference of a table row for entries of type "column".
     */
    public static function columnRef(string $table, int|string $id): string
    {
        return $table . '|' . $id;
    }

    /**
     * Adds a task. If the target is already queued, the open entry takes the new action and the higher
     * priority, its revision is increased and its failed attempts are reset.
     */
    public static function add(string $type, int|string $ref, ?int $clang = null, string $action = self::ACTION_INDEX, int $priority = self::PRIORITY_EDIT): void
    {
        $ref = (string) $ref;
        if ('' === $ref || mb_strlen($ref) > self::MAX_REF_LENGTH) {
            throw new InvalidArgumentException('search_it queue: reference must have 1 to ' . self::MAX_REF_LENGTH . ' characters, got "' . $ref . '"');
        }
        if (self::ACTION_INDEX !== $action && self::ACTION_REMOVE !== $action) {
            throw new InvalidArgumentException('search_it queue: unknown action "' . $action . '"');
        }

        rex_sql::factory()->setQuery(
            'INSERT INTO `' . self::getTable() . '`
                (`type`, `ref`, `clang`, `action`, `priority`, `revision`, `attempts`, `last_error`, `available_at`, `createdate`)
            VALUES
                (:type, :ref, :clang, :action, :priority, 1, 0, NULL, NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                `action` = :action_new,
                `priority` = GREATEST(`priority`, :priority_new),
                `revision` = `revision` + 1,
                `attempts` = 0,
                `last_error` = NULL,
                `available_at` = NOW()',
            [
                'type' => $type,
                'ref' => $ref,
                'clang' => $clang ?? self::NO_CLANG,
                'action' => $action,
                'priority' => $priority,
                'action_new' => $action,
                'priority_new' => $priority,
            ],
        );
    }

    /**
     * Adds a task for each reference, see add().
     *
     * @param list<int|string> $refs
     */
    public static function addMany(string $type, array $refs, ?int $clang = null, string $action = self::ACTION_INDEX, int $priority = self::PRIORITY_EDIT): void
    {
        if ([] === $refs) {
            return;
        }

        // one commit for all rows instead of one per row
        $sql = rex_sql::factory();
        $ownTransaction = !$sql->inTransaction();
        if ($ownTransaction) {
            $sql->beginTransaction();
        }
        try {
            foreach ($refs as $ref) {
                self::add($type, $ref, $clang, $action, $priority);
            }
            if ($ownTransaction) {
                $sql->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction) {
                $sql->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Whether at least one entry is waiting to be processed right now.
     */
    public static function hasDue(): bool
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT 1 FROM `' . self::getTable() . '` WHERE `available_at` <= NOW() AND `attempts` < ' . self::MAX_ATTEMPTS . ' LIMIT 1',
        );
        return [] !== $rows;
    }

    /**
     * Returns the next entries that are due, most urgent first. Failed entries are skipped.
     *
     * @param int|null $minPriority only entries with at least this priority
     *
     * @return list<array{id: int, type: string, ref: string, clang: int, action: string, priority: int, revision: int, attempts: int}>
     */
    public static function next(int $limit, ?int $minPriority = null): array
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT `id`, `type`, `ref`, `clang`, `action`, `priority`, `revision`, `attempts`
            FROM `' . self::getTable() . '`
            WHERE `available_at` <= NOW() AND `attempts` < ' . self::MAX_ATTEMPTS
            . (null === $minPriority ? '' : ' AND `priority` >= ' . $minPriority) . '
            ORDER BY `priority` DESC, `id` ASC
            LIMIT ' . max(1, $limit),
        );

        $jobs = [];
        foreach ($rows as $row) {
            $jobs[] = [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'ref' => (string) $row['ref'],
                'clang' => (int) $row['clang'],
                'action' => (string) $row['action'],
                'priority' => (int) $row['priority'],
                'revision' => (int) $row['revision'],
                'attempts' => (int) $row['attempts'],
            ];
        }
        return $jobs;
    }

    /**
     * Removes a processed entry, unless its target was queued again in the meantime.
     *
     * @param array{id: int, revision: int} $job
     * @return bool false if the entry stays in the queue and has to be processed once more
     */
    public static function complete(array $job): bool
    {
        $sql = rex_sql::factory();
        $sql->setQuery(
            'DELETE FROM `' . self::getTable() . '` WHERE `id` = :id AND `revision` = :revision',
            ['id' => $job['id'], 'revision' => $job['revision']],
        );
        return $sql->getRows() > 0;
    }

    /**
     * Notes a failed attempt and postpones the entry. An entry that was queued again in the meantime is left
     * untouched, it starts over with the new revision.
     *
     * @param array{id: int, revision: int, attempts: int} $job
     */
    public static function fail(array $job, string $error): void
    {
        $backoff = self::BACKOFF_MINUTES[min($job['attempts'], count(self::BACKOFF_MINUTES) - 1)];

        rex_sql::factory()->setQuery(
            'UPDATE `' . self::getTable() . '`
            SET `attempts` = `attempts` + 1, `last_error` = :error, `available_at` = DATE_ADD(NOW(), INTERVAL ' . $backoff . ' MINUTE)
            WHERE `id` = :id AND `revision` = :revision',
            ['error' => mb_substr($error, 0, 2000), 'id' => $job['id'], 'revision' => $job['revision']],
        );
    }

    /**
     * Counts an attempt before the task is processed. If the process dies meanwhile (timeout, fatal error),
     * the entry is not tried over and over again but runs into the backoff like any failed task.
     *
     * @param array{id: int, revision: int, attempts: int} $job
     */
    public static function reserve(array $job): void
    {
        self::fail($job, self::RESERVED_ERROR);
    }

    /**
     * Stores the reason why a reserved task failed.
     *
     * @param array{id: int, revision: int} $job
     */
    public static function setError(array $job, string $error): void
    {
        rex_sql::factory()->setQuery(
            'UPDATE `' . self::getTable() . '` SET `last_error` = :error WHERE `id` = :id AND `revision` = :revision',
            ['error' => mb_substr($error, 0, 2000), 'id' => $job['id'], 'revision' => $job['revision']],
        );
    }

    /**
     * Puts a reserved task back without counting the attempt, it becomes due again after the given seconds.
     *
     * @param array{id: int, revision: int, attempts: int} $job
     */
    public static function release(array $job, int $seconds): void
    {
        rex_sql::factory()->setQuery(
            'UPDATE `' . self::getTable() . '`
            SET `attempts` = :attempts, `last_error` = NULL, `available_at` = DATE_ADD(NOW(), INTERVAL ' . max(0, $seconds) . ' SECOND)
            WHERE `id` = :id AND `revision` = :revision',
            ['attempts' => $job['attempts'], 'id' => $job['id'], 'revision' => $job['revision']],
        );
    }

    /**
     * Whether entries other than the given one still have to be processed.
     */
    public static function hasOpenBesides(int $id): bool
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT 1 FROM `' . self::getTable() . '` WHERE `id` <> ? AND `attempts` < ' . self::MAX_ATTEMPTS . ' LIMIT 1',
            [$id],
        );
        return [] !== $rows;
    }

    /**
     * Number of entries that still have to be processed, including those waiting for a retry.
     */
    public static function countOpen(): int
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT COUNT(*) AS cnt FROM `' . self::getTable() . '` WHERE `attempts` < ' . self::MAX_ATTEMPTS,
        );
        return (int) $rows[0]['cnt'];
    }

    /**
     * Number of entries that failed for good.
     */
    public static function countFailed(): int
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT COUNT(*) AS cnt FROM `' . self::getTable() . '` WHERE `attempts` >= ' . self::MAX_ATTEMPTS,
        );
        return (int) $rows[0]['cnt'];
    }

    /**
     * Entries per type: open (still to be processed), retrying (open with at least one failed attempt)
     * and failed (given up).
     *
     * @return array<string, array{open: int, retrying: int, failed: int}>
     */
    public static function getStats(): array
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT `type`,
                SUM(`attempts` < ' . self::MAX_ATTEMPTS . ') AS open,
                SUM(`attempts` > 0 AND `attempts` < ' . self::MAX_ATTEMPTS . ') AS retrying,
                SUM(`attempts` >= ' . self::MAX_ATTEMPTS . ') AS failed
            FROM `' . self::getTable() . '` GROUP BY `type` ORDER BY `type`',
        );

        $stats = [];
        foreach ($rows as $row) {
            $stats[(string) $row['type']] = ['open' => (int) $row['open'], 'retrying' => (int) $row['retrying'], 'failed' => (int) $row['failed']];
        }
        return $stats;
    }

    /**
     * Seconds the oldest entry that is due has been waiting, null if nothing is due.
     */
    public static function getOldestDueAge(): ?int
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT TIMESTAMPDIFF(SECOND, MIN(`available_at`), NOW()) AS age FROM `' . self::getTable() . '`
            WHERE `available_at` <= NOW() AND `attempts` < ' . self::MAX_ATTEMPTS,
        );
        return null === $rows[0]['age'] ? null : (int) $rows[0]['age'];
    }

    /**
     * Entries with a failed attempt, those that were given up first.
     *
     * @return list<array{id: int, type: string, ref: string, clang: int, action: string, attempts: int, last_error: string, available_at: string}>
     */
    public static function getProblems(int $limit = 100): array
    {
        $rows = rex_sql::factory()->getArray(
            'SELECT `id`, `type`, `ref`, `clang`, `action`, `attempts`, `last_error`, `available_at`
            FROM `' . self::getTable() . '` WHERE `attempts` > 0
            ORDER BY `attempts` DESC, `id` ASC LIMIT ' . max(1, $limit),
        );

        $problems = [];
        foreach ($rows as $row) {
            $problems[] = [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'ref' => (string) $row['ref'],
                'clang' => (int) $row['clang'],
                'action' => (string) $row['action'],
                'attempts' => (int) $row['attempts'],
                'last_error' => (string) $row['last_error'],
                'available_at' => (string) $row['available_at'],
            ];
        }
        return $problems;
    }

    /**
     * Makes entries with failed attempts due again, a single one or all of them.
     *
     * @return int number of entries
     */
    public static function retry(?int $id = null): int
    {
        $sql = rex_sql::factory();
        $sql->setQuery(
            'UPDATE `' . self::getTable() . '` SET `attempts` = 0, `last_error` = NULL, `available_at` = NOW()
            WHERE `attempts` > 0' . (null === $id ? '' : ' AND `id` = ' . $id),
        );
        return (int) $sql->getRows();
    }

    /**
     * Removes entries that were given up, or a single entry.
     *
     * @return int number of entries
     */
    public static function discard(?int $id = null): int
    {
        $sql = rex_sql::factory();
        $sql->setQuery(
            'DELETE FROM `' . self::getTable() . '` WHERE '
            . (null === $id ? '`attempts` >= ' . self::MAX_ATTEMPTS : '`attempts` > 0 AND `id` = ' . $id),
        );
        return (int) $sql->getRows();
    }
}
