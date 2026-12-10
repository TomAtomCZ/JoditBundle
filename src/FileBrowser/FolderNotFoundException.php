<?php

namespace TomAtom\JoditBundle\FileBrowser;

/**
 * A folder of a request does not exist (or is outside the root, hidden…). Listing a missing current folder is answered
 * with code 404: the file browser remembers the last folder, the script then opens the root folder.
 */
class FolderNotFoundException extends FileBrowserException
{
}
