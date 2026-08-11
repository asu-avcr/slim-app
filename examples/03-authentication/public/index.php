<?php

declare(strict_types=1);

// Keep application code and configuration outside the public document root.
require_once __DIR__ . '/../src/Application.php';

// Build the authentication stack and handle the active request.
SlimAppExample\Authentication\Application::create();
