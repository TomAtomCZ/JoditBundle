<?php

namespace TomAtom\JoditBundle\EventListener;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use TomAtom\JoditBundle\Twig\JoditRuntime;

/**
 * Adds the styles and scripts of the editor before </body> of a page whose Jodit fields could not add them: they are
 * only in prototypes of collections (e.g. of an empty collection), which are in attributes. Pages without </body>
 * (fragments loaded by AJAX) are left as they are.
 */
class AssetsListener
{
    public function __construct(private readonly JoditRuntime $runtime)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$event->isMainRequest() || !$this->runtime->areAssetsMissing()
            || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse
            || !str_contains((string)$response->headers->get('Content-Type', 'text/html'), 'html')) {
            return;
        }

        $content = $response->getContent();
        $position = \is_string($content) ? strripos($content, '</body>') : false;
        if ($position === false) {
            return;
        }

        $response->setContent(substr_replace($content, $this->runtime->renderAssets(), $position, 0));
        $response->headers->remove('Content-Length');
    }
}
