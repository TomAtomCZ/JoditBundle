<?php

namespace TomAtom\JoditBundle\FileBrowser;

/**
 * Downscaling, thumbnails, resizing and cropping of images with GD. The EXIF orientation of photos is applied,
 * as browsers show them (GD does not keep the EXIF data).
 */
class ImageProcessor
{
    /**
     * Memory needed by GD per pixel of an image: 4 bytes of a true color pixel, with a margin
     */
    private const BYTES_PER_PIXEL = 5;

    public function __construct(private readonly int $quality = 80)
    {
    }

    public function isAvailable(): bool
    {
        return \extension_loaded('gd');
    }

    /**
     * Size of the image as browsers show it (with the EXIF orientation), its type (jpeg, png, gif, webp, bmp, avif)
     * and the EXIF orientation (1 = none), null if the file is not an image of these types
     *
     * @return array{width: int, height: int, type: string, orientation: int}|null
     */
    public function getInfo(string $file): ?array
    {
        $info = @getimagesize($file);
        $type = \is_array($info) ? self::typeName($info[2]) : null;
        if ($type === null || empty($info[0]) || empty($info[1])) {
            return null;
        }

        [$width, $height] = [(int)$info[0], (int)$info[1]];
        $orientation = $type === 'jpeg' ? $this->getOrientation($file) : 1;
        if (self::isSideways($orientation)) {
            [$width, $height] = [$height, $width];
        }

        return ['width' => $width, 'height' => $height, 'type' => $type, 'orientation' => $orientation];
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
     * into the memory. Small images are found by the header of the file only (the EXIF orientation does not matter
     * for a square), it is cheap enough for each image of a listing.
     */
    public function canDownscale(string $file, int $size): bool
    {
        $header = @getimagesize($file);
        $type = \is_array($header) ? self::typeName($header[2]) : null;
        if ($type === null || max((int)$header[0], (int)$header[1]) <= $size || !$this->supports($type)
            || ($type === 'webp' && $this->isAnimatedWebp($file))) {
            return false;
        }

        $info = $this->getInfo($file);
        $newSize = $info === null ? null : $this->getFitSize($info, $size, $size);

        return $newSize !== null && $this->hasMemoryFor($info, $newSize[0], $newSize[1], false);
    }

    /**
     * Size of the image downscaled to fit into the size (0 = no limit), the ratio is kept
     *
     * @param array{width: int, height: int, type: string, orientation: int} $info
     *
     * @return array{0: int, 1: int}|null null if the image is not larger
     */
    public function getFitSize(array $info, int $maxWidth, int $maxHeight): ?array
    {
        $scale = min(
            $maxWidth > 0 ? $maxWidth / $info['width'] : 1,
            $maxHeight > 0 ? $maxHeight / $info['height'] : 1
        );

        return $scale < 1
            ? [max(1, (int)round($info['width'] * $scale)), max(1, (int)round($info['height'] * $scale))]
            : null;
    }

    /**
     * Whether the image can be processed into a new image of the size within the memory limit: GD keeps both in the
     * memory, a rotation by the EXIF orientation copies the image (unless it is applied to the new image)
     *
     * @param array{width: int, height: int, type: string, orientation: int} $info
     */
    public function hasMemoryFor(array $info, int $newWidth = 0, int $newHeight = 0, bool $orientImage = true): bool
    {
        $pixels = $info['width'] * $info['height'];
        $rotated = $orientImage && self::isRotated($info['orientation']);
        $needed = ($pixels + max($rotated ? $pixels : 0, $newWidth * $newHeight)) * self::BYTES_PER_PIXEL;
        $limit = self::bytes((string)ini_get('memory_limit'));

        return $limit <= 0 || $needed < $limit - memory_get_usage();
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

        $size = $this->getFitSize($info, $maxWidth, $maxHeight);
        if ($size === null || !$this->hasMemoryFor($info, $size[0], $size[1], false)) {
            return false;
        }

        // Downscaled as it is in the file, the EXIF orientation is applied to the small image (the large one is not
        // copied)
        [$width, $height] = self::isSideways($info['orientation']) ? [$size[1], $size[0]] : $size;
        $image = $this->load($source, $info, false);
        $downscaled = $this->copy($image, 0, 0, imagesx($image), imagesy($image), $width, $height);
        unset($image);
        $this->save($this->applyOrientation($downscaled, $info['orientation']), $target, $info['type']);

        return true;
    }

    /**
     * Saves the JPEG again without its metadata (EXIF, XMP and IPTC: the location where a photo was taken, the
     * camera…), the EXIF orientation is applied to it
     *
     * @return bool false if it is not a JPEG with metadata or it cannot be processed
     *
     * @throws InvalidImageException GD cannot read the image
     * @throws FileBrowserException The image cannot be saved
     */
    public function removeMetadata(string $source, string $target): bool
    {
        $info = $this->getInfo($source);
        if ($info === null || $info['type'] !== 'jpeg' || !$this->supports('jpeg') || !$this->hasMetadata($source)
            || !$this->hasMemoryFor($info)) {
            return false;
        }

        $this->save($this->load($source, $info), $target, 'jpeg');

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
        if (!$this->hasMemoryFor($info, $width, $height)) {
            throw new FileBrowserException('The image is too large to be edited.');
        }

        $image = $this->load($source, $info);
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
        if (!$this->hasMemoryFor($info, $width, $height)) {
            throw new FileBrowserException('The image is too large to be edited.');
        }

        $image = $this->load($source, $info);
        $this->save($this->copy($image, $x, $y, $width, $height, $width, $height), $target, $info['type']);
    }

    /**
     * @return array{width: int, height: int, type: string, orientation: int}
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
        if (!$this->hasMemoryFor($info)) {
            throw new FileBrowserException('The image is too large to be edited.');
        }

        return $info;
    }

    /**
     * @param array{width: int, height: int, type: string, orientation: int} $info
     * @param bool $orient Whether the EXIF orientation is applied
     */
    private function load(string $file, array $info, bool $orient = true): \GdImage
    {
        $image = match ($info['type']) {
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

        return $orient ? $this->applyOrientation($image, $info['orientation']) : $image;
    }

    /**
     * Copies the area of the image to a new image of the size, with the transparency
     */
    private function copy(\GdImage $image, int $x, int $y, int $width, int $height, int $newWidth, int $newHeight): \GdImage
    {
        $copy = imagecreatetruecolor(max(1, $newWidth), max(1, $newHeight));
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        // Not imagefill(): its flood fill allocates 4 bytes per pixel more
        imagefilledrectangle($copy, 0, 0, max(1, $newWidth) - 1, max(1, $newHeight) - 1, (int)imagecolorallocatealpha($copy, 255, 255, 255, 127));
        imagecopyresampled($copy, $image, 0, 0, $x, $y, $newWidth, $newHeight, $width, $height);

        return $copy;
    }

    /**
     * Saves the image to a temporary file next to the target first, a failure does not damage the target
     */
    private function save(\GdImage $image, string $target, string $type): void
    {
        $temporary = \dirname($target) . '/.jodit-' . bin2hex(random_bytes(6)) . '.tmp';

        // Without warnings (they are errors in the debug mode): a failure is reported to the user
        $saved = match ($type) {
            'jpeg' => @imagejpeg($image, $temporary, $this->quality),
            'png' => @imagepng($image, $temporary, 6),
            'gif' => @imagegif($this->withGifTransparency($image), $temporary),
            'webp' => @imagewebp($image, $temporary, $this->quality),
            'avif' => @imageavif($image, $temporary, $this->quality),
            'bmp' => @imagebmp($image, $temporary),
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

    /**
     * The orientation turns the image by 90 degrees: its width is the height of the file
     */
    private static function isSideways(int $orientation): bool
    {
        return \in_array($orientation, [5, 6, 7, 8], true);
    }

    /**
     * The orientation is applied by a rotation, which copies the image (the others flip it)
     */
    private static function isRotated(int $orientation): bool
    {
        return \in_array($orientation, [3, 5, 6, 7, 8], true);
    }

    /**
     * Whether the JPEG has EXIF or XMP (APP1 segments) or IPTC (APP13) before the image data
     */
    private function hasMetadata(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                return false;
            }
            while (\strlen($segment = (string)fread($handle, 4)) === 4 && $segment[0] === "\xFF") {
                $marker = \ord($segment[1]);
                if ($marker === 0xE1 || $marker === 0xED) {
                    return true;
                }
                // The start of the image data or the end
                if ($marker === 0xDA || $marker === 0xD9) {
                    return false;
                }
                $length = (int)unpack('n', $segment, 2)[1];
                if ($length < 2 || fseek($handle, $length - 2, SEEK_CUR) !== 0) {
                    return false;
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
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
