<?php

declare(strict_types=1);

// Router for `php -S ... public/index.php`: every request lands here.
require __DIR__ . '/../src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Http\Api;

set_time_limit(0);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
(new Api(Config::fromEnv()))->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, $_FILES);