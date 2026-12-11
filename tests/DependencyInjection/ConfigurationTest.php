<?php

namespace TomAtom\JoditBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use TomAtom\JoditBundle\TomAtomJoditBundle;

class ConfigurationTest extends TestCase
{
    #[DataProvider('validSizes')]
    public function testValidMaxFileSizesAreAccepted(string|int $size): void
    {
        self::assertSame($size, self::process(['file_browser' => ['max_file_size' => $size]])['file_browser']['max_file_size']);
    }

    public static function validSizes(): iterable
    {
        yield ['32M'];
        yield ['512k'];
        yield ['1G'];
        yield ['1048576'];
        yield [1048576];
        yield [0];
    }

    #[DataProvider('invalidSizes')]
    public function testInvalidMaxFileSizesAreRejected(string $size): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a size');

        self::process(['file_browser' => ['max_file_size' => $size]]);
    }

    public static function invalidSizes(): iterable
    {
        // "32MB" would be 32 bytes, "1.5G" 1 GB
        yield ['32MB'];
        yield ['1.5G'];
        yield ['10 MB'];
        yield ['unlimited'];
        yield [''];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function process(array $config): array
    {
        $extension = (new TomAtomJoditBundle())->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);

        return (new Processor())->processConfiguration($configuration, [$config]);
    }
}
