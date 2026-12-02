<?php

use App\Kernel;

// app, worker and scheduler run as different UIDs that share only GID 82 (www-data) and write to the
// same /app/var volume. Files created at runtime (e.g. the daily dev log) must be group-writable.
umask(0002);

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
