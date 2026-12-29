<?php

echo rex_view::title($this->i18n('title') . ' <small>(' . $this->getProperty('version') . ')</small>');

if (!empty(rex_get('do'))) {
    switch (rex_get('do')) {
        case 'done':
            echo rex_view::success($this->i18n('search_it_generate_done'));
            break;

        case 'deletecache':
            $index = new \FriendsOfRedaxo\SearchIt\SearchIt();
            $index->deleteCache();
            echo rex_view::success($this->i18n('search_it_generate_cache_deleted'));
            break;

        case 'deletekeywords':
            $index = new \FriendsOfRedaxo\SearchIt\SearchIt();
            $index->deleteKeywords();
            echo rex_view::success($this->i18n('search_it_generate_keywords_deleted'));
            break;
    }
}

$content = '<p>' . $this->i18n('search_it_generate_full_text') . '</p>';
$content .= '<p><a class="btn btn-primary" href="' . rex_url::backendPage('search_it/queue') . '">' . $this->i18n('search_it_queue_goto') . '</a></p><br />';
$content .= '<p>' . $this->i18n('search_it_generate_delete_cache_text') . '</p>';
$content .= '<p><a class="btn btn-primary" href="index.php?page=search_it/generate&amp;do=deletecache" class="rex-button">' . $this->i18n('search_it_generate_delete_cache') . '</a></p><br />';
$content .= '<p>' . $this->i18n('search_it_generate_delete_keywords_text') . '</p>';
$content .= '<p><a onclick="return confirm(\'' . $this->i18n('search_it_generate_delete_keywords_confirm') . '\');" class="btn btn-primary" href="index.php?page=search_it/generate&amp;do=deletekeywords" class="rex-button">' . $this->i18n('search_it_generate_delete_keywords') . '</a><br /><br /></p>';

$content = rex_extension::registerPoint(new rex_extension_point('SEARCH_IT_PAGE_MAINTENANCE', $content));

$fragment = new rex_fragment();
$fragment->setVar('title', $this->i18n('search_it_generate_actions_title'), false);
$fragment->setVar('body', $content, false);
echo $fragment->parse('core/page/section.php');
