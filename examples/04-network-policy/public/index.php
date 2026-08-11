<?php

declare(strict_types=1);

// Expose only this front controller through the web server document root.
require_once __DIR__ . '/../src/Application.php';

// Construct and run the network-restricted application for the active request.
SlimAppExample\NetworkPolicy\Application::create();
