<?php

namespace FriendsOfRedaxo\SearchIt;

use FriendsOfRedaxo\SearchIt\Helper\ArticleHelper;
use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;
use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use rex;
use rex_addon;
use rex_config;
use rex_extension;
use rex_extension_point;
use rex_form;
use rex_logger;
use rex_media;
use rex_sql;
use Throwable;

/**
 * Turns changes made in REDAXO into entries of the indexing queue and works the queue off once the response
 * of the request has been sent.
 */
class EventHandler
{
    /** Default for the seconds a request may spend on the queue after its response has been sent. */
    private const REQUEST_SECONDS = 20;

    private static bool $workerScheduled = false;

    public static function handleExtensionPoint(rex_extension_point $ep): void
    {
        $si = rex_addon::get('search_it');
        $params = $ep->getParams();
        $articleTable = rex::getTable('article');
        $mediaTable = rex::getTable('media');

        switch ($ep->getName()) {
            case 'ART_DELETED':
                self::enqueue(Queue::TYPE_ARTICLE, (int) $params['id'], null, Queue::ACTION_REMOVE);
                self::enqueueRow($articleTable, (int) $params['id']);
                break;

            case 'ART_META_UPDATED':
            case 'ART_ADDED':
            case 'ART_UPDATED':
            case 'CAT_ADDED':
            case 'CAT_UPDATED':
                self::enqueueRow($articleTable, (int) $params['id']);
                break;

            case 'ART_STATUS':
                $action = $params['status'] || $si->getConfig('indexoffline') ? Queue::ACTION_INDEX : Queue::ACTION_REMOVE;
                self::enqueue(Queue::TYPE_ARTICLE, (int) $params['id'], (int) $params['clang'], $action);
                self::enqueueRow($articleTable, (int) $params['id']);
                break;

            case 'CAT_STATUS':
                $articleIds = array_keys(ArticleHelper::getArticles([$params['id']]));
                if ($params['status'] || $si->getConfig('indexoffline')) {
                    $action = Queue::ACTION_INDEX;
                } else {
                    $action = Queue::ACTION_REMOVE;
                    $articleIds[] = (int) $params['id'];
                }
                foreach (array_unique($articleIds) as $articleId) {
                    self::enqueue(Queue::TYPE_ARTICLE, (int) $articleId, (int) $params['clang'], $action);
                }
                self::enqueueRow($articleTable, (int) $params['id']);
                break;

            case 'MEDIA_ADDED':
                // the EP only passes the filename, which is unique in rex_media
                $media = rex_media::get((string) $params['filename']);
                if (null !== $media) {
                    self::enqueueRow($mediaTable, (int) $media->getId());
                    self::enqueueMediaFile((int) $media->getId(), (string) $params['filename']);
                }
                break;

            case 'MEDIA_UPDATED':
                self::enqueueRow($mediaTable, (int) $params['id']);
                self::enqueueMediaFile((int) $params['id'], (string) $params['filename']);
                break;

            case 'MEDIA_DELETED':
                // the EP only passes the filename and the media row is already gone, so there is no id to queue:
                // the entries are removed right away, which is cheap
                self::removeDeletedMedia((string) $params['filename']);
                break;

            case 'SLICE_UPDATED':
            case 'SLICE_DELETED':
            case 'SLICE_ADDED':
                self::enqueue(Queue::TYPE_ARTICLE, (int) $params['article_id'], (int) $params['clang']);
                break;
        }
    }

    /**
     * Queues the row saved or deleted by a rex_form or YForm form.
     */
    public static function reindexColumns(rex_extension_point $ep): void
    {
        if ($ep->getSubject() instanceof \Exception) {
            return;
        }

        $params = $ep->getParams();
        $id = null;

        if (!empty($params['yform'])) {
            // YFORM_SAVED, REX_YFORM_SAVED
            $table = (string) $params['form']->params['main_table'];
            $id = $params['id'];
        } elseif (!empty($params['form'])) {
            // REX_FORM_SAVED, REX_FORM_DELETED
            $table = (string) $params['form']->getTableName();
            if ('REX_FORM_DELETED' !== $ep->getName()) {
                $id = self::getRexFormRowId($params['form'], $params['sql'] ?? null);
            }
        } elseif (!empty($params['table'])) {
            // YFORM_DATA_DELETED
            $table = (string) $params['table']->getTableName();
            $id = $params['data_id'];
        } else {
            rex_logger::factory()->info('keine Angabe welche Tabelle indexiert werden soll');
            return;
        }

        if ([] === self::getIncludedColumns($table)) {
            return;
        }

        if (is_numeric($id) && (int) $id > 0) {
            // the worker removes the row from the index if it no longer exists
            self::enqueue(Queue::TYPE_COLUMN, Queue::columnRef($table, (int) $id));
            return;
        }

        if ('REX_FORM_DELETED' === $ep->getName()) {
            // the id of the deleted row is unknown: remove all entries whose row is gone
            try {
                $search_it = new SearchIt();
                if (false !== $search_it->unindexDeletedColumnRows($table)) {
                    $search_it->deleteCache();
                    return;
                }
            } catch (Throwable $e) {
                rex_logger::logException($e);
            }
        }

        // the row cannot be determined: index the whole table
        self::enqueue(Queue::TYPE_COLUMN, $table);
    }

    /**
     * Notes that the URL addon has changed its URLs. They are compared with the index at the end of a backend request.
     */
    public static function urlTableUpdated(rex_extension_point $ep): void
    {
        rex_config::set('search_it', 'update_urls', true);

        if (rex::isBackend()) {
            self::scheduleWorker();
        }
    }

    /**
     * Queues new and changed URLs of the URL addon for indexing and vanished ones for removal.
     */
    public static function enqueueUrls(): void
    {
        if (!rex_addon::get('search_it')->getConfig('index_url_addon') || !UrlAddon::isAvailable()) {
            return;
        }

        $indexTable = rex::getTable(rex::getTempPrefix() . 'search_it_index');
        $urlTable = UrlAddon::getTableName();
        $sql = rex_sql::factory();

        $removed = $sql->getArray(
            'SELECT DISTINCT i.fid FROM `' . $indexTable . '` i
            LEFT JOIN `' . $urlTable . '` url ON url.url_hash = i.fid
            WHERE i.texttype = "url" AND url.id IS NULL',
        );
        Queue::addMany(Queue::TYPE_URL, array_column($removed, 'fid'), null, Queue::ACTION_REMOVE);

        $changed = $sql->getArray(
            'SELECT DISTINCT url.url_hash FROM `' . $urlTable . '` url
            LEFT JOIN `' . $indexTable . '` i ON i.fid = url.url_hash AND i.texttype = "url"
            WHERE i.fid IS NULL OR i.lastindexed < url.lastmod',
        );
        Queue::addMany(Queue::TYPE_URL, array_column($changed, 'url_hash'));
    }

    /**
     * Whether entries of the queue are waiting to be processed.
     */
    public static function hasDueWork(): bool
    {
        try {
            return Queue::hasDue();
        } catch (Throwable) {
            // e.g. the queue table does not exist yet because the update of the addon has not run
            return false;
        }
    }

    /**
     * Makes this request work off the queue after its response has been sent.
     */
    public static function scheduleWorker(): void
    {
        if (self::$workerScheduled) {
            return;
        }
        // requests made by search_it to fetch a page must not process the queue, that would cascade
        if ('' != rex_request('search_it_build_index', 'string', '')) {
            return;
        }

        self::$workerScheduled = true;
        rex_extension::register('RESPONSE_SHUTDOWN', self::shutdown(...));
    }

    /**
     * Runs after the response has been sent.
     */
    public static function shutdown(rex_extension_point $ep): void
    {
        try {
            if (rex::isBackend() && rex_config::has('search_it', 'update_urls')) {
                // remove the note first: a change made while the URLs are compared sets it again
                rex_config::remove('search_it', 'update_urls');
                self::enqueueUrls();
            }

            if (self::isSync()) {
                // a rebuild is left to the cronjob, the console or the queue page
                Worker::run(0, 0, Queue::PRIORITY_EDIT);
            } else {
                Worker::run(self::getRequestSeconds());
            }
        } catch (Throwable $e) {
            rex_logger::logException($e);
        }
    }

    /**
     * Adds an entry to the queue. A failure is logged and must never break the action that triggered it.
     */
    private static function enqueue(string $type, int|string $ref, ?int $clang = null, string $action = Queue::ACTION_INDEX): void
    {
        try {
            Queue::add($type, $ref, $clang, $action);
        } catch (Throwable $e) {
            rex_logger::logException($e);
            return;
        }

        if (self::isSync()) {
            // index right away, within the request that made the change
            try {
                Worker::run(0, 0, Queue::PRIORITY_EDIT);
            } catch (Throwable $e) {
                rex_logger::logException($e);
            }
            return;
        }

        self::scheduleWorker();
    }

    /**
     * Whether changes are indexed within the request instead of after its response has been sent.
     */
    public static function isSync(): bool
    {
        return (bool) rex_addon::get('search_it')->getConfig('index_sync');
    }

    private static function getRequestSeconds(): int
    {
        $seconds = (int) rex_addon::get('search_it')->getConfig('queue_request_seconds');
        return $seconds > 0 ? min($seconds, 300) : self::REQUEST_SECONDS;
    }

    /**
     * Queues a table row, if columns of the table are indexed.
     */
    private static function enqueueRow(string $table, int $id): void
    {
        if ([] !== self::getIncludedColumns($table)) {
            self::enqueue(Queue::TYPE_COLUMN, Queue::columnRef($table, $id));
        }
    }

    /**
     * Queues the content of a mediapool file, if files of the mediapool are indexed.
     */
    private static function enqueueMediaFile(int $id, string $filename): void
    {
        $si = rex_addon::get('search_it');
        if (!$si->getConfig('indexmediapool')) {
            return;
        }

        $extensions = $si->getConfig('fileextensions');
        if (is_array($extensions) && [] !== $extensions && !in_array(pathinfo($filename, PATHINFO_EXTENSION), $extensions)) {
            return;
        }

        self::enqueue(Queue::TYPE_MEDIA_FILE, $id);
    }

    private static function removeDeletedMedia(string $filename): void
    {
        try {
            $search_it = new SearchIt();
            $removed = false;

            $mediaTable = rex::getTable('media');
            if ([] !== self::getIncludedColumns($mediaTable)) {
                $search_it->unindexDeletedColumnRows($mediaTable);
                $removed = true;
            }
            if (rex_addon::get('search_it')->getConfig('indexmediapool')) {
                $search_it->unindexFile('media/' . $filename);
                $removed = true;
            }

            if ($removed) {
                $search_it->deleteCache();
            }
        } catch (Throwable $e) {
            rex_logger::logException($e);
        }
    }

    /**
     * @return list<string>
     */
    private static function getIncludedColumns(string $table): array
    {
        $include = rex_addon::get('search_it')->getConfig('include');
        if (!is_array($include) || !isset($include[$table]) || !is_array($include[$table])) {
            return [];
        }
        return array_values($include[$table]);
    }

    /**
     * Determines the id of the row a rex_form has just saved, null if it cannot be determined.
     */
    private static function getRexFormRowId(mixed $form, mixed $saveSql): ?int
    {
        if (!$form instanceof rex_form) {
            return null;
        }

        try {
            if (!$form->isEditMode()) {
                $id = $saveSql instanceof rex_sql ? (int) $saveSql->getLastId() : 0;
                return $id > 0 ? $id : null;
            }

            $table = $form->getTableName();
            $idColumn = Worker::rowIdColumn($table);
            $where = (string) $form->getWhereCondition();
            if (null === $idColumn || '' === trim($where)) {
                return null;
            }

            $sql = rex_sql::factory();
            $rows = $sql->getArray('SELECT DISTINCT ' . $sql->escapeIdentifier($idColumn) . ' AS id FROM ' . $sql->escapeIdentifier($table) . ' WHERE ' . $where . ' LIMIT 2');
            if (1 !== count($rows) || !is_numeric($rows[0]['id'])) {
                return null;
            }
            return (int) $rows[0]['id'];
        } catch (Throwable) {
            return null;
        }
    }
}
