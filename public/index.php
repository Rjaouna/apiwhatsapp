<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Kernel {
    date_default_timezone_set('UTC');

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};

