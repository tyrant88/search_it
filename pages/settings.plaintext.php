<?php

echo rex_view::title($this->i18n('title') . ' <small>(' . $this->getProperty('version') . ')</small>');

$content = [];

// Einstellungen speichern
if (rex_post('formsubmit', 'string') == '1') {
    $posted_config = rex_post('config', [
        ['selectors', 'string'],
        ['attributes', 'string'],
        ['regex', 'string'],
    ]);

    foreach ($posted_config as $key => $value) {
        if ($this->getConfig($key) != $value) {
            echo rex_view::warning($this->i18n('search_it_settings_saved_warning'));
            break;
        }
    }

    $this->setConfig($posted_config);

    echo rex_view::success($this->i18n('search_it_settings_saved'));
}

$content[] = '<p>' . rex_i18n::rawMsg('search_it_plaintext_always') . '</p>';

// the steps in the order they are applied
$content[] = '<div id="search_it_plaintext_steps">';
foreach (['selectors', 'attributes', 'regex'] as $step) {
    $content[] = search_it_getSettingsFormSection(
        'search_it_plaintext_' . $step . '_fieldset',
        rex_i18n::rawMsg('search_it_plaintext_' . $step),
        [
            [
                'type' => 'text',
                'id' => 'search_it_plaintext_' . $step,
                'name' => 'config[' . $step . ']',
                'label' => rex_i18n::msg('search_it_plaintext_' . $step . '_label'),
                'value' => rex_escape((string) $this->getConfig($step)),
                // msg() escapes the example but keeps <code>
                'notice' => rex_i18n::msg('search_it_plaintext_' . $step . '_notice'),
            ],
        ],
        'edit',
        true,
    );
}
$content[] = '</div>';

$content[] = '<div>' . rex_i18n::rawMsg('search_it_plaintext_always_after') . '</div>';

$content = implode("\n", $content);

$formElements = [];
$n = [];
$n['field'] = '<button class="btn btn-save rex-form-aligned" type="submit" name="save" value="' . $this->i18n('search_it_settings_submitbutton') . '">' . $this->i18n('search_it_settings_submitbutton') . '</button>';
$formElements[] = $n;

$fragment = new rex_fragment();
$fragment->setVar('flush', true);
$fragment->setVar('elements', $formElements, false);
$buttons = $fragment->parse('core/form/submit.php');

$fragment = new rex_fragment();
$fragment->setVar('title', $this->i18n('search_it_plaintext_title'), '');
$fragment->setVar('class', 'edit', false);
$fragment->setVar('body', $content, false);
$fragment->setVar('buttons', $buttons, false);

$sectionHtml = '<form method="post" action="' . rex_url::currentBackendPage() . '" id="search_it_plaintext_form">'
    . '<input type="hidden" name="formsubmit" value="1" />'
    . $fragment->parse('core/page/section.php')
    . '</form>';

$gridFragment = new rex_fragment();
$gridFragment->setVar('content', [$sectionHtml, ''], false);
echo $gridFragment->parse('core/page/grid.php');
