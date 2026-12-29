<?php
switch ($ajax) {
    case 'queue_work':
        // processes the queue for a few seconds, called repeatedly by the queue page
        rex_response::cleanOutputBuffers();
        $user = rex::getUser();
        if (null === $user || !($user->isAdmin() || $user->hasPerm('search_it[ generate ]')) || !rex_csrf_token::factory('search_it_queue')->isValid()) {
            rex_response::setStatus(rex_response::HTTP_FORBIDDEN);
            rex_response::sendJson(['error' => rex_i18n::msg('csrf_token_invalid')]);
            break;
        }

        // do not block other requests of this user while working
        session_write_close();

        $result = \FriendsOfRedaxo\SearchIt\Index\Worker::run(5);
        rex_response::sendJson([
            'started' => $result['started'],
            'done' => $result['done'],
            'failed' => $result['failed'],
            'open' => \FriendsOfRedaxo\SearchIt\Index\Queue::countOpen(),
            'due' => \FriendsOfRedaxo\SearchIt\Index\Queue::hasDue(),
        ]);
        break;

    case 'sample':
        header('Content-Type: text/html; charset=UTF-8');

        $sample = <<<EOT
Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.
Duis autem vel eum iriure dolor in hendrerit in vulputate velit esse molestie consequat, vel illum dolore eu feugiat nulla facilisis at vero eros et accumsan et iusto odio dignissim qui blandit praesent luptatum zzril delenit augue duis dolore te feugait nulla facilisi.
EOT;
        $search_it = new \FriendsOfRedaxo\SearchIt\SearchIt();
        $search_it->setSearchString('"velit esse" accusam');
        $search_it->setHighlightType(rex_get('type'));
        $search_it->parseSearchString('"velit esse" accusam');

        $samplehighlighttext = $search_it->getHighlightedText($sample);
        if (is_array($samplehighlighttext)) {
            echo '<pre>';
            print_r($samplehighlighttext);
            echo '</pre>';
        } else {
            echo $samplehighlighttext;
        }
        break;

}
