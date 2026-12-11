<?php

namespace TomAtom\JoditBundle\FileBrowser;

/**
 * GD cannot read the image: its data is damaged (behind a valid header) or GD does not support its variant
 */
class InvalidImageException extends FileBrowserException
{
}
