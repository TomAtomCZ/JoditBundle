<?php

namespace TomAtom\JoditBundle\FileBrowser;

/**
 * Downscaling, thumbnails, resizing and cropping of images with GD. The EXIF orientation of photos is applied,
 * as browsers show them (GD does not keep the EXIF data).
 */
class ImageProcessor
{
    /**
     * Memory needed by GD per pixel (4 bytes of a true color image and some overhead), with a margin for the copy
     */
    private const BYTES_PER_PIXEL = 10;

    public function __construct(private readonly int $quality = 80)
    {
    }

    public function isAvailable(): bool
    {
        return \extension_loaded('gd');
    }

    /**
     * Size of the image as browsers show it (with the EXIF orientation) and its type (jpeg, png, gif, webp, bmp,
     * avif), null if the file is not an image of these types
     *
     * @return array{width: int, height: int, type: string}|null
     */
    public function getInfo(string $file): ?array
    {
        $info = @getimagesize($file);
        $type = \is_array($info) ? self::typeName($info[2]) : null;
        if ($type === null || empty($info[0]) || empty($info[1])) {
            return null;
        }

        [$width, $height] = [(int)$info[0], (int)$info[1]];
        if ($type === 'jpeg' && \in_array($this->getOrientation($file), [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }

        return ['width' => $width, 'height' => $height, 'type' => $type];
    }

    /**
     * Whether GD can read and write the image type
     */
    public function supports(string $type): bool
    {
        return $this->isAvailable()
            && \function_exists('imagecreatefrom' . $type)
            && \function_exists('image' . $type)
            && (imagetypes() & self::gdType($type)) !== 0;
    }

    /**
     * Whether fit() can downscale the image into a square of the size: GD supports its type, it is larger and it fits
     * into the memory. Only the header of the file is read (the EXIF orientation does not matter for a square), it is
     * cheap enough for each image of a listing.
     */
    public function canDownscale(string $file, int $size): bool
    {
        $info = @getimagesize($file);
        $type = \is_array($info) ? self::typeName($info[2]) : null;
        if ($type === null) {
            return false;
        }
        [$width, $height] = [(int)$info[0], (int)$info[1]];

        return max($width, $height) > $size
            && $this->supports($type)
            && $this->hasMemoryFor($width, $height)
            && !($type === 'webp' && $this->isAnimatedWebp($file));
    }

    /**
     * Whether the image of this size can be processed within the memory limit
     */
    public function hasMemoryFor(int $width, int $height): bool
    {
        $limit = self::bytes((string)ini_get('memory_limit'));

        return $limit <= 0 || $width * $height * self::BYTES_PER_PIXEL < $limit - memory_get_usage();
    }

    /**
     * Downscales the image to fit into the size (0 = no limit), the ratio is kept. Animated GIFs are not downscaled
     * (GD would keep only the first frame) unless $animated is false, animated WebP images never (GD cannot read them).
     *
     * @return bool false if the image is not larger, it cannot be processed or it is animated
     *
     * @throws InvalidImageException GD cannot read the image
     * @throws FileBrowserException The image cannot be saved
     */
    public function fit(string $source, string $target, int $maxWidth, int $maxHeight, bool $animated = true): bool
    {
        $info = $this->getInfo($source);
        if ($info === null || !$this->supports($info['type'])) {
            return false;
        }
        if ($info['type'] === 'webp' && $this->isAnimatedWebp($source)) {
            return false;
        }
        if ($animated && $info['type'] === 'gif' && $this->isAnimatedGif($source)) {
            return false;
        }

        $scale = min(
            $maxWidth > 0 ? $maxWidth / $info['width'] : 1,
            $maxHeight > 0 ? $maxHeight / $info['height'] : 1
        );
        if ($scale >= 1) {
            return false;
        }
        if (!$this->hasMemoryFor($info['width'], $info['height'])) {
            return false;
        }

        $width = max(1, (int)round($info['width'] * $scale));
        $height = max(1, (int)round($info['height'] * $scale));
        $image = $this->load($source, $info['type']);
        $this->save($this->copy($image, 0, 0, $info['width'], $info['height'], $width, $height), $target, $info['type']);

        return true;
    }

    /**
     * Resizes the image to exactly this size
     */
    public function resize(string $source, string $target, int $width, int $height): void
    {
        $info = $this->getEditableInfo($source);
        if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000) {
            throw new FileBrowserException('Invalid size of the image.');
        }
        if (!$this->hasMemoryFor(max($width, $info['width']), max($height, $info['height']))) {
            throw new FileBrowserException('The image is too large to be edited.');
        }

        $image = $this->load($source, $info['type']);
        $this->save($this->copy($image, 0, 0, $info['width'], $info['height'], $width, $height), $target, $info['type']);
    }

    /**
     * Crops the image (the coordinates are of the image as browsers show it)
     */
    public function crop(string $source, string $target, int $x, int $y, int $width, int $height): void
    {
        $info = $this->getEditableInfo($source);
        if ($x < 0 || $y < 0 || $width < 1 || $height < 1
            || $x + $width > $info['width'] || $y + $height > $info['height']) {
            throw new FileBrowserException('Invalid size of the image.');
        }

        $image = $this->load($source, $info['type']);
        $this->save($this->copy($image, $x, $y, $width, $height, $width, $height), $target, $info['type']);
    }

    /**
     * @return array{width: int, height: int, type: string}
     */
    private function getEditableInfo(string $file): array
    {
        $info = $this->getInfo($file);
        if ($info === null) {
            throw new FileBrowserException('The file is not a valid image.');
        }
        if (!$this->supports($info['type']) || ($info['type'] === 'webp' && $this->isAnimatedWebp($file))) {
            throw new FileBrowserException('Images of this type cannot be edited.');
        }
        if (!$this->hasMemoryFor($info['width'], $info['height'])) {
            throw new FileBrowserException('The image is too large to be edited.');
        }

        return $info;
    }

    private function load(string $file, string $type): \GdImage
    {
        $image = match ($type) {
            'jpeg' => @imagecreatefromjpeg($file),
            'png' => @imagecreatefrompng($file),
            'gif' => @imagecreatefromgif($file),
            'webp' => @imagecreatefromwebp($file),
            'avif' => @imagecreatefromavif($file),
            'bmp' => @imagecreatefrombmp($file),
            default => false,
        };
        if (!$image instanceof \GdImage) {
            throw new InvalidImageException('The file is not a valid image.');
        }

        return $type === 'jpeg' ? $this->applyOrientation($image, $this->getOrientation($file)) : $image;
    }

    /**
     * Copies the area of the image to a new image of the size, with the transparency
     */
    private function copy(\GdImage $image, int $x, int $y, int $width, int $height, int $newWidth, int $newHeight): \GdImage
    {
        $copy = imagecreatetruecolor(max(1, $newWidth), max(1, $newHeight));
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagefill($copy, 0, 0, (int)imagecolorallocatealpha($copy, 255, 255, 255, 127));
        imagecopyresampled($copy, $image, 0, 0, $x, $y, $newWidth, $newHeight, $width, $height);

        return $copy;
    }

    /**
     * Saves the image to a temporary file next to the target first, a failure does not damage the target
     */
    private function save(\GdImage $image, string $target, string $type): void
    {
        $temporary = \dirname($target) . '/.jodit-' . bin2hex(random_bytes(6)) . '.tmp';

        $saved = match ($type) {
            'jpeg' => imagejpeg($image, $temporary, $this->quality),
            'png' => imagepng($image, $temporary, 6),
            'gif' => imagegif($this->withGifTransparency($image), $temporary),
            'webp' => imagewebp($image, $temporary, $this->quality),
            'avif' => imageavif($image, $temporary, $this->quality),
            'bmp' => imagebmp($image, $temporary),
            default => false,
        };

        if (!$saved || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new FileBrowserException('The image cannot be saved.');
        }
    }

    /**
     * GIF has a single transparent color instead of the alpha channel
     */
    private function withGifTransparency(\GdImage $image): \GdImage
    {
        $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
        if ($transparent !== false) {
            imagecolortransparent($image, $transparent);
        }

        return $image;
    }

    private function getOrientation(string $file): int
    {
        if (!\function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($file);

        return \is_array($exif) && isset($exif['Orientation']) ? (int)$exif['Orientation'] : 1;
    }

    private function applyOrientation(\GdImage $image, int $orientation): \GdImage
    {
        $rotate = static function (\GdImage $image, int $angle): \GdImage {
            $rotated = imagerotate($image, $angle, 0);

            return $rotated instanceof \GdImage ? $rotated : $image;
        };

        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = $rotate($image, 180);
                break;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                $image = $rotate($image, -90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 6:
                $image = $rotate($image, -90);
                break;
            case 7:
                $image = $rotate($image, 90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 8:
                $image = $rotate($image, 90);
                break;
        }

        return $image;
    }

    private function isAnimatedGif(string $file): bool
    {
        $content = (string)@file_get_contents($file);

        // More than one frame: graphic control extensions followed by an image or another extension
        return preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $content) > 1;
    }

    private function isAnimatedWebp(string $file): bool
    {
        $header = (string)@file_get_contents($file, false, null, 0, 21);

        // The extended format (a VP8X chunk first) with the animation flag
        return \strlen($header) === 21 && substr($header, 12, 4) === 'VP8X' && (\ord($header[20]) & 0x02) !== 0;
    }

    private static function typeName(int $imageType): ?string
    {
        return match (true) {
            $imageType === IMAGETYPE_JPEG => 'jpeg',
            $imageType === IMAGETYPE_PNG => 'png',
            $imageType === IMAGETYPE_GIF => 'gif',
            $imageType === IMAGETYPE_WEBP => 'webp',
            $imageType === IMAGETYPE_BMP => 'bmp',
            \defined('IMAGETYPE_AVIF') && $imageType === \constant('IMAGETYPE_AVIF') => 'avif',
            default => null,
        };
    }

    private static function gdType(string $type): int
    {
        return match ($type) {
            'jpeg' => IMG_JPEG,
            'png' => IMG_PNG,
            'gif' => IMG_GIF,
            'webp' => IMG_WEBP,
            'bmp' => IMG_BMP,
            'avif' => \defined('IMG_AVIF') ? (int)\constant('IMG_AVIF') : 0,
            default => 0,
        };
    }

    /**
     * Bytes of a php.ini size (e.g. "128M"), -1 for no limit
     */
    public static function bytes(string $size): int
    {
        $size = trim($size);
        if ($size === '' || $size === '-1') {
            return -1;
        }
        $value = (int)$size;

        return match (strtolower(substr($size, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
