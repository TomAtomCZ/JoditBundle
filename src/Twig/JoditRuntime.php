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
    public const SCRIPTS = [
        'bundles/tomatomjodit/jodit/jodit.min.js',
        'bundles/tomatomjodit/js/jodit-field.js',
    ];

    private bool $rendered = false;

    public function __construct(private readonly ?Packages $packages = null)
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

        $html = '';
        foreach (self::STYLESHEETS as $path) {
            $html .= '<link rel="stylesheet" href="' . $this->url($path) . '">';
        }
        foreach (self::SCRIPTS as $path) {
            $html .= '<script src="' . $this->url($path) . '" defer></script>';
        }

        return $html;
    }

    public function reset(): void
    {
        $this->rendered = false;
    }

    private function url(string $path): string
    {
        return htmlspecialchars($this->packages !== null ? $this->packages->getUrl($path) : '/' . $path, ENT_QUOTES);
    }
}
