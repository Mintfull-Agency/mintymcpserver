<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;

/**
 * Decides whether the link of a pb_preview draft still opens it: the key must be known on this shop, and
 * the connection that made the draft must still be one the MCP server accepts (TokenAuthenticator). What
 * cuts a connection cuts its drafts too: revocation, MCP switched off, employee disabled...
 *
 * @phpstan-import-type Draft from PreviewStore
 */
class PreviewAccess
{
    public function __construct(
        private readonly PreviewStore $previews,
        private readonly TokenRepository $tokens,
        private readonly TokenAuthenticator $authenticator,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $tokens = new TokenRepository($db);
        $settings = new ModuleSettings();
        $permissionChecker = new EmployeePermissionChecker();

        return new self(
            new PreviewStore(),
            $tokens,
            new TokenAuthenticator($tokens, new AccessResolver($settings, $permissionChecker), $permissionChecker, $settings),
            $logger
        );
    }

    /**
     * @return Draft|null null whatever the reason, so that a link cannot be probed
     */
    public function open(string $key, int $idShop): ?array
    {
        $draft = $this->previews->find($key, $idShop);
        if (null === $draft) {
            return null;
        }
        $token = $this->tokens->findById($draft['id_token']);
        if (null === $token) {
            return null;
        }
        try {
            $this->authenticator->assertStillAllowed($token, $idShop);
        } catch (AuthenticationException $e) {
            $this->logger->info('pb_preview: draft refused, its connection is no longer accepted: ' . $e->getMessage(), ['id_token' => $token->id, 'id_shop' => $idShop]);

            return null;
        }

        return $draft;
    }
}
