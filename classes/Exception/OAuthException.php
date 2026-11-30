<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * An OAuth error (RFC 6749 section 5.2 / 4.1.2.1, RFC 7591 section 3.2.2).
 *
 * $redirectable tells the authorization endpoint whether the error may be sent back to the client's
 * redirect URI (it must not when the client or the redirect URI itself cannot be trusted).
 */
class OAuthException extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $httpStatus = 400,
        public readonly bool $redirectable = false,
    ) {
        parent::__construct($description);
    }

    /** @var string|null where the authorization endpoint sends the error back (RFC 6749 section 4.1.2.1) */
    public ?string $redirectUrl = null;

    public function withRedirectUrl(string $url): self
    {
        $this->redirectUrl = $url;

        return $this;
    }

    public static function redirectable(string $error, string $description): self
    {
        return new self($error, $description, 400, true);
    }

    /**
     * @return array{error: string, error_description: string}
     */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
