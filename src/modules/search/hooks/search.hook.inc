<?php

namespace Quanta\Common;

/** A site must opt in. The request never supplies a URL or credentials. */
function search_index(Environment $env): ?SearchIndex
{
    require_once __DIR__ . '/../classes/SearchIndex.php';
    return $env->getData('search_index') ?? SearchIndex::fromEnvironment($env);
}

/** ./doctor example.org search-index [--language=en] */
function search_doctor_search_index(Environment $env, array $vars): void
{
    $doctor = $vars['doctor'];
    if (PHP_SAPI !== 'cli' || $doctor->mode !== DOCTOR_MODE_BASH) {
        return;
    }

    try {
        $index = search_index($env);
        if (!$index) {
            $doctor->ko('Set QUANTA_SEARCH_URL to enable search.');
            exit(1);
        }
        $languages = Localization::getEnabledLanguages($env);
        if (!$languages) {
            $doctor->ko('No enabled languages to index.');
            exit(1);
        }
        if (array_key_exists('language', $doctor->data)) {
            $languages = [$doctor->getData('language')];
        }
        foreach ($languages as $language) {
            $pages = new SearchPages($env, $language);
            $count = $index->rebuild($pages->site(), $language, $pages->documents());
            $doctor->ok("Indexed $count public pages for $language.");
        }
    } catch (\Throwable $error) {
        $doctor->ko('Search rebuild failed. Check the site, selected language and Elasticsearch.');
        exit(1);
    }
}
