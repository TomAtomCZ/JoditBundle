<?php

namespace TomAtom\JoditBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use TomAtom\JoditBundle\Controller\ConnectorController;

/**
 * Textarea edited by the Jodit rich text editor (https://xdsoft.net/jodit/).
 *
 * The settings of the editor are in the data-jodit attribute: the Jodit options (a preset from the bundle
 * configuration with the "jodit_options" of the field) and, for users allowed to use it, the URL of the file browser
 * connector with a CSRF token. The form theme of the bundle (@TomAtomJodit/form/jodit_widget.html.twig) adds the
 * scripts and styles of the editor once per page.
 */
class JoditType extends AbstractType
{
    /**
     * @param array<string, array<string, mixed>> $configs Presets of Jodit options
     */
    public function __construct(
        private readonly array                          $configs,
        private readonly ?string                        $defaultConfig,
        private readonly bool                           $includeAssets,
        private readonly bool                           $fileBrowserEnabled,
        private readonly string                         $fileBrowserRole,
        private readonly UrlGeneratorInterface          $urlGenerator,
        private readonly ?AuthorizationCheckerInterface $authorizationChecker = null,
        private readonly ?CsrfTokenManagerInterface     $csrfTokenManager = null,
        private readonly ?RequestStack                  $requestStack = null,
    )
    {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'config' => null,
            'jodit_options' => [],
            'file_browser' => true,
        ]);
        $resolver->setAllowedTypes('config', ['null', 'string']);
        $resolver->setAllowedTypes('jodit_options', 'array');
        $resolver->setAllowedTypes('file_browser', 'bool');
        $resolver->setInfo('config', 'Name of a preset of Jodit options from the "configs" of the bundle configuration');
        $resolver->setInfo('jodit_options', 'Jodit options of this field, they are merged into the preset');
        $resolver->setInfo('file_browser', 'Whether the editor uploads files and offers the file browser (if the user may use it)');
        $resolver->setNormalizer('config', function (Options $options, ?string $config): ?string {
            if ($config !== null && !isset($this->configs[$config])) {
                throw new InvalidOptionsException(sprintf('The Jodit config "%s" does not exist, the configs are: "%s".', $config, implode('", "', array_keys($this->configs))));
            }

            return $config;
        });
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $configName = $options['config'] ?? $this->defaultConfig;
        $joditOptions = self::merge($configName !== null ? ($this->configs[$configName] ?? []) : [], $options['jodit_options']);
        $locale = $this->requestStack?->getCurrentRequest()?->getLocale();

        $view->vars['attr']['data-jodit'] = json_encode([
            'options' => (object)$joditOptions,
            'locale' => $locale,
            'fileBrowser' => $options['file_browser'] ? $this->getFileBrowser($locale) : null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // The prototype of a collection is in an attribute, its scripts would not run: they are added before </body>
        // of the page instead (AssetsListener), unless a real field adds them
        $inPrototype = self::isInPrototype($form);
        $view->vars['jodit_include_assets'] = $this->includeAssets && !$inPrototype;
        $view->vars['jodit_assets_later'] = $this->includeAssets && $inPrototype;
    }

    public function getParent(): string
    {
        return TextareaType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'jodit';
    }

    /**
     * @return array{url: string, csrfToken: string}|null
     */
    private function getFileBrowser(?string $locale): ?array
    {
        if (!$this->fileBrowserEnabled || $this->csrfTokenManager === null || $this->authorizationChecker === null
            || !$this->authorizationChecker->isGranted($this->fileBrowserRole)) {
            return null;
        }

        return [
            'url' => $this->urlGenerator->generate('tom_atom_jodit_connector', $locale !== null ? ['locale' => $locale] : []),
            'csrfToken' => $this->csrfTokenManager->getToken(ConnectorController::CSRF_TOKEN_ID)->getValue(),
        ];
    }

    /**
     * Merges Jodit options: objects (associative arrays) are merged recursively, lists (e.g. "buttons") are replaced
     *
     * @param array<mixed> $options
     * @param array<mixed> $overrides
     *
     * @return array<mixed>
     */
    public static function merge(array $options, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $options[$key] = \is_array($value) && !array_is_list($value) && isset($options[$key]) && \is_array($options[$key]) && !array_is_list($options[$key])
                ? self::merge($options[$key], $value)
                : $value;
        }

        return $options;
    }

    private static function isInPrototype(FormInterface $form): bool
    {
        for ($child = $form, $parent = $form->getParent(); $parent !== null; $child = $parent, $parent = $parent->getParent()) {
            $config = $parent->getConfig();
            if ($config->hasAttribute('prototype') && $config->getAttribute('prototype') === $child) {
                return true;
            }
        }

        return false;
    }
}
