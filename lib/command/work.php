<?php

namespace FriendsOfRedaxo\SearchIt\Console;

use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use rex_console_command;
use rex_i18n;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class WorkCommand extends rex_console_command
{
    protected function configure(): void
    {
        $this
            ->setDescription('Works off the indexing queue')
            ->addOption('time', null, InputOption::VALUE_REQUIRED, 'Stop after this many seconds, 0 for no limit', '60')
            ->addOption('items', null, InputOption::VALUE_REQUIRED, 'Stop after this many entries, 0 for no limit', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getStyle($input, $output);
        $io->title('search_it work');

        $time = $input->getOption('time');
        $items = $input->getOption('items');
        if (!is_string($time) || !ctype_digit($time) || !is_string($items) || !ctype_digit($items)) {
            $io->error('The options --time and --items expect a number of 0 or more.');
            return 2;
        }

        $result = Worker::run((int) $time, (int) $items);
        if (!$result['started']) {
            // not an error: the queue is being processed
            $io->note(rex_i18n::rawMsg('search_it_queue_worker_busy'));
            return 0;
        }

        $message = rex_i18n::rawMsg('search_it_queue_work_result', $result['done'], $result['failed'], Queue::countOpen());
        if ($result['failed'] > 0) {
            // failed entries are retried later, see the column last_error of the queue table
            $io->warning($message);
        } else {
            $io->success($message);
        }

        $failed = Queue::countFailed();
        if ($failed > 0) {
            $io->warning(rex_i18n::rawMsg('search_it_queue_failed_entries', $failed));
        }

        return 0;
    }
}
