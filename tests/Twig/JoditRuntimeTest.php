<?php

namespace TomAtom\JoditBundle\Tests\Twig;

use PHPUnit\Framework\TestCase;
use TomAtom\JoditBundle\Twig\JoditRuntime;

class JoditRuntimeTest extends TestCase
{
    public function testAssetsAreRenderedOnce(): void
    {
        $runtime = new JoditRuntime();
        $html = $runtime->renderAssets();

        self::assertStringContainsString('<link rel="stylesheet" href="/bundles/tomatomjodit/jodit/jodit.min.css">', $html);
        self::assertStringContainsString('<script src="/bundles/tomatomjodit/js/jodit-field.js" defer></script>', $html);
        self::assertStringNotContainsString('jodit-darker.css', $html);
        self::assertSame('', $runtime->renderAssets());

        $runtime->reset();
        self::assertSame($html, $runtime->renderAssets());
    }

    public function testDarkerThemeIsAddedAfterTheStylesOfJodit(): void
    {
        $html = (new JoditRuntime(null, 'darker'))->renderAssets();

        $darker = strpos($html, 'href="/bundles/tomatomjodit/css/jodit-darker.css"');
        self::assertNotFalse($darker);
        self::assertGreaterThan(strpos($html, 'jodit.min.css'), $darker);
    }
}
