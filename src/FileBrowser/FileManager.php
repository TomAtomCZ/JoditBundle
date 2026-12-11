<?php

namespace TomAtom\JoditBundle\FileBrowser;

use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Files and folders of the file browser. Everything happens inside the root directory:
 *
 *  - paths from requests are relative to the root, ".." cannot leave it and nothing outside it is reached through
 *    a symbolic link,
 *  - hidden entries (".htaccess", "_thumbs" with the thumbnails) and names which are not safe in HTML or URLs are
 *    neither listed nor accessible (Jodit puts the names to its HTML unescaped),
 *  - only files with the allowed extensions are listed, uploaded and renamed, names of new files and folders are made
 *    safe for URLs ("Žluťoučký kůň.JPG" is "zlutoucky-kun.jpg", "x.php.jpg" is "x-php.jpg"),
 *  - images are checked to be images of the type of their extension, other files must not contain HTML,
 *  - uploaded images larger than the maximum size are downscaled.
 */
class FileManager
{
    public const THUMBS_DIRECTORY = '_thumbs';

    /**
     * Shown as images (with thumbnails), an uploaded file with one of these extensions must be a valid image
     */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];

    /**
     * Never allowed, even when configured: scripts the web server could run, programs Windows would run when they are
     * downloaded from the (trusted) website and files browsers would run as HTML (on the domain of the website, so
     * with the session of the administrator)
     */
    public const DENIED_EXTENSIONS = [
        // Server scripts (PHP, CGI, ASP, JSP, ColdFusion, server side includes) and the configuration of Apache
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar', 'phps', 'pgif',
        'inc', 'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'asa', 'ashx', 'asmx', 'axd', 'cer', 'cdx',
        'config', 'jsp', 'jspx', 'jsw', 'jsv', 'jspf', 'cfm', 'cfml', 'cfc', 'shtml', 'shtm', 'stm', 'htaccess',
        'htpasswd',
        // Windows programs and scripts
        'exe', 'com', 'bat', 'cmd', 'dll', 'msi', 'msp', 'scr', 'pif', 'cpl', 'vbs', 'vbe', 'jse', 'wsf', 'wsh', 'hta',
        'ps1', 'psm1', 'jar', 'lnk', 'reg', 'msc', 'application', 'gadget',
        // HTML and documents browsers run scripts in
        'html', 'htm', 'xhtml', 'xht', 'mht', 'mhtml', 'svg', 'svgz', 'js', 'mjs', 'xml', 'xsl', 'xslt', 'swf',
    ];

    /**
     * HTML at the start of a file (the check of CKFinder): browsers could run it as a page
     */
    private const HTML_PATTERNS = [
        '/<!DOCTYPE\W*X?HTML/i',
        '/<(?:body|head|html|img|pre|script|table|title|iframe|object|embed|svg)[\s>\/]/i',
        '/type\s*=\s*[\'"]?\s*(?:\w*\/)?(?:ecma|java)/i',
        '/(?:href|src|data)\s*=\s*[\'"]?\s*(?:ecma|java)script:/i',
        '/url\s*\(\s*[\'"]?\s*(?:ecma|java)script:/i',
    ];

    /**
     * Seconds a listing may spend by making the missing thumbnails, the rest is made by the next listings
     */
    private const THUMBNAILS_TIME_LIMIT = 2.0;

    private readonly SluggerInterface $slugger;
    private readonly Filesystem $filesystem;
    /** @var list<string> */
    private readonly array $allowedExtensions;
    private ?string $rootPath = null;

    /**
     * @param string $root Directory of the files, created when it does not exist
     * @param string $baseUrl URL of the root directory
     * @param list<string> $allowedExtensions
     * @param int $maxFileSize Bytes, 0 for no limit (except the limits of PHP)
     * @param int $maxImageWidth Larger uploaded images are downscaled, 0 for no limit
     * @param int $maxImageHeight Larger uploaded images are downscaled, 0 for no limit
     * @param int $thumbnailSize Maximum width and height of the thumbnails
     */
    public function __construct(
        private readonly string         $root,
        private readonly string         $baseUrl,
        array                           $allowedExtensions,
        private readonly int            $maxFileSize,
        private readonly ImageProcessor $images,
        private readonly int            $maxImageWidth = 1600,
        private readonly int            $maxImageHeight = 1200,
        private readonly int            $thumbnailSize = 200,
        ?SluggerInterface               $slugger = null,
    )
    {
        $this->allowedExtensions = array_values(array_diff(
            array_unique(array_map(static fn(string $extension): string => strtolower(ltrim(trim($extension), '.')), $allowedExtensions)),
            self::DENIED_EXTENSIONS,
            ['']
        ));
        $this->slugger = $slugger ?? new AsciiSlugger();
        $this->filesystem = new Filesystem();
    }

    /**
     * @return list<string>
     */
    public function getAllowedExtensions(): array
    {
        return $this->allowedExtensions;
    }

    public function getMaxFileSize(): int
    {
        return $this->maxFileSize;
    }

    public function canEditImages(): bool
    {
        return $this->images->isAvailable();
    }

    /**
     * URL of the folder, with a slash at the end
     */
    public function getUrl(string $path = ''): string
    {
        $path = $this->normalizePath($path);

        return rtrim($this->baseUrl, '/') . '/' . ($path === '' ? '' : $path . '/');
    }

    /**
     * The path as Jodit uses it: "" for the root, "a/b/" for a folder
     */
    public function formatPath(string $path): string
    {
        $path = $this->normalizePath($path);

        return $path === '' ? '' : $path . '/';
    }

    /**
     * Relative path of a folder ("a/b"), "." and ".." are resolved, but it cannot get above the root
     */
    public function normalizePath(string $path): string
    {
        $invalid = new FolderNotFoundException('The folder does not exist.');
        if (str_contains($path, "\0")) {
            throw $invalid;
        }

        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw $invalid;
                }
                array_pop($segments);
                continue;
            }
            if (!$this->isVisibleName($segment)) {
                throw $invalid;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Names of the subfolders, ".." first in a subfolder (Jodit shows only the subfolders of the current folder)
     *
     * @return list<string>
     */
    public function listFolders(string $path): array
    {
        $directory = $this->directory($path);
        $folders = [];
        foreach ($this->scan($directory) as $name) {
            if (is_dir($directory . '/' . $name) && $this->isInsideRoot($directory . '/' . $name)) {
                $folders[] = $name;
            }
        }
        natcasesort($folders);

        return [...($this->normalizePath($path) === '' ? [] : ['..']), ...$folders];
    }

    /**
     * Files of the folder in the format of Jodit. The missing thumbnails of images are made (for some time).
     *
     * @return list<array{file: string, thumb?: string, changed: int, size: string, isImage: bool}>
     */
    public function listFiles(string $path, bool $onlyImages = false): array
    {
        $directory = $this->directory($path);
        $thumbnailsUntil = microtime(true) + self::THUMBNAILS_TIME_LIMIT;
        $files = [];
        foreach ($this->scan($directory) as $name) {
            $file = $directory . '/' . $name;
            if (!$this->isAllowedFile($name) || !is_file($file) || !$this->isInsideRoot($file)) {
                continue;
            }
            $isImage = $this->isImage($name);
            if ($onlyImages && !$isImage) {
                continue;
            }

            $item = [
                'file' => $name,
                // Milliseconds, Jodit shows them in the format of the browser language
                'changed' => (int)filemtime($file) * 1000,
                'size' => self::humanSize((int)filesize($file)),
                'isImage' => $isImage,
            ];
            if ($isImage && ($thumbnail = $this->thumbnail($directory, $name, microtime(true) < $thumbnailsUntil)) !== null) {
                $item['thumb'] = $thumbnail;
            }
            $files[] = $item;
        }

        return $files;
    }

    /**
     * @return string Name of the new folder
     */
    public function createFolder(string $path, string $name): string
    {
        $directory = $this->directory($path);
        $name = $this->safeFolderName($name);
        if (file_exists($directory . '/' . $name) || is_link($directory . '/' . $name)) {
            throw new FileBrowserException('The folder "%name%" already exists.', ['%name%' => $name]);
        }

        try {
            $this->filesystem->mkdir($directory . '/' . $name, 0775);
        } catch (IOExceptionInterface $e) {
            throw new FileBrowserException('The folder "%name%" cannot be created.', ['%name%' => $name], $e);
        }

        return $name;
    }

    /**
     * @return array{name: string, isImage: bool}
     */
    public function upload(string $path, UploadedFile $file): array
    {
        $originalName = $file->getClientOriginalName();
        if (!$file->isValid()) {
            throw match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => new FileBrowserException('The file "%name%" is too large, the maximum size is %size%.', ['%name%' => $originalName, '%size%' => self::humanSize((int)UploadedFile::getMaxFilesize())]),
                UPLOAD_ERR_PARTIAL => new FileBrowserException('The file "%name%" was uploaded only partially, try it again.', ['%name%' => $originalName]),
                default => new FileBrowserException('The file "%name%" cannot be saved.', ['%name%' => $originalName]),
            };
        }
        if ($this->maxFileSize > 0 && (int)$file->getSize() > $this->maxFileSize) {
            throw new FileBrowserException('The file "%name%" is too large, the maximum size is %size%.', ['%name%' => $originalName, '%size%' => self::humanSize($this->maxFileSize)]);
        }

        $directory = $this->directory($path);
        $name = $this->safeFileName($originalName);
        $content = (string)@file_get_contents($file->getPathname(), false, null, 0, 1024);
        foreach (self::HTML_PATTERNS as $pattern) {
            if (preg_match($pattern, $content)) {
                throw new FileBrowserException('The file "%name%" contains HTML, it cannot be uploaded.', ['%name%' => $originalName]);
            }
        }

        $image = null;
        if ($this->isImage($name)) {
            // The extension of the detected type (a PNG named "x.jpg" is "x.png"), the client name is not trusted
            $image = $this->images->getInfo($file->getPathname());
            $extension = $image === null ? null : $this->extensionOfType($image['type'], $this->extension($name));
            if ($extension === null) {
                throw new FileBrowserException('The file "%name%" is not a valid image.', ['%name%' => $originalName]);
            }
            $name = pathinfo($name, PATHINFO_FILENAME) . '.' . $extension;
            $newSize = $this->getDownscaledSize($image);
            if ($newSize !== null && !$this->images->hasMemoryFor($image, $newSize[0], $newSize[1], false)) {
                throw new FileBrowserException('The image "%name%" is too large (%width% × %height% px), make it smaller first.', ['%name%' => $originalName, '%width%' => $image['width'], '%height%' => $image['height']]);
            }
        }

        $name = $this->reserveName($directory, $name)
            ?? throw new FileBrowserException('The file "%name%" cannot be saved.', ['%name%' => $originalName]);
        try {
            $this->save($file, $directory, $name, $image, $originalName);
        } catch (FileBrowserException $e) {
            // The empty file which reserved the name
            @unlink($directory . '/' . $name);
            throw $e;
        }

        if ($image !== null) {
            $this->thumbnail($directory, $name, true);
        }

        return ['name' => $name, 'isImage' => $image !== null];
    }

    public function removeFile(string $path, string $name): void
    {
        $directory = $this->directory($path);
        $this->remove($this->file($directory, $name));
        $this->removeThumbnail($directory, $name);
    }

    public function removeFolder(string $path, string $name): void
    {
        $this->remove($this->folder($this->directory($path), $name));
    }

    /**
     * The extension cannot be changed, a name without it gets the current one
     *
     * @return string The new name
     */
    public function renameFile(string $path, string $name, string $newName): string
    {
        $directory = $this->directory($path);
        $file = $this->file($directory, $name);
        $newName = $this->safeFileName($this->withExtension($newName, $name));
        if ($newName === $name) {
            return $name;
        }

        $this->rename($file, $directory . '/' . $newName, $newName);
        $this->removeThumbnail($directory, $name);

        return $newName;
    }

    /**
     * @return string The new name
     */
    public function renameFolder(string $path, string $name, string $newName): string
    {
        $directory = $this->directory($path);
        $folder = $this->folder($directory, $name);
        $newName = $this->safeFolderName($newName);
        if ($newName === $name) {
            return $name;
        }

        $this->rename($folder, $directory . '/' . $newName, $newName);

        return $newName;
    }

    /**
     * @param string $from Path of the file ("a/b/x.jpg")
     * @param string $to Path of the target folder
     */
    public function moveFile(string $from, string $to): void
    {
        [$sourcePath, $name] = $this->splitPath($from);
        $sourceDirectory = $this->directory($sourcePath);
        $file = $this->file($sourceDirectory, $name);
        $targetDirectory = $this->directory($to);
        if ($this->normalizePath($to) === $sourcePath) {
            return;
        }

        $this->rename($file, $targetDirectory . '/' . $name, $name);
        $this->removeThumbnail($sourceDirectory, $name);
    }

    /**
     * @param string $from Path of the folder ("a/b/")
     * @param string $to Path of the target folder
     */
    public function moveFolder(string $from, string $to): void
    {
        [$sourcePath, $name] = $this->splitPath($from);
        $folder = $this->folder($this->directory($sourcePath), $name);
        $targetPath = $this->normalizePath($to);
        $targetDirectory = $this->directory($targetPath);
        $folderPath = ltrim($sourcePath . '/' . $name, '/');
        if ($targetPath === $folderPath || str_starts_with($targetPath . '/', $folderPath . '/')) {
            throw new FileBrowserException('A folder cannot be moved into itself.');
        }
        if ($targetPath === $sourcePath) {
            return;
        }

        $this->rename($folder, $targetDirectory . '/' . $name, $name);
    }

    /**
     * Resizes the image, to a new file if the new name is another one
     *
     * @return string Name of the resized image
     */
    public function resizeImage(string $path, string $name, ?string $newName, int $width, int $height): string
    {
        [$directory, $file, $target] = $this->imageTarget($path, $name, $newName);
        $this->images->resize($file, $directory . '/' . $target, $width, $height);
        $this->removeThumbnail($directory, $target);

        return $target;
    }

    /**
     * Crops the image, to a new file if the new name is another one
     *
     * @return string Name of the cropped image
     */
    public function cropImage(string $path, string $name, ?string $newName, int $x, int $y, int $width, int $height): string
    {
        [$directory, $file, $target] = $this->imageTarget($path, $name, $newName);
        $this->images->crop($file, $directory . '/' . $target, $x, $y, $width, $height);
        $this->removeThumbnail($directory, $target);

        return $target;
    }

    /**
     * The file of an URL (e.g. of an image in the content)
     *
     * @return array{path: string, name: string}
     */
    public function findByUrl(string $url): array
    {
        $urlPath = parse_url($url, PHP_URL_PATH);
        $basePath = rtrim((string)(parse_url($this->baseUrl, PHP_URL_PATH) ?? ''), '/') . '/';
        if (!\is_string($urlPath) || !str_starts_with($urlPath, $basePath)) {
            throw new FileBrowserException('The file is not in the file browser.');
        }

        try {
            [$path, $name] = $this->splitPath(rawurldecode(substr($urlPath, \strlen($basePath))));
            $this->file($this->directory($path), $name);
        } catch (FileBrowserException $e) {
            throw new FileBrowserException('The file is not in the file browser.', [], $e);
        }

        return ['path' => $this->formatPath($path), 'name' => $name];
    }

    public function isImage(string $name): bool
    {
        return \in_array($this->extension($name), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * A name which can be listed and used: not hidden, not the thumbnails and safe in HTML and URLs
     */
    public function isVisibleName(string $name): bool
    {
        return $name !== ''
            && !str_starts_with($name, '.')
            && $name !== self::THUMBS_DIRECTORY
            && \strlen($name) <= 255
            && preg_match('//u', $name) === 1
            && preg_match('/[\/\\\\<>"\'&%#?`\x00-\x1F\x7F]/', $name) === 0;
    }

    /**
     * @return array{0: string, 1: string, 2: string} The directory, the image and the name of the target
     */
    private function imageTarget(string $path, string $name, ?string $newName): array
    {
        $directory = $this->directory($path);
        $file = $this->file($directory, $name);
        if (!$this->isImage($name)) {
            throw new FileBrowserException('The file is not a valid image.');
        }

        $target = $newName === null || trim($newName) === '' || $newName === $name
            ? $name
            : $this->safeFileName($this->withExtension($newName, $name));
        if ($target !== $name && (file_exists($directory . '/' . $target) || is_link($directory . '/' . $target))) {
            throw new FileBrowserException('The file "%name%" already exists.', ['%name%' => $target]);
        }

        return [$directory, $file, $target];
    }

    /**
     * Absolute path of an existing folder inside the root
     */
    private function directory(string $path): string
    {
        $relative = $this->normalizePath($path);
        $directory = $relative === '' ? $this->getRootPath() : $this->getRootPath() . '/' . $relative;
        if (!is_dir($directory) || !$this->isInsideRoot($directory)) {
            throw self::folderNotFound($relative);
        }

        return $directory;
    }

    private function file(string $directory, string $name): string
    {
        $file = $directory . '/' . $name;
        if (!$this->isAllowedFile($name) || !is_file($file) || !$this->isInsideRoot($file)) {
            throw new FileBrowserException('The file "%name%" does not exist.', ['%name%' => $name]);
        }

        return $file;
    }

    private function folder(string $directory, string $name): string
    {
        $folder = $directory . '/' . $name;
        if (!$this->isVisibleName($name) || !is_dir($folder) || !$this->isInsideRoot($folder)) {
            throw self::folderNotFound($name);
        }

        return $folder;
    }

    /**
     * Visible names in the directory
     *
     * @return list<string>
     */
    private function scan(string $directory): array
    {
        $names = @scandir($directory);

        return $names === false ? [] : array_values(array_filter($names, $this->isVisibleName(...)));
    }

    private function getRootPath(): string
    {
        if ($this->rootPath === null) {
            if (!is_dir($this->root)) {
                $this->filesystem->mkdir($this->root, 0775);
            }
            $rootPath = realpath($this->root);
            if ($rootPath === false) {
                throw new \RuntimeException(sprintf('The root directory "%s" of the Jodit file browser does not exist.', $this->root));
            }
            $this->rootPath = rtrim(self::slashes($rootPath), '/');
        }

        return $this->rootPath;
    }

    /**
     * Whether the path (after the symbolic links) is inside the root
     */
    private function isInsideRoot(string $path): bool
    {
        $realPath = realpath($path);
        if ($realPath === false) {
            return false;
        }
        $realPath = self::slashes($realPath);
        $root = $this->getRootPath();

        return $realPath === $root || str_starts_with($realPath, $root . '/');
    }

    /**
     * Paths with "/" (realpath() gives "\" on Windows, PHP accepts both there). Elsewhere "\" is a character of names.
     */
    private static function slashes(string $path): string
    {
        return \DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    private function isAllowedFile(string $name): bool
    {
        return $this->isVisibleName($name) && \in_array($this->extension($name), $this->allowedExtensions, true);
    }

    private function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * A safe name of a new file: lowercase ASCII letters, digits and dashes with an allowed extension
     */
    private function safeFileName(string $name): string
    {
        $extension = $this->extension($name);
        if ($extension === '') {
            throw new FileBrowserException('The file "%name%" has no extension.', ['%name%' => $name]);
        }
        if (!\in_array($extension, $this->allowedExtensions, true)) {
            throw new FileBrowserException('Files of the type "%extension%" are not allowed, allowed are: %allowed%.', ['%extension%' => $extension, '%allowed%' => implode(', ', $this->allowedExtensions)]);
        }

        $baseName = $this->slug(pathinfo($name, PATHINFO_FILENAME));

        return ($baseName === '' ? 'file' : $baseName) . '.' . $extension;
    }

    private function safeFolderName(string $name): string
    {
        $name = $this->slug($name);
        if ($name === '') {
            throw new FileBrowserException('Enter a name of the folder.');
        }

        return $name;
    }

    private function slug(string $name): string
    {
        return trim(substr(strtolower($this->slugger->slug($name)->toString()), 0, 100), '-');
    }

    /**
     * The new name with the extension of the current one: it is added when missing, another one is an error
     */
    private function withExtension(string $newName, string $currentName): string
    {
        $currentExtension = $this->extension($currentName);
        $newExtension = $this->extension($newName);
        if ($newExtension === '' || !\in_array($newExtension, [...self::IMAGE_EXTENSIONS, ...$this->allowedExtensions], true)) {
            return $newName . '.' . $currentExtension;
        }
        if ($newExtension !== $currentExtension) {
            throw new FileBrowserException('The extension of the file cannot be changed.');
        }

        return $newName;
    }

    /**
     * @return array{0: string, 1: string} The path of the folder and the name
     */
    private function splitPath(string $path): array
    {
        $path = $this->normalizePath($path);
        if ($path === '') {
            throw new FileBrowserException('The folder does not exist.');
        }
        $position = strrpos($path, '/');

        return $position === false ? ['', $path] : [substr($path, 0, $position), substr($path, $position + 1)];
    }

    /**
     * A free name in the directory ("-1", "-2"… is added), it is taken by an empty file at once: uploads of the same
     * name at the same time get different names
     *
     * @return string|null null if no file can be created in the directory
     */
    private function reserveName(string $directory, string $name): ?string
    {
        $baseName = pathinfo($name, PATHINFO_FILENAME);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        for ($i = 1; $i <= 10000; ++$i) {
            $path = $directory . '/' . $name;
            // "x" fails if the file exists, but it creates the missing target of a symbolic link
            $handle = is_link($path) ? false : @fopen($path, 'x');
            if ($handle !== false) {
                fclose($handle);

                return $name;
            }
            if (!file_exists($path) && !is_link($path)) {
                return null;
            }
            $name = $baseName . '-' . $i . '.' . $extension;
        }

        return null;
    }

    /**
     * Saves the uploaded file over the empty file of its name. A large image is downscaled from the uploaded file,
     * a JPEG photo is saved without its metadata (the location where it was taken…): when GD cannot read the image,
     * nothing else is saved.
     *
     * @param array{width: int, height: int, type: string, orientation: int}|null $image
     */
    private function save(UploadedFile $file, string $directory, string $name, ?array $image, string $originalName): void
    {
        try {
            $saved = $image !== null && (
                ($this->getDownscaledSize($image) !== null
                    && $this->images->fit($file->getPathname(), $directory . '/' . $name, $this->maxImageWidth, $this->maxImageHeight))
                || $this->images->removeMetadata($file->getPathname(), $directory . '/' . $name)
            );
        } catch (InvalidImageException $e) {
            throw new FileBrowserException('The file "%name%" is not a valid image.', ['%name%' => $originalName], $e);
        } catch (FileBrowserException $e) {
            throw new FileBrowserException('The file "%name%" cannot be saved.', ['%name%' => $originalName], $e);
        }

        if (!$saved) {
            try {
                $file->move($directory, $name);
            } catch (\Throwable $e) {
                throw new FileBrowserException('The file "%name%" cannot be saved.', ['%name%' => $originalName], $e);
            }
        }
    }

    private function rename(string $source, string $target, string $name): void
    {
        if (file_exists($target) || is_link($target)) {
            throw new FileBrowserException(is_dir($source) ? 'The folder "%name%" already exists.' : 'The file "%name%" already exists.', ['%name%' => $name]);
        }

        try {
            $this->filesystem->rename($source, $target);
        } catch (IOExceptionInterface $e) {
            throw new FileBrowserException('The file "%name%" cannot be changed.', ['%name%' => basename($source)], $e);
        }
    }

    private function remove(string $path): void
    {
        try {
            // Symbolic links are removed, not their targets
            $this->filesystem->remove($path);
        } catch (IOExceptionInterface $e) {
            throw new FileBrowserException('The file "%name%" cannot be removed.', ['%name%' => basename($path)], $e);
        }
    }

    /**
     * Size of the uploaded image downscaled to the maximum size, null if it is not larger (or GD cannot process it)
     *
     * @param array{width: int, height: int, type: string, orientation: int} $image
     *
     * @return array{0: int, 1: int}|null
     */
    private function getDownscaledSize(array $image): ?array
    {
        return $this->images->supports($image['type'])
            ? $this->images->getFitSize($image, $this->maxImageWidth, $this->maxImageHeight)
            : null;
    }

    /**
     * Extension for the detected image type, the given one if it matches ("jpeg" stays "jpeg"), null if the type is
     * not allowed
     */
    private function extensionOfType(string $type, string $extension): ?string
    {
        $extensions = $type === 'jpeg' ? ['jpg', 'jpeg'] : [$type];
        if (\in_array($extension, $extensions, true)) {
            return $extension;
        }

        foreach ($extensions as $candidate) {
            if (\in_array($candidate, $this->allowedExtensions, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Thumbnail of the image in "_thumbs" of its folder, made when it is missing or older than the image. Small images
     * have none, they are found by the header of the file. An image GD cannot read gets an empty file instead: it is
     * not read by each listing again, until it changes.
     *
     * @return string|null Its path relative to the folder, null if there is none (Jodit shows the image)
     */
    private function thumbnail(string $directory, string $name, bool $make): ?string
    {
        $image = $directory . '/' . $name;
        $thumbnail = $directory . '/' . self::THUMBS_DIRECTORY . '/' . $name;
        $exists = is_file($thumbnail);
        if ($exists && filemtime($thumbnail) >= filemtime($image)) {
            return filesize($thumbnail) > 0 ? self::THUMBS_DIRECTORY . '/' . $name : null;
        }
        if (!$make) {
            return null;
        }
        if ($exists) {
            // Of an older version of the image
            @unlink($thumbnail);
        }
        if (!$this->images->canDownscale($image, $this->thumbnailSize)) {
            return null;
        }

        try {
            if (!is_dir(\dirname($thumbnail))) {
                $this->filesystem->mkdir(\dirname($thumbnail), 0775);
            }
            if ($this->images->fit($image, $thumbnail, $this->thumbnailSize, $this->thumbnailSize, false)) {
                return self::THUMBS_DIRECTORY . '/' . $name;
            }
        } catch (InvalidImageException) {
            @touch($thumbnail);
        } catch (FileBrowserException|IOExceptionInterface) {
            // The thumbnail cannot be saved, Jodit shows the image
        }

        return null;
    }

    private function removeThumbnail(string $directory, string $name): void
    {
        $thumbnail = $directory . '/' . self::THUMBS_DIRECTORY . '/' . $name;
        if (is_file($thumbnail)) {
            @unlink($thumbnail);
        }
    }

    private static function folderNotFound(string $path): FolderNotFoundException
    {
        return new FolderNotFoundException('The folder "%name%" does not exist.', ['%name%' => $path]);
    }

    /**
     * Size as Jodit parses it ("12.5 KB")
     */
    public static function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float)$bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < \count($units) - 1) {
            $size /= 1024;
            ++$unit;
        }

        return ($unit === 0 ? (string)$bytes : rtrim(rtrim(number_format($size, 1, '.', ''), '0'), '.')) . ' ' . $units[$unit];
    }
}
