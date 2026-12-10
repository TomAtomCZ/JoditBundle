<?php

namespace TomAtom\JoditBundle\FileBrowser;

/**
 * An error of a file browser request which is shown to the user. The message is an English text, it is translated
 * (translation domain TomAtomJoditBundle) with the parameters.
 */
class FileBrowserException extends \RuntimeException
{
    /** @var array<string, string> */
    private readonly array $parameters;

    /**
     * @param array<string, string|int> $parameters Names from requests are among them: characters of HTML and
     *                                               control characters are removed
     */
    public function __construct(string $message, array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->parameters = self::cleanParameters($parameters);
    }

    /**
     * Removes characters of HTML and control characters from the values
     *
     * @param array<string, string|int> $parameters
     *
     * @return array<string, string>
     */
    public static function cleanParameters(array $parameters): array
    {
        return array_map(
            static fn (string|int $value): string => (string)preg_replace('/[<>"\'&\x00-\x1F\x7F]/u', '', (string)$value),
            $parameters
        );
    }

    /**
     * @return array<string, string>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * The message with the parameters, untranslated
     */
    public function getFullMessage(): string
    {
        return strtr($this->getMessage(), $this->parameters);
    }
}
