<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shared/bootstrap.php';

$config = agent_load_config(__DIR__);
date_default_timezone_set((string)($config['timezone'] ?? 'Europe/Moscow'));
