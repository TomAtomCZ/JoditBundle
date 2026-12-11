<?php

namespace TomAtom\JoditBundle\Twig;

use Symfony\Component\Asset\Packages;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

class JoditRuntime implements RuntimeExtensionInterface, ResetInterface
{
    public const STYLESHEETS = [
        'bundles/tomatomjodit/jodit/jodit.min.css',
        'bundles/tomatomjodit/css/jodit-field.css',
    ];
    /** The "darker" theme (dark_theme: darker), it redefines the colors of the dark theme of Jodit */
    public const DARKER_STYLESHEET = 'bundles/tomatomjodit/css/jodit-darker.css';
    public const SCRIPTS = [
        'bundles/tomatomjodit/jodit/jodit.min.js',
        'bundles/tomatomjodit/js/jodit-field.js',
    ];

    private bool $rendered = false;
    private bool $needed = false;

    public function __construct(
        private readonly ?Packages $packages = null,
        private readonly string    $darkTheme = 'dark',
    )
    {
    }

    /**
     * The link and script tags of the editor, only the first time on the page (fields call it, the layout may
     * call it too). The scripts are deferred, they start the editors when the page is parsed.
     */
    public function renderAssets(): string
    {
        if ($this->rendered) {
            return '';
        }
        $this->rendered = true;

        $stylesheets = self::STYLESHEETS;
        if ($this->darkTheme === 'darker') {
            $stylesheets[] = self::DARKER_STYLESHEET;
        }

        $html = '';
        foreach ($stylesheets as $path) {
            $html .= '<link rel="stylesheet" href="' . $this->url($path) . '">';
        }
        foreach (self::SCRIPTS as $path) {
            $html .= '<script src="' . $this->url($path) . '" defer></script>';
        }

        return $html;
    }

    /**
     * The assets are needed, but they cannot be rendered here (a field in the prototype of a collection: it is in an
     * attribute, its scripts would not run). They are added before </body> of the page, unless they are rendered
     * meanwhile (by another field or the layout).
     */
    public function renderAssetsLater(): string
    {
        $this->needed = true;

        return '';
    }

    /**
     * Whether the assets are needed (see renderAssetsLater()) and they have not been rendered
     */
    public function areAssetsMissing(): bool
    {
        return $this->needed && !$this->rendered;
    }

    public function reset(): void
    {
        $this->rendered = false;
        $this->needed = false;
    }

    private function url(string $path): string
    {
        return htmlspecialchars($this->packages !== null ? $this->packages->getUrl($path) : '/' . $path, ENT_QUOTES);
    }
}
