<?php

declare(strict_types=1);

use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure();

    // Classes that must not be registered as services (e.g. value objects that would
    // otherwise be autowired into a service) are marked with the #[Exclude] attribute
    // on the class itself rather than listed here.
    $services->load('Sebb\\QualityNotes\\', '../src/');

    $services->set(SerializerInterface::class)
        ->factory([QualitySerializer::class, 'createDefaultSerializer']);

    $services->set(HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0, 'timeout' => 15.0]]);

    $services->set(ParserFactory::class);

    $services->set(Parser::class)
        ->factory([service(ParserFactory::class), 'createForNewestSupportedVersion']);

    $services->set(NodeFinder::class);
};
