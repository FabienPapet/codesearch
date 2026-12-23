<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// Symfony charge .env/.env.test via symfony/runtime (public/index.php, bin/console),
// pas sous PHPUnit : on bootstrappe Dotenv ici pour que APP_ENV=test (défini par
// phpunit.xml.dist) charge bien .env.test (DEFAULT_URI, ZOEKT_ADDR, ...).
if (class_exists(\Symfony\Component\Dotenv\Dotenv::class)) {
    (new \Symfony\Component\Dotenv\Dotenv('APP_ENV', 'APP_DEBUG'))
        ->bootEnv(__DIR__.'/../.env', 'dev', ['test']);
}
