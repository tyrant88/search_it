<?php

namespace FriendsOfRedaxo\SearchIt\Cronjob;

use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use rex_addon;
use rex_cronjob;
use rex_i18n;

/**
 * Works off the indexing queue for a limited time.
 */
class Work extends rex_cronjob
{
    private const DEFAULT_SECONDS = 50;

    public function execute(): bool
    {
        if (!rex_addon::get('search_it')->isAvailable()) {
            $this->setMessage('Search it is not installed');
            return false;
        }

        $seconds = (int) $this->getParam('time', self::DEFAULT_SECONDS);
        if ($seconds <= 0) {
            $seconds = self::DEFAULT_SECONDS;
        }

        $result = Worker::run($seconds);
        if (!$result['started']) {
            // another worker holds the lock and takes care of the queue
            $this->setMessage(rex_i18n::rawMsg('search_it_queue_worker_busy'));
            return true;
        }

        $this->setMessage(rex_i18n::rawMsg('search_it_queue_work_result', $result['done'], $result['failed'], Queue::countOpen()));
        return true;
    }

    public function getTypeName(): string
    {
        return rex_i18n::msg('search_it_cronjob_work');
    }

    public function getParamFields(): array
    {
        return [
            [
                'label' => rex_i18n::msg('search_it_cronjob_work_time'),
                'name' => 'time',
                'type' => 'text',
                'default' => (string) self::DEFAULT_SECONDS,
                'notice' => rex_i18n::msg('search_it_cronjob_work_time_notice'),
            ],
        ];
    }
}
