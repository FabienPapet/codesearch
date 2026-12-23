<?php

/**
 * Routeur pour le serveur PHP intégré (php -S).
 *
 * Sert les fichiers statiques de public/ tels quels, tout le reste
 * est transmis au front controller Symfony (public/index.php).
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;

if ($path !== '/' && is_file($file)) {
    return false; // le serveur intégré sert le fichier statique
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
$_SERVER['SCRIPT_FILENAME'] = realpath(__DIR__ . '/index.php') ?: $_SERVER['SCRIPT_FILENAME'];

require __DIR__ . '/index.php';
