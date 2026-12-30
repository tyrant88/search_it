<?php

namespace FriendsOfRedaxo\SearchIt\Cronjob;

use FriendsOfRedaxo\SearchIt\EventHandler;
use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Rebuild;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use FriendsOfRedaxo\SearchIt\SearchIt;
use rex_addon;
use rex_cronjob;
use rex_i18n;

class Reindex extends rex_cronjob
{
    public function execute(): bool
    {
        if (!rex_addon::get('search_it')->isAvailable()) {
            $this->setMessage('Search it is not installed');
            return false;
        }

        // queue the targets and process the queue right away, as far as the request allows
        switch ($this->getParam('action')) {
            case 2:
                $count = Rebuild::enqueue([Rebuild::PART_COLUMNS]);
                break;

            case 3:
                $count = Rebuild::enqueue([Rebuild::PART_ARTICLES]);
                break;

            case 4:
                EventHandler::enqueueUrls();
                $count = null;
                break;

            case 1:
            default:
                $search_it = new SearchIt();
                if ($search_it->needsKeywordReindex()) {
                    $search_it->deleteKeywords();
                }
                $count = Rebuild::enqueue();
                break;
        }

        $messages = [];
        if (null !== $count) {
            $messages[] = rex_i18n::rawMsg('search_it_queue_rebuild_queued', $count);
        }

        // 0 = no limit; what is left stays in the queue for the backend, the cronjob "Work" or the console
        $seconds = max(0, (int) $this->getParam('time', 0));

        $result = Worker::run($seconds);
        if (!$result['started']) {
            // the running worker processes the entries
            $messages[] = rex_i18n::rawMsg('search_it_queue_worker_busy');
        } else {
            $messages[] = rex_i18n::rawMsg('search_it_queue_work_result', $result['done'], $result['failed'], Queue::countOpen());
        }

        $this->setMessage(implode(' ', $messages));
        return true;
    }

    public function getTypeName(): string
    {
        return rex_i18n::msg('search_it_reindex');
    }

    public function getParamFields(): array
    {
        return [
            [
                'label' => rex_i18n::msg('search_it_generate_actions_title'),
                'name' => 'action',
                'type' => 'select',
                'options' => [
                    1 => rex_i18n::msg('search_it_generate_full'),
                    2 => rex_i18n::msg('search_it_generate_columns'),
                    3 => rex_i18n::msg('search_it_generate_articles'),
                    4 => rex_i18n::msg('search_it_generate_urls'),
                ],
                'default' => '1',
                'notice' => rex_i18n::msg('search_it_generate_actions_title'),
            ],
            [
                'label' => rex_i18n::msg('search_it_cronjob_work_time'),
                'name' => 'time',
                'type' => 'text',
                'default' => '0',
                'notice' => rex_i18n::msg('search_it_cronjob_reindex_time_notice'),
            ],
        ];
    }
}
