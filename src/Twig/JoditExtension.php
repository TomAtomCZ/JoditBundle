<?php

namespace TomAtom\JoditBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class JoditExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            // {{ jodit_assets() }}: styles and scripts of the editor, once per page
            new TwigFunction('jodit_assets', [JoditRuntime::class, 'renderAssets'], ['is_safe' => ['html']]),
            // {% do jodit_assets_later() %}: the assets before </body> of the page, unless they are rendered meanwhile
            new TwigFunction('jodit_assets_later', [JoditRuntime::class, 'renderAssetsLater']),
        ];
    }
}
