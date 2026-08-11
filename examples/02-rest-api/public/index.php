<?php

declare(strict_types=1);

// Expose only this front controller through the web server document root.
require_once __DIR__ . '/../src/Application.php';

// Construct and run the JSON API for the active HTTP request.
SlimAppExample\RestApi\Application::create();
