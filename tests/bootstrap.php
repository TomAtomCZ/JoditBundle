<?php

use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__) . '/vendor/autoload.php';

// The test kernel runs without the debug mode, its cache would keep old routes, services and translations
(new Filesystem())->remove(sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/cache');
