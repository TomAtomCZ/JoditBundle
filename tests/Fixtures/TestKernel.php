<?php

namespace TomAtom\JoditBundle\Tests\Fixtures;

use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use TomAtom\JoditBundle\TomAtomJoditBundle;

class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public static function getFilesDirectory(): string
    {
        return sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/files';
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new SecurityBundle(), new TwigBundle(), new TomAtomJoditBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'translator' => ['fallbacks' => ['en']],
            'form' => true,
            'assets' => true,
        ]);
        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['users' => ['memory' => ['users' => [
                'admin' => ['password' => 'admin', 'roles' => ['ROLE_ADMIN']],
                'user' => ['password' => 'user', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users', 'http_basic' => null]],
        ]);
        $container->extension('twig', [
            'default_path' => __DIR__ . '/templates',
            'strict_variables' => true,
        ]);
        $container->extension('tom_atom_jodit', [
            'configs' => [
                'simple' => ['buttons' => ['bold', 'italic', 'browseServer'], 'minHeight' => 100],
            ],
            'file_browser' => [
                'root' => self::getFilesDirectory(),
                'base_url' => '/uploads/jodit/',
                'max_file_size' => '1M',
                'images' => ['max_width' => 400, 'max_height' => 300, 'thumbnail_size' => 50],
            ],
        ]);

        $services = $container->services();
        // Expected errors (e.g. 405 responses) are not printed to the test output
        $services->set('logger', NullLogger::class);
        $services
            ->set(TestController::class)
            ->autowire()
            ->public()
            ->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@TomAtomJoditBundle/config/routes.php')->prefix('/admin');
        $routes->add('test_form', '/form')->controller(TestController::class);
        $routes->add('test_collection', '/collection')->controller([TestController::class, 'collection']);
    }
}
