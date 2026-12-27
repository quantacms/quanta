<?php

use Behat\Config\Config;
use Behat\Config\Profile;
use Behat\Config\Suite;

return (new Config())
    ->withProfile((new Profile('default', [
        'autoload' => [
            '' => '%paths.base%/features/bootstrap',
        ],
    ]))
        ->withSuite((new Suite('cms'))
            ->withContexts('FeatureContext')
            ->withPaths('%paths.base%/features')));
