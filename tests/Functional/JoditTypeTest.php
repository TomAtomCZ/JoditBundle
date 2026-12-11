<?php

namespace TomAtom\JoditBundle\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use TomAtom\JoditBundle\Form\Type\JoditType;

class JoditTypeTest extends WebTestCase
{
    public function testFieldsHaveTheSettingsOfTheEditor(): void
    {
        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', 'admin', ['ROLE_ADMIN']));
        $crawler = $client->request('GET', '/form');
        self::assertResponseIsSuccessful();

        $body = $this->settings($crawler->filter('textarea[name="test[body]"]')->attr('data-jodit'));
        self::assertSame('<p>Text</p>', $crawler->filter('textarea[name="test[body]"]')->text());
        self::assertSame([], $body['options']);
        self::assertSame('en', $body['locale']);
        self::assertSame('/admin/jodit/connector?locale=en', $body['fileBrowser']['url']);
        self::assertNotEmpty($body['fileBrowser']['csrfToken']);

        $perex = $this->settings($crawler->filter('textarea[name="test[perex]"]')->attr('data-jodit'));
        self::assertSame(['buttons' => ['bold', 'italic', 'browseServer'], 'minHeight' => 50], $perex['options']);

        $plain = $this->settings($crawler->filter('textarea[name="test[plain]"]')->attr('data-jodit'));
        self::assertNull($plain['fileBrowser']);

        // The assets once, not in the prototype of the collection (its scripts would not run)
        $html = (string)$client->getResponse()->getContent();
        self::assertSame(1, substr_count($html, '<script src="/bundles/tomatomjodit/js/jodit-field.js" defer></script>'));
        self::assertSame(1, substr_count($html, '<script src="/bundles/tomatomjodit/jodit/jodit.min.js" defer></script>'));
        self::assertSame(1, substr_count($html, 'href="/bundles/tomatomjodit/jodit/jodit.min.css"'));
        self::assertStringContainsString('data-prototype="', $html);
        self::assertStringNotContainsString('&lt;script', $html);
    }

    public function testAnEmptyCollectionGetsTheAssetsBeforeTheEndOfTheBody(): void
    {
        $client = static::createClient();
        $client->request('GET', '/collection');
        self::assertResponseIsSuccessful();

        $html = (string)$client->getResponse()->getContent();
        self::assertStringContainsString('data-prototype="', $html);
        self::assertStringNotContainsString('&lt;script', $html);
        self::assertSame(1, substr_count($html, '<script src="/bundles/tomatomjodit/js/jodit-field.js" defer></script>'));
        self::assertSame(1, substr_count($html, 'href="/bundles/tomatomjodit/jodit/jodit.min.css"'));
        self::assertMatchesRegularExpression('#</form>\s*<link rel="stylesheet" href="/bundles/tomatomjodit/jodit/jodit.min.css">.*</script></body>#s', $html);
    }

    public function testAnonymousUsersDoNotGetTheFileBrowser(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/form');

        self::assertNull($this->settings($crawler->filter('textarea[name="test[body]"]')->attr('data-jodit'))['fileBrowser']);
    }

    public function testUnknownConfigIsRejected(): void
    {
        self::bootKernel();
        $this->expectExceptionMessage('The Jodit config "missing" does not exist');

        static::getContainer()->get('form.factory')->create(JoditType::class, null, ['config' => 'missing']);
    }

    private function settings(?string $json): array
    {
        return json_decode((string)$json, true, 512, JSON_THROW_ON_ERROR);
    }
}

