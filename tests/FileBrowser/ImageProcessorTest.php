<?php

namespace TomAtom\JoditBundle\Tests\FileBrowser;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use TomAtom\JoditBundle\FileBrowser\ImageProcessor;

class ImageProcessorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/images-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheOrientationOfPhotosIsApplied(): void
    {
        $processor = self::jpegProcessor();
        // 400 × 200 px in the file, red at the top and blue at the bottom; shown turned clockwise (200 × 400 px), it
        // is blue on the left and red on the right
        $photo = $this->directory . '/photo.jpg';
        file_put_contents($photo, self::jpeg(400, 200, 6));
        self::assertSame(['width' => 200, 'height' => 400, 'type' => 'jpeg', 'orientation' => 6], $processor->getInfo($photo));

        // Downscaled first, then turned
        self::assertTrue($processor->fit($photo, $this->directory . '/small.jpg', 100, 100));
        self::assertSame([50, 100], \array_slice((array)getimagesize($this->directory . '/small.jpg'), 0, 2));
        self::assertSame(['blue', 'red'], self::colors($this->directory . '/small.jpg', [[10, 50], [40, 50]]));

        // Turned first, the coordinates are of the image as it is shown
        $processor->crop($photo, $this->directory . '/left.jpg', 0, 0, 100, 400);
        self::assertSame([100, 400], \array_slice((array)getimagesize($this->directory . '/left.jpg'), 0, 2));
        self::assertSame(['blue', 'blue'], self::colors($this->directory . '/left.jpg', [[50, 20], [50, 380]]));
    }

    public function testTheMemoryForImagesIsEstimated(): void
    {
        $processor = new ImageProcessor();
        // A photo of a phone (12 Mpx) shown turned, downscaled to 900 × 1200 px
        $photo = ['width' => 3024, 'height' => 4032, 'type' => 'jpeg', 'orientation' => 6];

        $limit = (string)ini_get('memory_limit');
        ini_set('memory_limit', (string)(memory_get_usage() + 80 * 1024 * 1024));
        try {
            // Downscaled, then turned: about 65 MB
            self::assertTrue($processor->hasMemoryFor($photo, 900, 1200, false));
            // Turned in its size first (crop, resize): about 120 MB
            self::assertFalse($processor->hasMemoryFor($photo, 900, 1200));
            self::assertTrue($processor->hasMemoryFor(['orientation' => 1] + $photo, 900, 1200));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function testDownscalingNeedsLessMemoryThanEstimated(): void
    {
        if (!\function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('The peak memory cannot be reset before PHP 8.2.');
        }
        $processor = self::jpegProcessor();
        $photo = $this->directory . '/photo.jpg';
        file_put_contents($photo, self::jpeg(2000, 1500, 6));
        // Shown 1500 × 2000 px, downscaled to 300 × 400 px: (3 Mpx + 0.12 Mpx) × 5 B
        $estimate = (2000 * 1500 + 300 * 400) * 5;

        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertTrue($processor->fit($photo, $this->directory . '/small.jpg', 400, 400));
        self::assertLessThan($estimate, memory_get_peak_usage() - $before);
    }

    private static function jpegProcessor(): ImageProcessor
    {
        $processor = new ImageProcessor(90);
        if (!$processor->supports('jpeg')) {
            self::markTestSkipped('GD cannot read and write JPEG images.');
        }

        return $processor;
    }

    /**
     * JPEG red at the top and blue at the bottom, with the EXIF orientation (and nothing else in the EXIF)
     */
    public static function jpeg(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, (int)($height / 2) - 1, (int)imagecolorallocate($image, 220, 30, 30));
        imagefilledrectangle($image, 0, (int)($height / 2), $width - 1, $height - 1, (int)imagecolorallocate($image, 30, 30, 220));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string)ob_get_clean();

        // APP1: "Exif", a little-endian TIFF header and IFD0 with the Orientation (0x0112) as a SHORT
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);

        return "\xFF\xD8\xFF\xE1" . pack('n', \strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    /**
     * @param list<array{0: int, 1: int}> $points
     *
     * @return list<string> "red", "blue" or "other" of each point
     */
    private static function colors(string $file, array $points): array
    {
        $image = imagecreatefromjpeg($file);

        return array_map(static function (array $point) use ($image): string {
            $rgb = imagecolorat($image, $point[0], $point[1]);
            [$red, $blue] = [($rgb >> 16) & 0xFF, $rgb & 0xFF];

            return match (true) {
                $red > 150 && $blue < 100 => 'red',
                $blue > 150 && $red < 100 => 'blue',
                default => 'other',
            };
        }, $points);
    }
}
