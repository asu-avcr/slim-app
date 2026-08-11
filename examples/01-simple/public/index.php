<?php

declare(strict_types=1);

// The public front controller is the only PHP file the web server should expose.
require_once __DIR__ . '/../src/Application.php';

// Build the container, register routes and middleware, then handle the active request.
SlimAppExample\Simple\Application::create();
