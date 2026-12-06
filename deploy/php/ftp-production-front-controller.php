<?php
declare(strict_types=1);

$releaseRoot = dirname(__DIR__) . '/_rylva_green_private/releases/__RYLVA_RELEASE_ID__';
$webAssets = __DIR__;
$productionFrontController = true;
require $releaseRoot . '/deploy/php/ftp-front-controller.php';
