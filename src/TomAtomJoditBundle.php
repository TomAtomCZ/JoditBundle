<?php

namespace TomAtom\JoditBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use TomAtom\JoditBundle\Controller\ConnectorController;
use TomAtom\JoditBundle\EventListener\AssetsListener;
use TomAtom\JoditBundle\FileBrowser\FileManager;
use TomAtom\JoditBundle\FileBrowser\ImageProcessor;
use TomAtom\JoditBundle\Form\Type\JoditType;
use TomAtom\JoditBundle\Twig\JoditExtension;
use TomAtom\JoditBundle\Twig\JoditRuntime;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

class TomAtomJoditBundle extends AbstractBundle
{
    public const DEFAULT_ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pps', 'ppsx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv',
        'zip', '7z', 'rar', 'gz', 'tgz', 'tar',
        'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'webm', 'mov', 'avi', 'wmv', 'mpg', 'mpeg',
    ];

    protected string $extensionAlias = 'tom_atom_jodit';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('configs')
                    ->info('Named presets of Jodit options (https://xdsoft.net/jodit/docs/), a field chooses one by its "config" option')
                    ->example(['simple' => ['buttons' => ['bold', 'italic', 'link'], 'minHeight' => 150]])
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->variablePrototype()->end()
                ->end()
                ->scalarNode('default_config')
                    ->info('The preset of the fields without the "config" option, none (the defaults of the bundle) by default')
                    ->defaultNull()
                ->end()
                ->booleanNode('include_assets')
                    ->info('Whether the fields add the styles and scripts of the editor, otherwise call {{ jodit_assets() }} in the layout')
                    ->defaultTrue()
                ->end()
                ->enumNode('dark_theme')
                    ->info('Look of the dark theme (dark pages, the "dark" theme option): "dark" of Jodit (gray) or "darker" (black, the colors of the dark scheme of EasyAdmin)')
                    ->values(['dark', 'darker'])
                    ->defaultValue('dark')
                ->end()
                ->arrayNode('file_browser')
                    ->info('Uploads and the file browser of the editor')
                    ->addDefaultsIfNotSet()
                    ->canBeDisabled()
                    ->children()
                        ->scalarNode('root')
                            ->info('Directory of the files')
                            ->defaultValue('%kernel.project_dir%/public/uploads/jodit')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('base_url')
                            ->info('URL of the directory')
                            ->defaultValue('/uploads/jodit/')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('role')
                            ->info('Only users with this role (or another attribute of isGranted) may upload and browse files')
                            ->defaultValue('ROLE_ADMIN')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('max_file_size')
                            ->info('Maximum size of an uploaded file in bytes or with K, M or G, e.g. "32M", 0 for no limit (except the limits of PHP)')
                            ->defaultValue('32M')
                            ->validate()
                                ->ifTrue(static fn(mixed $size): bool => !\is_int($size) && !(\is_string($size) && preg_match('/^\d+[kmg]?$/i', trim($size))))
                                ->thenInvalid('The max_file_size %s is not a size: bytes or a number with K, M or G, e.g. "32M".')
                            ->end()
                        ->end()
                        ->arrayNode('allowed_extensions')
                            ->info('Files which may be uploaded, scripts, HTML, SVG and the like are never allowed')
                            ->scalarPrototype()->end()
                            ->defaultValue(self::DEFAULT_ALLOWED_EXTENSIONS)
                        ->end()
                        ->arrayNode('images')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('max_width')
                                    ->info('Wider uploaded images are downscaled (with GD), 0 for no limit')
                                    ->defaultValue(1600)->min(0)
                                ->end()
                                ->integerNode('max_height')
                                    ->info('Higher uploaded images are downscaled (with GD), 0 for no limit')
                                    ->defaultValue(1200)->min(0)
                                ->end()
                                ->integerNode('quality')
                                    ->info('Quality of the downscaled and edited JPEG, WebP and AVIF images')
                                    ->defaultValue(80)->min(1)->max(100)
                                ->end()
                                ->integerNode('thumbnail_size')
                                    ->info('Maximum width and height of the thumbnails in the file browser')
                                    ->defaultValue(200)->min(16)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('permissions')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('upload')->defaultTrue()->end()
                                ->booleanNode('remove')->defaultTrue()->end()
                                ->booleanNode('rename')->defaultTrue()->end()
                                ->booleanNode('move')->defaultTrue()->end()
                                ->booleanNode('create_folder')->defaultTrue()->end()
                                ->booleanNode('edit_images')->info('Resizing and cropping')->defaultTrue()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('twig', ['form_themes' => ['@TomAtomJodit/form/jodit_widget.html.twig']]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($config['default_config'] !== null && !isset($config['configs'][$config['default_config']])) {
            throw new InvalidConfigurationException(sprintf('The default_config "%s" of tom_atom_jodit is not among the configs.', $config['default_config']));
        }
        foreach ($config['configs'] as $name => $options) {
            if (!\is_array($options)) {
                throw new InvalidConfigurationException(sprintf('The config "%s" of tom_atom_jodit must be a map of Jodit options.', $name));
            }
        }

        $fileBrowser = $config['file_browser'];
        $denied = array_intersect(array_map('strtolower', $fileBrowser['allowed_extensions']), FileManager::DENIED_EXTENSIONS);
        if ($denied !== []) {
            throw new InvalidConfigurationException(sprintf('The extensions "%s" cannot be allowed in tom_atom_jodit.file_browser, the web server could run these files or browsers would run them as pages.', implode('", "', $denied)));
        }

        $services = $container->services();

        $services->set('tom_atom_jodit.image_processor', ImageProcessor::class)
            ->args([$fileBrowser['images']['quality']]);

        $services->set('tom_atom_jodit.file_manager', FileManager::class)
            ->args([
                $fileBrowser['root'],
                $fileBrowser['base_url'],
                $fileBrowser['allowed_extensions'],
                max(0, ImageProcessor::bytes((string)$fileBrowser['max_file_size'])),
                service('tom_atom_jodit.image_processor'),
                $fileBrowser['images']['max_width'],
                $fileBrowser['images']['max_height'],
                $fileBrowser['images']['thumbnail_size'],
            ]);
        $services->alias(FileManager::class, 'tom_atom_jodit.file_manager');

        $services->set('tom_atom_jodit.controller.connector', ConnectorController::class)
            ->public()
            ->args([
                service('tom_atom_jodit.file_manager'),
                service('security.authorization_checker')->nullOnInvalid(),
                service('security.csrf.token_manager')->nullOnInvalid(),
                service('translator')->nullOnInvalid(),
                $fileBrowser['enabled'],
                $fileBrowser['role'],
                $fileBrowser['permissions'],
            ])
            ->tag('controller.service_arguments');

        $services->set('tom_atom_jodit.form.type.jodit', JoditType::class)
            ->args([
                $config['configs'],
                $config['default_config'],
                $config['include_assets'],
                $fileBrowser['enabled'],
                $fileBrowser['role'],
                service('router'),
                service('security.authorization_checker')->nullOnInvalid(),
                service('security.csrf.token_manager')->nullOnInvalid(),
                service('request_stack')->nullOnInvalid(),
            ])
            ->tag('form.type');

        $services->set('tom_atom_jodit.twig.extension', JoditExtension::class)
            ->tag('twig.extension');

        $services->set('tom_atom_jodit.twig.runtime', JoditRuntime::class)
            ->args([service('assets.packages')->nullOnInvalid(), $config['dark_theme']])
            ->tag('twig.runtime')
            ->tag('kernel.reset', ['method' => 'reset']);

        if ($config['include_assets']) {
            $services->set('tom_atom_jodit.event_listener.assets', AssetsListener::class)
                ->args([service('tom_atom_jodit.twig.runtime')])
                ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => '__invoke']);
        }
    }
}
