<?php

namespace FriendsOfRedaxo\SearchIt\Console;

use FriendsOfRedaxo\SearchIt\Index\Queue;
use FriendsOfRedaxo\SearchIt\Index\Rebuild;
use FriendsOfRedaxo\SearchIt\Index\Worker;
use FriendsOfRedaxo\SearchIt\SearchIt;
use rex_console_command;
use rex_i18n;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ReindexCommand extends rex_console_command
{
    protected function configure(): void
    {
        $this
            ->setDescription('Does a complete reindex')
            ->addOption('async', null, InputOption::VALUE_NONE, 'Only queue the reindex, the queue is processed by the cronjob or search_it:work');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getStyle($input, $output);
        $io->title('search_it reindex');

        $search_it = new SearchIt();
        if ($search_it->needsKeywordReindex()) {
            $search_it->deleteKeywords();
        }

        $count = Rebuild::enqueue();
        $io->writeln(rex_i18n::rawMsg('search_it_queue_rebuild_queued', $count));

        if ($input->getOption('async')) {
            $io->success(rex_i18n::rawMsg('search_it_queue_rebuild_async'));
            return 0;
        }

        $result = Worker::run();
        if (!$result['started']) {
            // the running worker processes the entries
            $io->note(rex_i18n::rawMsg('search_it_queue_worker_busy'));
            return 0;
        }

        $open = Queue::countOpen();
        if (0 === $result['failed'] && 0 === $open) {
            $io->success(rex_i18n::rawMsg('search_it_generate_done'));
            return 0;
        }

        $io->error(rex_i18n::rawMsg('search_it_generate_incomplete') . ' ' . rex_i18n::rawMsg('search_it_queue_work_result', $result['done'], $result['failed'], $open));
        return 1;
    }
}
