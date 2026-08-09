<?php

declare(strict_types=1);

use Slim\Factory\AppFactory;
use Tomizer\Infrastructure\Container;
use Tomizer\Infrastructure\Http\Controller\JobController;
use Tomizer\Infrastructure\Http\Controller\LibraryController;
use Tomizer\Infrastructure\Http\Controller\VolumeController;
use Tomizer\Infrastructure\Http\Controller\WikipediaController;
use Tomizer\Infrastructure\Http\ErrorHandler;
use Tomizer\Infrastructure\Settings;

require __DIR__ . '/../vendor/autoload.php';

$settings = Settings::fromEnvironment();
$container = new Container($settings);

$app = AppFactory::create();
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();

$errorMiddleware = $app->addErrorMiddleware(
    displayErrorDetails: getenv('APP_DEBUG') === '1',
    logErrors: true,
    logErrorDetails: true,
);
$errorMiddleware->setDefaultErrorHandler(new ErrorHandler($app->getResponseFactory()));

$library = new LibraryController($container->library(), $container->mangadex());
$volumes = new VolumeController($container->resolveVolumeMap(), $container->jobs(), $container->library());
$jobs = new JobController($container->jobs(), $settings);
$wikipedia = new WikipediaController($container->mediaWiki());

$app->group('/api', function ($group) use ($library, $volumes, $jobs, $wikipedia): void {
    $group->get('/health', fn ($rq, $rs) => \Tomizer\Infrastructure\Http\Json::write($rs, ['status' => 'ok']));

    $group->get('/library/manga', [$library, 'list']);
    $group->get('/library/manga/{id:[0-9]+}', [$library, 'detail']);
    $group->get('/library/manga/{id:[0-9]+}/chapters', [$library, 'chapters']);
    $group->get('/library/manga/{id:[0-9]+}/thumbnail', [$library, 'thumbnail']);

    $group->get('/search', [$library, 'searchMangaDex']);
    $group->get('/wikipedia/search', [$wikipedia, 'search']);

    $group->get('/volumes/map', [$volumes, 'map']);
    $group->post('/volumes/bundle', [$volumes, 'bundle']);
    $group->post('/volumes/covers/refresh', [$volumes, 'refreshCovers']);

    $group->get('/jobs', [$jobs, 'list']);
    $group->get('/jobs/{id:[a-f0-9]+}', [$jobs, 'detail']);
    $group->get('/jobs/{id:[a-f0-9]+}/log', [$jobs, 'log']);
    $group->get('/jobs/{id:[a-f0-9]+}/stream', [$jobs, 'stream']);
});

$app->run();
