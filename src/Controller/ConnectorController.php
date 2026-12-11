<?php

namespace TomAtom\JoditBundle\Controller;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use TomAtom\JoditBundle\FileBrowser\FileBrowserException;
use TomAtom\JoditBundle\FileBrowser\FileManager;
use TomAtom\JoditBundle\FileBrowser\FolderNotFoundException;
use TomAtom\JoditBundle\FileBrowser\ImageProcessor;

/**
 * Server side of the Jodit file browser and uploader (the protocol of the official PHP connector,
 * https://github.com/xdan/jodit-connectors): one URL, POST requests with the "action" parameter, JSON responses.
 *
 * The user must have the configured role and every request must have the CSRF token of the field (X-CSRF-Token
 * header). Errors are responses with "success": false and HTTP 200, so Jodit shows their message.
 */
class ConnectorController
{
    public const CSRF_TOKEN_ID = 'tom_atom_jodit';
    public const SOURCE_NAME = 'default';
    public const TRANSLATION_DOMAIN = 'TomAtomJoditBundle';

    /**
     * Actions which need a permission (the keys of the "permissions" configuration)
     */
    private const ACTION_PERMISSIONS = [
        'fileUpload' => 'upload',
        'fileRemove' => 'remove',
        'folderRemove' => 'remove',
        'fileRename' => 'rename',
        'folderRename' => 'rename',
        'fileMove' => 'move',
        'folderMove' => 'move',
        'folderCreate' => 'create_folder',
        'imageResize' => 'edit_images',
        'imageCrop' => 'edit_images',
    ];

    /**
     * @param array<string, bool> $permissions upload, remove, rename, move, create_folder, edit_images
     */
    public function __construct(
        private readonly FileManager                    $fileManager,
        private readonly ?AuthorizationCheckerInterface $authorizationChecker,
        private readonly ?CsrfTokenManagerInterface     $csrfTokenManager,
        private readonly ?TranslatorInterface           $translator,
        private readonly bool                           $enabled,
        private readonly string                         $role,
        private readonly array                          $permissions,
    )
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $locale = $this->getLocale($request);
        if (!$this->enabled) {
            return $this->error('The file browser is disabled.', [], $locale, Response::HTTP_NOT_FOUND);
        }
        if ($this->authorizationChecker === null || !$this->authorizationChecker->isGranted($this->role)) {
            return $this->error('Access denied.', [], $locale, Response::HTTP_FORBIDDEN);
        }

        $action = '';
        try {
            $this->checkCsrfToken($request);
            // The connector does not write to the session: it is released, so other requests of the user (Jodit sends
            // some at once) do not wait for it while files are uploaded or thumbnails are made
            if ($request->hasSession() && $request->getSession()->isStarted()) {
                $request->getSession()->save();
            }
            $this->checkRequestSize($request);

            $action = $this->parameter($request, 'action');
            if (isset(self::ACTION_PERMISSIONS[$action]) && !$this->isAllowed(self::ACTION_PERMISSIONS[$action])) {
                throw new FileBrowserException('You are not allowed to do this.');
            }

            return $this->success(match ($action) {
                'permissions' => ['permissions' => $this->getPermissions()],
                'folders' => $this->folders($request),
                'files' => $this->files($request),
                'fileUpload' => $this->upload($request, $locale),
                'folderCreate' => $this->createFolder($request),
                'fileRemove' => $this->removeFile($request),
                'folderRemove' => $this->removeFolder($request),
                'fileRename' => $this->renameFile($request),
                'folderRename' => $this->renameFolder($request),
                'fileMove' => $this->moveFile($request),
                'folderMove' => $this->moveFolder($request),
                'imageResize' => $this->resizeImage($request),
                'imageCrop' => $this->cropImage($request),
                'getLocalFileByUrl' => $this->getLocalFileByUrl($request),
                default => throw new FileBrowserException('Unknown action "%action%".', ['%action%' => $action]),
            }, $locale);
        } catch (FileBrowserException $e) {
            // The listed folder does not exist (removed or renamed meanwhile): the script opens the root folder
            $code = $e instanceof FolderNotFoundException && \in_array($action, ['files', 'folders'], true)
                ? Response::HTTP_NOT_FOUND
                : null;

            return $this->error($e->getMessage(), $e->getParameters(), $locale, code: $code);
        }
    }

    /**
     * @return array<string, bool>
     */
    private function getPermissions(): array
    {
        $editImages = $this->isAllowed('edit_images') && $this->fileManager->canEditImages();

        return [
            'allowFiles' => true,
            'allowFileDownload' => true,
            'allowFileUpload' => $this->isAllowed('upload'),
            'allowFileUploadRemote' => false,
            'allowFileRemove' => $this->isAllowed('remove'),
            'allowFileRename' => $this->isAllowed('rename'),
            'allowFileMove' => $this->isAllowed('move'),
            'allowFolders' => true,
            'allowFolderTree' => true,
            'allowFolderCreate' => $this->isAllowed('create_folder'),
            'allowFolderRemove' => $this->isAllowed('remove'),
            'allowFolderRename' => $this->isAllowed('rename'),
            'allowFolderMove' => $this->isAllowed('move'),
            'allowImageResize' => $editImages,
            'allowImageCrop' => $editImages,
            'allowGeneratePdf' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function folders(Request $request): array
    {
        $path = $this->parameter($request, 'path');

        return ['sources' => [$this->source($path, ['folders' => $this->fileManager->listFolders($path)])]];
    }

    /**
     * @return array<string, mixed>
     */
    private function files(Request $request): array
    {
        $path = $this->parameter($request, 'path');
        $mods = $this->arrayParameter($request, 'mods');
        $onlyImages = filter_var($mods['onlyImages'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return ['sources' => [$this->source($path, ['files' => $this->fileManager->listFiles($path, $onlyImages)])]];
    }

    /**
     * Each file is uploaded separately: the others are kept when one of them fails, its error is in the messages
     *
     * @return array<string, mixed>
     */
    private function upload(Request $request, ?string $locale): array
    {
        $path = $this->parameter($request, 'path');
        $files = $request->files->get('files');
        $files = array_filter(\is_array($files) ? $files : [$files], static fn($file): bool => $file instanceof UploadedFile);
        if ($files === []) {
            throw new FileBrowserException('No file was uploaded.');
        }

        $names = $isImages = $messages = [];
        foreach ($files as $file) {
            try {
                $uploaded = $this->fileManager->upload($path, $file);
                $names[] = $uploaded['name'];
                $isImages[] = $uploaded['isImage'];
            } catch (FileBrowserException $e) {
                $messages[] = $this->translate($e->getMessage(), $e->getParameters(), $locale);
            }
        }
        if ($names === []) {
            throw new FileBrowserException(implode(' ', $messages));
        }

        return [
            'files' => $names,
            'isImages' => $isImages,
            'baseurl' => $this->fileManager->getUrl($path),
            'path' => $this->fileManager->formatPath($path),
            'source' => self::SOURCE_NAME,
            'messages' => $messages,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createFolder(Request $request): array
    {
        $name = $this->fileManager->createFolder($this->parameter($request, 'path'), $this->parameter($request, 'name'));

        return ['messages' => [['The folder "%name%" was created.', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeFile(Request $request): array
    {
        $name = $this->parameter($request, 'name');
        $this->fileManager->removeFile($this->parameter($request, 'path'), $name);

        return ['messages' => [['The file "%name%" was removed.', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeFolder(Request $request): array
    {
        $name = $this->parameter($request, 'name');
        $this->fileManager->removeFolder($this->parameter($request, 'path'), $name);

        return ['messages' => [['The folder "%name%" was removed.', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function renameFile(Request $request): array
    {
        $name = $this->fileManager->renameFile($this->parameter($request, 'path'), $this->parameter($request, 'name'), $this->parameter($request, 'newname'));

        return ['messages' => [['The file was renamed to "%name%".', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function renameFolder(Request $request): array
    {
        $name = $this->fileManager->renameFolder($this->parameter($request, 'path'), $this->parameter($request, 'name'), $this->parameter($request, 'newname'));

        return ['messages' => [['The folder was renamed to "%name%".', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function moveFile(Request $request): array
    {
        $this->fileManager->moveFile($this->parameter($request, 'from'), $this->parameter($request, 'path'));

        return ['messages' => [['The file was moved.', []]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function moveFolder(Request $request): array
    {
        $this->fileManager->moveFolder($this->parameter($request, 'from'), $this->parameter($request, 'path'));

        return ['messages' => [['The folder was moved.', []]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function resizeImage(Request $request): array
    {
        $box = $this->arrayParameter($request, 'box');
        $name = $this->fileManager->resizeImage(
            $this->parameter($request, 'path'),
            $this->parameter($request, 'name'),
            $this->parameter($request, 'newname'),
            self::integer($box['w'] ?? null),
            self::integer($box['h'] ?? null)
        );

        return ['messages' => [['The image "%name%" was saved.', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function cropImage(Request $request): array
    {
        $box = $this->arrayParameter($request, 'box');
        $name = $this->fileManager->cropImage(
            $this->parameter($request, 'path'),
            $this->parameter($request, 'name'),
            $this->parameter($request, 'newname'),
            self::integer($box['x'] ?? 0),
            self::integer($box['y'] ?? 0),
            self::integer($box['w'] ?? null),
            self::integer($box['h'] ?? null)
        );

        return ['messages' => [['The image "%name%" was saved.', ['%name%' => $name]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function getLocalFileByUrl(Request $request): array
    {
        return $this->fileManager->findByUrl($this->parameter($request, 'url')) + ['source' => self::SOURCE_NAME];
    }

    /**
     * A source of Jodit (the file browser has one)
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function source(string $path, array $data): array
    {
        return [
            'name' => self::SOURCE_NAME,
            'title' => self::SOURCE_NAME,
            'baseurl' => $this->fileManager->getUrl(),
            'path' => $this->fileManager->formatPath($path),
            'files' => [],
            'folders' => [],
            ...$data,
        ];
    }

    private function checkCsrfToken(Request $request): void
    {
        if ($this->csrfTokenManager === null) {
            throw new FileBrowserException('CSRF protection is not enabled, enable framework.csrf_protection.');
        }

        $token = $request->headers->get('X-CSRF-Token');
        if (!\is_string($token) || $token === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            throw new FileBrowserException('Invalid CSRF token, reload the page and try again.');
        }
    }

    /**
     * PHP drops the whole request (the files and all the parameters) when it is larger than post_max_size
     */
    private function checkRequestSize(Request $request): void
    {
        $maxSize = ImageProcessor::bytes((string)ini_get('post_max_size'));
        if ($maxSize > 0 && (int)$request->server->get('CONTENT_LENGTH') > $maxSize
            && $request->request->count() === 0 && $request->files->count() === 0) {
            throw new FileBrowserException('The uploaded files are too large, the server accepts at most %size% at once.', ['%size%' => FileManager::humanSize($maxSize)]);
        }
    }

    private function isAllowed(string $permission): bool
    {
        return $this->permissions[$permission] ?? true;
    }

    /**
     * A text parameter of the POST data (the action may be in the query too)
     */
    private function parameter(Request $request, string $name): string
    {
        $value = $request->request->all()[$name] ?? ($name === 'action' ? $request->query->all()[$name] ?? '' : '');
        if (!\is_scalar($value)) {
            throw new FileBrowserException('Invalid request.');
        }

        return (string)$value;
    }

    /**
     * @return array<mixed>
     */
    private function arrayParameter(Request $request, string $name): array
    {
        $value = $request->request->all()[$name] ?? [];
        if (!\is_array($value)) {
            throw new FileBrowserException('Invalid request.');
        }

        return $value;
    }

    private static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new FileBrowserException('Invalid size of the image.');
        }

        return (int)round((float)$value);
    }

    /**
     * Locale of the page with the editor (the "locale" query parameter of the connector URL)
     */
    private function getLocale(Request $request): ?string
    {
        $locale = $request->query->all()['locale'] ?? null;

        return \is_string($locale) && preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})*$/', $locale) ? $locale : null;
    }

    /**
     * @param array<string, mixed> $data Messages are pairs of a text and its parameters, they are translated
     */
    private function success(array $data, ?string $locale): JsonResponse
    {
        $messages = [];
        foreach ($data['messages'] ?? [] as $message) {
            $messages[] = \is_array($message) ? $this->translate($message[0], FileBrowserException::cleanParameters($message[1]), $locale) : $message;
        }

        return $this->json(true, ['messages' => $messages, 'code' => 220] + $data);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function error(
        string  $message,
        array   $parameters,
        ?string $locale,
        int     $status = Response::HTTP_OK,
        ?int    $code = null,
    ): JsonResponse
    {
        return $this->json(false, [
            'messages' => [$this->translate($message, $parameters, $locale)],
            'code' => $code ?? ($status === Response::HTTP_OK ? Response::HTTP_BAD_REQUEST : $status),
        ], $status);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(bool $success, array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        if (isset($data['messages'])) {
            $data['messages'] = array_values($data['messages']);
        }
        $response = new JsonResponse(['success' => $success, 'time' => date(DATE_ATOM), 'data' => $data], $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function translate(string $message, array $parameters, ?string $locale): string
    {
        return $this->translator !== null
            ? $this->translator->trans($message, $parameters, self::TRANSLATION_DOMAIN, $locale)
            : strtr($message, $parameters);
    }
}
