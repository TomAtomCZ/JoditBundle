<?php

namespace TomAtom\JoditBundle\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\User\InMemoryUser;
use TomAtom\JoditBundle\Tests\FileBrowser\FileManagerTest;
use TomAtom\JoditBundle\Tests\Fixtures\TestKernel;

class ConnectorControllerTest extends WebTestCase
{
    private const URL = '/admin/jodit/connector?locale=cs';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        (new Filesystem())->remove(TestKernel::getFilesDirectory());
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(TestKernel::getFilesDirectory());
    }

    public function testAnonymousUsersAreDenied(): void
    {
        $this->client->request('POST', self::URL, ['action' => 'files']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->json()['success']);
    }

    public function testUsersWithoutTheRoleAreDenied(): void
    {
        $this->client->loginUser(new InMemoryUser('user', 'user', ['ROLE_USER']));
        $this->client->request('POST', self::URL, ['action' => 'files']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheCsrfTokenIsRequired(): void
    {
        $this->client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
        $this->client->request('POST', self::URL, ['action' => 'files'], [], ['HTTP_X_CSRF_TOKEN' => 'invalid']);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['success']);
        self::assertSame(['Neplatný CSRF token, načtěte stránku znovu a zkuste to ještě jednou.'], $this->json()['data']['messages']);
    }

    public function testOnlyPostIsAllowed(): void
    {
        $this->client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(405);
    }

    public function testTheFileBrowser(): void
    {
        $token = $this->login();

        $permissions = $this->action($token, ['action' => 'permissions']);
        self::assertTrue($permissions['data']['permissions']['allowFileUpload']);
        self::assertFalse($permissions['data']['permissions']['allowFileUploadRemote']);

        $created = $this->action($token, ['action' => 'folderCreate', 'path' => '', 'name' => 'Fotky 2026']);
        self::assertTrue($created['success']);
        self::assertSame(['Složka „fotky-2026“ byla vytvořena.'], $created['data']['messages']);

        $folders = $this->action($token, ['action' => 'folders', 'path' => '', 'source' => 'default']);
        self::assertSame([[
            'name' => 'default',
            'title' => 'default',
            'baseurl' => '/uploads/jodit/',
            'path' => '',
            'files' => [],
            'folders' => ['fotky-2026'],
        ]], $folders['data']['sources']);

        $uploaded = $this->action($token, ['action' => 'fileUpload', 'path' => 'fotky-2026/', 'source' => 'default'], [
            $this->file('Velká fotka.PNG', FileManagerTest::png(800, 600)),
            $this->file('dokument.pdf', '%PDF-1.4'),
            $this->file('shell.php', '<?php echo 1;'),
        ]);
        self::assertTrue($uploaded['success']);
        self::assertSame(['velka-fotka.png', 'dokument.pdf'], $uploaded['data']['files']);
        self::assertSame([true, false], $uploaded['data']['isImages']);
        self::assertSame('/uploads/jodit/fotky-2026/', $uploaded['data']['baseurl']);
        self::assertStringContainsString('Soubory typu „php“ nejsou povolené', $uploaded['data']['messages'][0]);
        self::assertSame([400, 300], \array_slice(getimagesize(TestKernel::getFilesDirectory() . '/fotky-2026/velka-fotka.png'), 0, 2));

        $files = $this->action($token, ['action' => 'files', 'path' => 'fotky-2026/', 'source' => 'default', 'mods' => ['onlyImages' => 'true']]);
        $source = $files['data']['sources'][0];
        self::assertSame('fotky-2026/', $source['path']);
        self::assertCount(1, $source['files']);
        self::assertSame('velka-fotka.png', $source['files'][0]['file']);
        self::assertSame('_thumbs/velka-fotka.png', $source['files'][0]['thumb']);
        self::assertTrue($source['files'][0]['isImage']);

        $outside = $this->action($token, ['action' => 'files', 'path' => '../../', 'source' => 'default']);
        self::assertFalse($outside['success']);

        $local = $this->action($token, ['action' => 'getLocalFileByUrl', 'url' => '/uploads/jodit/fotky-2026/velka-fotka.png']);
        self::assertEquals(['path' => 'fotky-2026/', 'name' => 'velka-fotka.png', 'source' => 'default', 'messages' => [], 'code' => 220], $local['data']);

        $cropped = $this->action($token, ['action' => 'imageCrop', 'path' => 'fotky-2026/', 'name' => 'velka-fotka.png', 'newname' => 'vyrez', 'box' => ['x' => '10', 'y' => '20.4', 'w' => '100', 'h' => '50']]);
        self::assertTrue($cropped['success']);
        self::assertSame([100, 50], \array_slice(getimagesize(TestKernel::getFilesDirectory() . '/fotky-2026/vyrez.png'), 0, 2));

        $renamed = $this->action($token, ['action' => 'fileRename', 'path' => 'fotky-2026/', 'name' => 'dokument.pdf', 'newname' => 'Smlouva']);
        self::assertSame(['Soubor byl přejmenován na „smlouva.pdf“.'], $renamed['data']['messages']);

        self::assertTrue($this->action($token, ['action' => 'fileMove', 'from' => 'fotky-2026/smlouva.pdf', 'path' => ''])['success']);
        self::assertFileExists(TestKernel::getFilesDirectory() . '/smlouva.pdf');

        self::assertTrue($this->action($token, ['action' => 'fileRemove', 'path' => '', 'name' => 'smlouva.pdf'])['success']);
        self::assertTrue($this->action($token, ['action' => 'folderRemove', 'path' => '', 'name' => 'fotky-2026'])['success']);
        self::assertSame(['.', '..'], scandir(TestKernel::getFilesDirectory()));

        $unknown = $this->action($token, ['action' => 'fileUploadRemote', 'url' => 'https://example.com/x.jpg']);
        self::assertFalse($unknown['success']);
    }

    public function testListingMissingFolderAnswersCode404(): void
    {
        $token = $this->login();

        // The browser remembers the last folder, the script opens the root folder on code 404
        foreach (['files', 'folders'] as $action) {
            foreach (['smazana-slozka', '../..', '_thumbs'] as $path) {
                $response = $this->action($token, ['action' => $action, 'source' => 'default', 'path' => $path]);
                self::assertFalse($response['success']);
                self::assertSame(404, $response['data']['code'], $action . ' ' . $path);
            }
        }

        // Other errors, also of a missing folder of other actions
        $create = $this->action($token, ['action' => 'folderCreate', 'source' => 'default', 'path' => 'smazana-slozka', 'name' => 'nova']);
        self::assertFalse($create['success']);
        self::assertSame(400, $create['data']['code']);
    }

    public function testInvalidRequestsAreAnsweredWithMessages(): void
    {
        $token = $this->login();

        foreach ([
            ['action' => ['files']],
            ['action' => 'files', 'path' => ['a']],
            ['action' => 'files', 'mods' => 'onlyImages'],
            ['action' => 'imageResize', 'path' => '', 'name' => 'x.png', 'box' => '100'],
        ] as $parameters) {
            $response = $this->action($token, $parameters);
            self::assertFalse($response['success']);
            self::assertSame(['Neplatný požadavek.'], $response['data']['messages'], json_encode($parameters));
        }

        $this->client->request('POST', '/admin/jodit/connector?locale[]=cs', ['action' => 'permissions'], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['success']);

        // A single file, not in a list
        $this->client->request('POST', self::URL, ['action' => 'fileUpload', 'path' => ''], ['files' => $this->file('a.txt', 'text')], ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertSame(['a.txt'], $this->json()['data']['files']);
    }

    public function testAFolderWhichCannotBeCreatedIsReported(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can write to any folder.');
        }
        $token = $this->login();
        $this->action($token, ['action' => 'folderCreate', 'path' => '', 'name' => 'locked']);
        chmod(TestKernel::getFilesDirectory() . '/locked', 0555);

        try {
            $response = $this->action($token, ['action' => 'folderCreate', 'path' => 'locked', 'name' => 'new']);
            self::assertFalse($response['success']);
            self::assertSame(['Složku „new“ nelze vytvořit.'], $response['data']['messages']);
        } finally {
            chmod(TestKernel::getFilesDirectory() . '/locked', 0775);
        }
    }

    /**
     * Logs the administrator in and returns the CSRF token of the editor
     */
    private function login(): string
    {
        $this->client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/form');
        $settings = json_decode((string)$crawler->filter('textarea[name="test[body]"]')->attr('data-jodit'), true, 512, JSON_THROW_ON_ERROR);

        return $settings['fileBrowser']['csrfToken'];
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function action(string $token, array $parameters, array $files = []): array
    {
        $this->client->request('POST', self::URL, $parameters, $files === [] ? [] : ['files' => $files], ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    private function json(): array
    {
        return json_decode((string)$this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function file(string $name, string $content): UploadedFile
    {
        $file = tempnam(sys_get_temp_dir(), 'jodit');
        file_put_contents($file, $content);

        return new UploadedFile($file, $name, null, null, true);
    }
}
