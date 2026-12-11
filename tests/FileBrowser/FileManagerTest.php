<?php

namespace TomAtom\JoditBundle\Tests\FileBrowser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use TomAtom\JoditBundle\FileBrowser\FileBrowserException;
use TomAtom\JoditBundle\FileBrowser\FileManager;
use TomAtom\JoditBundle\FileBrowser\ImageProcessor;

class FileManagerTest extends TestCase
{
    private string $directory;
    private string $root;
    private FileManager $manager;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tom-atom-jodit-bundle-test/unit-' . bin2hex(random_bytes(4));
        $this->root = $this->directory . '/root';
        $this->manager = new FileManager($this->root, '/files/', ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'txt'], 1024 * 1024, new ImageProcessor(80), 400, 300, 50);
        // The root is created on the first use
        $this->manager->listFiles('');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testDeniedExtensionsCannotBeAllowed(): void
    {
        $manager = new FileManager($this->root, '/files/', ['PHP', 'phtml', 'shtm', 'svg', 'html', 'mhtml', 'hta', 'vbs', '.JPG', 'pdf'], 0, new ImageProcessor());

        self::assertSame(['jpg', 'pdf'], $manager->getAllowedExtensions());
    }

    #[DataProvider('invalidPaths')]
    public function testPathsOutsideTheRootAreRejected(string $path): void
    {
        mkdir($this->root . '/a');

        $this->expectException(FileBrowserException::class);
        $this->manager->listFiles($path);
    }

    public static function invalidPaths(): iterable
    {
        yield 'parent' => ['..'];
        yield 'parent with slash' => ['../'];
        yield 'nested parent' => ['a/../..'];
        yield 'backslashes' => ['a\\..\\..'];
        yield 'null byte' => ["a\0"];
        yield 'hidden folder' => ['.git'];
        yield 'thumbnails' => ['_thumbs'];
        yield 'missing' => ['missing'];
        yield 'html' => ['<img src=x>'];
    }

    public function testPathsAreNormalized(): void
    {
        mkdir($this->root . '/a/b', 0777, true);

        self::assertSame('a/b', $this->manager->normalizePath('/a//./b/'));
        self::assertSame('a', $this->manager->normalizePath('a/b/../'));
        self::assertSame('a/b/', $this->manager->formatPath('a/b'));
        self::assertSame('', $this->manager->formatPath('/'));
        self::assertSame('/files/a/b/', $this->manager->getUrl('a/b/'));
        self::assertSame(['..'], $this->manager->listFolders('a/b'));
        self::assertSame(['b'], array_values(array_diff($this->manager->listFolders('a'), ['..'])));
    }

    public function testSymbolicLinksOutsideTheRootAreNotAccessible(): void
    {
        mkdir($this->directory . '/outside');
        file_put_contents($this->directory . '/outside/secret.txt', 'secret');
        symlink($this->directory . '/outside', $this->root . '/link');
        symlink($this->directory . '/outside/secret.txt', $this->root . '/secret.txt');

        self::assertSame([], $this->manager->listFolders(''));
        self::assertSame([], $this->manager->listFiles(''));

        $this->expectException(FileBrowserException::class);
        $this->manager->listFiles('link');
    }

    public function testRemovingAFolderDoesNotFollowSymbolicLinks(): void
    {
        mkdir($this->directory . '/outside');
        file_put_contents($this->directory . '/outside/keep.txt', 'keep');
        mkdir($this->root . '/folder');
        symlink($this->directory . '/outside', $this->root . '/folder/link');

        $this->manager->removeFolder('', 'folder');

        self::assertDirectoryDoesNotExist($this->root . '/folder');
        self::assertFileExists($this->directory . '/outside/keep.txt');
    }

    public function testUnsafeAndHiddenNamesAreNotListed(): void
    {
        foreach (['ok.pdf', 'a"b.pdf', "x'.pdf", 'a&b.pdf', 'c%20.pdf', '.htaccess', 'script.php', 'page.html', 'noextension'] as $name) {
            file_put_contents($this->root . '/' . $name, 'content');
        }
        mkdir($this->root . '/_thumbs');
        mkdir($this->root . '/.hidden');

        self::assertSame(['ok.pdf'], array_column($this->manager->listFiles(''), 'file'));
        self::assertSame([], $this->manager->listFolders(''));
    }

    public function testUploadedNamesAreMadeSafe(): void
    {
        self::assertSame('zlutoucky-kun.pdf', $this->upload('Žluťoučký kůň.PDF', '%PDF-1.4')['name']);
        self::assertSame('evil-php.txt', $this->upload('evil.php.txt', 'text')['name']);
        self::assertSame('zlutoucky-kun-1.pdf', $this->upload('zlutoucky kun.pdf', '%PDF-1.4')['name']);
        self::assertSame('file.txt', $this->upload('<>.txt', 'text')['name']);
    }

    public function testUploadsDoNotOverwriteFilesOrLinks(): void
    {
        file_put_contents($this->root . '/logo.png', 'existing');
        symlink($this->root . '/missing.png', $this->root . '/logo-1.png');

        self::assertSame('logo-2.png', $this->upload('logo.png', self::png(10, 10))['name']);
        self::assertSame('existing', file_get_contents($this->root . '/logo.png'));
        self::assertSame([10, 10], \array_slice((array)getimagesize($this->root . '/logo-2.png'), 0, 2));
        self::assertFileDoesNotExist($this->root . '/missing.png');
    }

    #[DataProvider('rejectedUploads')]
    public function testUploadsAreChecked(string $name, string $content, string $message): void
    {
        try {
            $this->upload($name, $content);
            self::fail('The upload must fail');
        } catch (FileBrowserException $e) {
            self::assertStringContainsString($message, $e->getFullMessage());
        }
        self::assertSame([], $this->manager->listFiles(''));
    }

    public static function rejectedUploads(): iterable
    {
        yield 'php' => ['shell.php', '<?php echo 1;', 'not allowed'];
        yield 'svg' => ['image.svg', '<svg></svg>', 'not allowed'];
        yield 'no extension' => ['README', 'text', 'has no extension'];
        yield 'html in a text file' => ['page.txt', '<html><script>alert(1)</script></html>', 'contains HTML'];
        yield 'javascript url' => ['link.txt', 'x <a href="javascript:alert(1)">', 'contains HTML'];
        yield 'not an image' => ['photo.jpg', 'this is not an image', 'not a valid image'];
        yield 'too large' => ['big.txt', str_repeat('a', 1024 * 1024 + 1), 'too large'];
    }

    public function testTheTypeOfAnImageIsDetected(): void
    {
        $uploaded = $this->upload('photo.jpg', self::png(10, 10));

        self::assertSame(['name' => 'photo.png', 'isImage' => true], $uploaded);
    }

    public function testLargeImagesAreDownscaledAndGetThumbnails(): void
    {
        $this->upload('large.png', self::png(800, 200));

        self::assertSame([400, 100], \array_slice(getimagesize($this->root . '/large.png'), 0, 2));
        self::assertSame([50, 13], \array_slice(getimagesize($this->root . '/_thumbs/large.png'), 0, 2));
        $files = $this->manager->listFiles('');
        self::assertSame('_thumbs/large.png', $files[0]['thumb']);
        self::assertTrue($files[0]['isImage']);
    }

    public function testSmallImagesHaveNoThumbnails(): void
    {
        $this->upload('icon.png', self::png(40, 50));

        self::assertArrayNotHasKey('thumb', $this->manager->listFiles('')[0]);
        self::assertDirectoryDoesNotExist($this->root . '/_thumbs');
    }

    public function testImagesWhichCannotBeReadAreNotReadAgainUntilTheyChange(): void
    {
        // Copied to the folder, not uploaded: a valid header (800 × 200 px) with damaged data
        file_put_contents($this->root . '/broken.png', substr(self::png(800, 200), 0, 33) . str_repeat("\0", 100));

        self::assertArrayNotHasKey('thumb', $this->manager->listFiles('')[0]);
        self::assertSame(0, filesize($this->root . '/_thumbs/broken.png'));
        self::assertArrayNotHasKey('thumb', $this->manager->listFiles('')[0]);

        file_put_contents($this->root . '/broken.png', self::png(800, 200));
        touch($this->root . '/broken.png', time() + 10);
        clearstatcache();

        self::assertSame('_thumbs/broken.png', $this->manager->listFiles('')[0]['thumb'] ?? null);
        self::assertSame([50, 13], \array_slice(getimagesize($this->root . '/_thumbs/broken.png'), 0, 2));
    }

    public function testTheMetadataOfPhotosIsRemoved(): void
    {
        if (!(new ImageProcessor())->supports('jpeg')) {
            self::markTestSkipped('GD cannot read and write JPEG images.');
        }

        // 300 × 200 px with an EXIF orientation: shown 200 × 300 px, not downscaled
        $this->upload('photo.jpg', ImageProcessorTest::jpeg(300, 200, 6));
        $content = (string)file_get_contents($this->root . '/photo.jpg');
        self::assertStringNotContainsString("Exif\0\0", $content);
        self::assertSame([200, 300], \array_slice((array)getimagesize($this->root . '/photo.jpg'), 0, 2));

        // Without metadata, it is kept as it is
        $plain = (string)file_get_contents($this->root . '/photo.jpg');
        $this->upload('plain.jpg', $plain);
        self::assertSame($plain, file_get_contents($this->root . '/plain.jpg'));
    }

    public function testAnImageWhichCannotBeReadLeavesNothingInTheFolder(): void
    {
        try {
            // A valid header (800 × 200 px, it would be downscaled) with damaged data
            $this->upload('broken.png', substr(self::png(800, 200), 0, 33) . str_repeat("\0", 100));
            self::fail('The broken image was uploaded.');
        } catch (FileBrowserException $e) {
            self::assertSame('The file "broken.png" is not a valid image.', $e->getFullMessage());
        }

        self::assertSame([], array_values(array_diff((array)scandir($this->root), ['.', '..'])));
    }

    public function testAnimatedWebpImagesAreUploadedAsTheyAre(): void
    {
        // GD cannot read animated WebP images, this one (800 × 200 px) would be downscaled otherwise
        $manager = new FileManager($this->root, '/files/', ['webp'], 0, new ImageProcessor(), 400, 300, 50);
        $content = (string)file_get_contents(__DIR__ . '/../Fixtures/animated.webp');
        $file = tempnam(sys_get_temp_dir(), 'jodit');
        file_put_contents($file, $content);

        self::assertSame(['name' => 'animated.webp', 'isImage' => true], $manager->upload('', new UploadedFile($file, 'animated.webp', null, null, true)));
        self::assertSame($content, file_get_contents($this->root . '/animated.webp'));
        self::assertArrayNotHasKey('thumb', $manager->listFiles('')[0]);
    }

    public function testRenameKeepsTheExtension(): void
    {
        $this->upload('report.pdf', '%PDF-1.4');

        self::assertSame('annual-report.pdf', $this->manager->renameFile('', 'report.pdf', 'Annual report'));
        self::assertSame('summary-2026.pdf', $this->manager->renameFile('', 'annual-report.pdf', 'Summary 2026.pdf'));
        self::assertFileExists($this->root . '/summary-2026.pdf');

        $this->expectException(FileBrowserException::class);
        $this->manager->renameFile('', 'summary-2026.pdf', 'summary.txt');
    }

    public function testFoldersAreCreatedMovedAndRemoved(): void
    {
        self::assertSame('nova-slozka', $this->manager->createFolder('', 'Nová složka'));
        self::assertSame('sub', $this->manager->createFolder('nova-slozka', 'sub'));
        $this->upload('doc.pdf', '%PDF-1.4');

        $this->manager->moveFile('doc.pdf', 'nova-slozka/sub/');
        self::assertFileExists($this->root . '/nova-slozka/sub/doc.pdf');
        self::assertSame(['path' => 'nova-slozka/sub/', 'name' => 'doc.pdf'], $this->manager->findByUrl('https://example.com/files/nova-slozka/sub/doc.pdf?x=1'));

        try {
            $this->manager->moveFolder('nova-slozka/', 'nova-slozka/sub/');
            self::fail('A folder cannot be moved into itself');
        } catch (FileBrowserException) {
        }

        $this->manager->moveFolder('nova-slozka/sub/', '');
        self::assertFileExists($this->root . '/sub/doc.pdf');

        $this->manager->removeFolder('', 'sub');
        self::assertDirectoryDoesNotExist($this->root . '/sub');
    }

    public function testImagesAreCroppedAndResized(): void
    {
        $this->upload('image.png', self::png(200, 100));

        self::assertSame('image.png', $this->manager->cropImage('', 'image.png', 'image.png', 10, 10, 50, 40));
        self::assertSame([50, 40], \array_slice(getimagesize($this->root . '/image.png'), 0, 2));

        self::assertSame('smaller.png', $this->manager->resizeImage('', 'image.png', 'Smaller', 25, 20));
        self::assertSame([25, 20], \array_slice(getimagesize($this->root . '/smaller.png'), 0, 2));
        self::assertSame([50, 40], \array_slice(getimagesize($this->root . '/image.png'), 0, 2));

        $this->expectException(FileBrowserException::class);
        $this->manager->cropImage('', 'image.png', null, 40, 0, 50, 40);
    }

    public function testHumanSize(): void
    {
        self::assertSame('512 B', FileManager::humanSize(512));
        self::assertSame('1.5 KB', FileManager::humanSize(1536));
        self::assertSame('2 MB', FileManager::humanSize(2 * 1024 * 1024));
    }

    /**
     * @return array{name: string, isImage: bool}
     */
    private function upload(string $name, string $content): array
    {
        $file = tempnam(sys_get_temp_dir(), 'jodit');
        file_put_contents($file, $content);

        return $this->manager->upload('', new UploadedFile($file, $name, null, null, true));
    }

    public static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 50, 50));
        ob_start();
        imagepng($image);

        return (string)ob_get_clean();
    }
}
