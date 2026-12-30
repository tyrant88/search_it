<?php
/**
 * Search it AddOn.
 * @package search_it
 * @var rex_addon $addon
 */
$addon = rex_addon::get('search_it');

rex_dir::delete(rex_path::addon('search_it','plugins'),true);

if (rex_sql_table::get(rex::getTable('search_it_cacheindex_ids'))->exists() && !rex_sql_table::get(rex::getTable(rex::getTempPrefix() . 'search_it_cacheindex_ids'))->exists()) {
    rex_sql_table::get(rex::getTable('search_it_cacheindex_ids'))->setName(rex::getTable(rex::getTempPrefix() . 'search_it_cacheindex_ids'))->alter();
}
if (rex_sql_table::get(rex::getTable('search_it_cache'))->exists() && !rex_sql_table::get(rex::getTable(rex::getTempPrefix() . 'search_it_cache'))->exists()) {
    rex_sql_table::get(rex::getTable('search_it_cache'))->setName(rex::getTable(rex::getTempPrefix() . 'search_it_cache'))->alter();
}
if (rex_sql_table::get(rex::getTable('search_it_index'))->exists() && !rex_sql_table::get(rex::getTable(rex::getTempPrefix() . 'search_it_index'))->exists()) {
    rex_sql_table::get(rex::getTable('search_it_index'))->setName(rex::getTable(rex::getTempPrefix() . 'search_it_index'))->alter();
}
if (rex_sql_table::get(rex::getTable('search_it_keywords'))->exists() && !rex_sql_table::get(rex::getTable(rex::getTempPrefix() . 'search_it_keywords'))->exists()) {
    rex_sql_table::get(rex::getTable('search_it_keywords'))->setName(rex::getTable(rex::getTempPrefix() . 'search_it_keywords'))->alter();
}

\rex_sql_table::get(
    \rex::getTable(rex::getTempPrefix() . 'search_it_index'))
    ->ensureColumn(new \rex_sql_column('lastindexed', 'VARCHAR(255)', TRUE))
    ->alter();

// tables left behind by a rebuild of version 7.2 to 7.4 that was interrupted
$indexTable = rex::getTable(rex::getTempPrefix() . 'search_it_index');
rex_sql::factory()->setQuery('DROP TABLE IF EXISTS `' . $indexTable . '_shadow`, `' . $indexTable . '_old`');

// the raw text is not stored any more: the search only ever needs the prepared text, and the two
// FULLTEXT indexes on the raw text made every write to the index about three times as slow
$index = rex_sql_table::get($indexTable);
if ($index->exists()) {
    $index
        ->removeIndex('unchangedtext')
        ->removeIndex('plaintext_2')
        ->removeColumn('unchangedtext')
        ->alter();
}
$addon->removeConfig('textmode');

$addon->includeFile(__DIR__ . '/install.php');

// cached results of the search before 8.0: with similarity search and logical mode AND they could be empty by mistake
$cachePrefix = rex::getTable(rex::getTempPrefix() . 'search_it_');
rex_sql::factory()->setQuery('DELETE FROM `' . $cachePrefix . 'cacheindex_ids`');
rex_sql::factory()->setQuery('DELETE FROM `' . $cachePrefix . 'cache`');

// text preparation: it is always applied now and cannot be switched off any more. Where it was switched
// off its fields must not become active by the update. "parse textile" never had an effect, tags are
// always removed and the steps have a fixed order.
// Only where the old switch still exists: a later update must not empty the fields again.
if ($addon->hasConfig('plaintext') && !$addon->getConfig('plaintext')) {
    foreach (['selectors', 'attributes', 'regex'] as $field) {
        $addon->setConfig($field, '');
    }
}
foreach (['plaintext', 'plainText', 'textile', 'striptags', 'processparent', 'plainOrder', 'order'] as $obsolete) {
    $addon->removeConfig($obsolete);
}
// boot.php recognises existing settings by this key
if (!$addon->hasConfig('selectors')) {
    $addon->setConfig('selectors', '');
}
