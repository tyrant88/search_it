<?php

use FriendsOfRedaxo\SearchIt\EventHandler;
use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Rebuild;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use FriendsOfRedaxo\SearchIt\SearchIt;

/** @var rex_addon $this */

/** Entries that have been due for longer than this point to a missing trigger. */
$staleSeconds = 15 * 60;

echo rex_view::title($this->i18n('title') . ' <small>(' . $this->getProperty('version') . ')</small>');

$csrf = rex_csrf_token::factory('search_it_queue');
$pageUrl = static function (array $params = []) use ($csrf): string {
    return rex_url::backendPage('search_it/queue', $params + $csrf->getUrlParams());
};

// ---------------------------------------------------------------- actions

$do = rex_get('do', 'string', '');
if ('' !== $do) {
    $entryId = rex_get('entry', 'int', 0);

    if (!$csrf->isValid()) {
        echo rex_view::error(rex_i18n::msg('csrf_token_invalid'));
    } else {
        switch ($do) {
            case 'rebuild':
                $search_it = new SearchIt();
                if ($search_it->needsKeywordReindex()) {
                    $search_it->deleteKeywords();
                }
                $count = Rebuild::enqueue();
                // this request starts with the work once the page has been sent
                EventHandler::scheduleWorker();
                echo rex_view::success($this->i18n('search_it_queue_rebuild_queued', $count) . ' ' . $this->i18n('search_it_queue_rebuild_async'));
                break;

            case 'retry':
                echo rex_view::success($this->i18n('search_it_queue_retried', Queue::retry($entryId > 0 ? $entryId : null)));
                EventHandler::scheduleWorker();
                break;

            case 'discard':
                echo rex_view::success($this->i18n('search_it_queue_discarded', Queue::discard($entryId > 0 ? $entryId : null)));
                break;
        }
    }
}

// result of "process now", the page is reloaded when the browser has finished
if (rex_get('worked_done', 'int', -1) >= 0) {
    $workedFailed = rex_get('worked_failed', 'int', 0);
    $message = $this->i18n('search_it_queue_worked', rex_get('worked_done', 'int'), $workedFailed);
    echo $workedFailed > 0 ? rex_view::warning($message) : rex_view::success($message);
}

// ---------------------------------------------------------------- status

$stats = Queue::getStats();
$open = 0;
$failed = 0;
foreach ($stats as $row) {
    $open += $row['open'];
    $failed += $row['failed'];
}
$running = Worker::isRunning();
$progress = Rebuild::getProgress();
$oldestAge = Queue::getOldestDueAge();

$content = '';

if ($running) {
    $content .= rex_view::info($this->i18n('search_it_queue_worker_busy'));
} elseif (null !== $oldestAge && $oldestAge > $staleSeconds) {
    $content .= rex_view::warning($this->i18n('search_it_queue_stale', (int) floor($oldestAge / 60)));
}

if (EventHandler::isSync()) {
    $content .= rex_view::info($this->i18n('search_it_queue_sync_active'));
}

// without the cronjob the queue is only processed while somebody works in the backend
if (!$running && !EventHandler::isSync()) {
    $cronjobActive = false;
    if (rex_addon::get('cronjob')->isAvailable()) {
        $cronjobActive = [] !== rex_sql::factory()->getArray(
            'SELECT 1 FROM `' . rex::getTable('cronjob') . '` WHERE `type` = ? AND `status` = 1 LIMIT 1',
            [FriendsOfRedaxo\SearchIt\Cronjob\Work::class],
        );
    }
    if (!$cronjobActive) {
        $content .= rex_view::info($this->i18n('search_it_queue_no_cronjob'));
    }
}

if (null !== $progress) {
    $done = $progress['total'] - $progress['open'];
    $percent = (int) floor($done / $progress['total'] * 100);
    $content .= '<p><strong>' . $this->i18n('search_it_queue_rebuild_running') . '</strong> '
        . $this->i18n('search_it_queue_rebuild_progress', $done, $progress['total']) . '</p>'
        . '<div class="progress"><div class="progress-bar" role="progressbar" style="width: ' . $percent . '%;">' . $percent . '%</div></div>';
}

if (0 === $open && 0 === $failed) {
    $content .= '<p>' . $this->i18n('search_it_queue_empty') . '</p>';
    $rebuildFinished = (int) $this->getConfig('rebuild_finished');
    if ($rebuildFinished > 0) {
        $content .= '<p>' . $this->i18n('search_it_queue_rebuild_finished', rex_escape(rex_formatter::intlDateTime($rebuildFinished))) . '</p>';
    }
} else {
    $content .= '<table class="table table-striped"><thead><tr>'
        . '<th>' . $this->i18n('search_it_queue_type') . '</th>'
        . '<th class="text-right">' . $this->i18n('search_it_queue_open') . '</th>'
        . '<th class="text-right">' . $this->i18n('search_it_queue_retrying') . '</th>'
        . '<th class="text-right">' . $this->i18n('search_it_queue_failed') . '</th>'
        . '</tr></thead><tbody>';
    foreach ($stats as $type => $row) {
        $content .= '<tr><td>' . rex_escape($this->i18n('search_it_queue_type_' . $type)) . '</td>'
            . '<td class="text-right">' . $row['open'] . '</td>'
            . '<td class="text-right">' . $row['retrying'] . '</td>'
            . '<td class="text-right">' . $row['failed'] . '</td></tr>';
    }
    $content .= '</tbody></table>';
}

// working off the queue in the browser, see search_it.js
$content .= '<div id="search_it_queue_work" style="display: none;"'
    . ' data-url="' . rex_escape(rex_url::backendPage('search_it/queue', ['ajax' => 'queue_work'] + $csrf->getUrlParams(), false)) . '"'
    . ' data-open="' . $open . '"'
    . ' data-text-progress="' . rex_escape($this->i18n('search_it_queue_work_result', '{done}', '{failed}', '{open}')) . '"'
    . ' data-text-busy="' . rex_escape($this->i18n('search_it_queue_worker_busy')) . '"'
    . ' data-text-waiting="' . rex_escape($this->i18n('search_it_queue_work_waiting')) . '"'
    . ' data-text-error="' . rex_escape($this->i18n('search_it_queue_work_error')) . '">'
    . '<div class="progress"><div class="progress-bar progress-bar-striped active" role="progressbar" style="width: 0;"></div></div>'
    . '<p class="search_it_queue_work_status"></p>'
    . '</div>';

$buttons = '<button type="button" class="btn btn-primary" id="search_it_queue_work_start"' . ($open > 0 ? '' : ' disabled') . '>' . $this->i18n('search_it_queue_work_start') . '</button> '
    . '<button type="button" class="btn btn-default" id="search_it_queue_work_stop" style="display: none;">' . $this->i18n('search_it_queue_work_stop') . '</button> '
    . '<a class="btn btn-default" href="' . $pageUrl(['do' => 'rebuild']) . '" data-confirm="' . rex_escape($this->i18n('search_it_queue_rebuild_confirm')) . '">' . $this->i18n('search_it_queue_rebuild_start') . '</a>';

$content .= '<p class="help-block">' . $this->i18n('search_it_queue_info') . '</p>';

$fragment = new rex_fragment();
$fragment->setVar('title', $this->i18n('search_it_queue'), false);
$fragment->setVar('body', $content, false);
$fragment->setVar('buttons', $buttons, false);
echo $fragment->parse('core/page/section.php');

// ---------------------------------------------------------------- problems

$problems = Queue::getProblems();
if ($running) {
    // the entry the worker is processing right now is not a problem
    $problems = array_values(array_filter($problems, static fn (array $problem): bool => Queue::RESERVED_ERROR !== $problem['last_error']));
}
if ([] !== $problems) {
    $content = '<table class="table table-striped"><thead><tr>'
        . '<th>' . $this->i18n('search_it_queue_type') . '</th>'
        . '<th>' . $this->i18n('search_it_queue_target') . '</th>'
        . '<th>' . $this->i18n('search_it_queue_attempts') . '</th>'
        . '<th>' . $this->i18n('search_it_queue_error') . '</th>'
        . '<th>' . $this->i18n('search_it_queue_next_attempt') . '</th>'
        . '<th></th>'
        . '</tr></thead><tbody>';

    foreach ($problems as $problem) {
        $target = rex_escape($problem['ref']);
        if (Queue::TYPE_ARTICLE === $problem['type']) {
            $article = rex_article::get((int) $problem['ref'], Queue::NO_CLANG === $problem['clang'] ? rex_clang::getStartId() : $problem['clang']);
            if (null !== $article) {
                $target = rex_escape($article->getName()) . ' <small>(ID ' . (int) $problem['ref'] . ')</small>';
            }
        }
        if (Queue::NO_CLANG !== $problem['clang'] && null !== $clang = rex_clang::get($problem['clang'])) {
            $target .= ' <small>' . rex_escape($clang->getCode()) . '</small>';
        }

        $givenUp = $problem['attempts'] >= Queue::MAX_ATTEMPTS;
        $content .= '<tr>'
            . '<td>' . rex_escape($this->i18n('search_it_queue_type_' . $problem['type'])) . '</td>'
            . '<td>' . $target . '</td>'
            . '<td>' . $problem['attempts'] . ' / ' . Queue::MAX_ATTEMPTS . '</td>'
            . '<td>' . rex_escape($problem['last_error']) . '</td>'
            . '<td>' . ($givenUp ? '<span class="text-danger">' . $this->i18n('search_it_queue_given_up') . '</span>' : rex_escape(rex_formatter::intlDateTime($problem['available_at']))) . '</td>'
            . '<td class="rex-table-action text-nowrap">'
            . '<a href="' . $pageUrl(['do' => 'retry', 'entry' => $problem['id']]) . '">' . $this->i18n('search_it_queue_retry') . '</a> &nbsp; '
            . '<a href="' . $pageUrl(['do' => 'discard', 'entry' => $problem['id']]) . '" data-confirm="' . rex_escape($this->i18n('search_it_queue_discard_confirm')) . '">' . $this->i18n('search_it_queue_discard') . '</a>'
            . '</td></tr>';
    }
    $content .= '</tbody></table>';

    $buttons = '<a class="btn btn-default" href="' . $pageUrl(['do' => 'retry']) . '">' . $this->i18n('search_it_queue_retry_all') . '</a> ';
    if ($failed > 0) {
        $buttons .= '<a class="btn btn-default" href="' . $pageUrl(['do' => 'discard']) . '" data-confirm="' . rex_escape($this->i18n('search_it_queue_discard_all_confirm')) . '">' . $this->i18n('search_it_queue_discard_all') . '</a>';
    }

    $fragment = new rex_fragment();
    $fragment->setVar('title', $this->i18n('search_it_queue_problems'), false);
    $fragment->setVar('content', $content, false);
    $fragment->setVar('buttons', $buttons, false);
    echo $fragment->parse('core/page/section.php');
}
