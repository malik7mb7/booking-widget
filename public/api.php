<?php

declare(strict_types=1);

// The folder that holds src/ and config.php. It is the parent of this folder. If you copy the contents of
// public/ somewhere else (for example public_html/booking), set the full path of that folder here.
$app = dirname(__DIR__);

require $app . '/src/bootstrap.php';

BookingWidget\Http::run(__DIR__, $app . '/config.php');
