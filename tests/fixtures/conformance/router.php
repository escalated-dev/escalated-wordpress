<?php

if (PHP_SAPI !== 'cli-server') {
    exit(1);
}

if (! str_starts_with($_SERVER['REQUEST_URI'], '/wp-json/')) {
    return false;
}

require getcwd().'/index.php';
