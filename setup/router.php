<?php

/**
 * @file
 * Local preview only: starts PHP's built-in server from Drupal's web folder.
 */

chdir($_SERVER['DOCUMENT_ROOT']);
return require $_SERVER['DOCUMENT_ROOT'] . '/.ht.router.php';
