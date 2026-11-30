<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\EmployeeRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use Mintfull\MintyMcpServer\Repository\OAuthCodeRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;

/**
 * Composition root of the OAuth front controllers (the back-office Symfony container is not
 * available there, see McpServerFactory).
 */
final class OAuthFactory
{
    private ?\Db $db = null;
    private ?ModuleSettings $settings = null;
    private ?AuditLogRepository $auditLog = null;
    private ?ModuleLogger $logger = null;
    private ?EmployeePermissionChecker $permissionChecker = null;

    public function clientRegistrar(): ClientRegistrar
    {
        return new ClientRegistrar(new OAuthClientRepository($this->db()), $this->settings(), new LoginThrottle($this->auditLog()), $this->auditLog());
    }

    public function authorizationService(): AuthorizationService
    {
        return new AuthorizationService(
            new OAuthClientRepository($this->db()),
            new OAuthCodeRepository($this->db()),
            $this->settings(),
            new AccessResolver($this->settings(), $this->permissionChecker()),
            $this->permissionChecker(),
            new LoginThrottle($this->auditLog()),
            $this->auditLog(),
            new EmployeeRepository($this->db())
        );
    }

    public function emailCodeVerifier(): EmailCodeVerifier
    {
        return new EmailCodeVerifier(
            new LoginCodeRepository($this->db()),
            new LoginCodeMailer($this->logger()),
            new LoginThrottle($this->auditLog()),
            $this->auditLog(),
            EmailCodeVerifier::secretFromShop()
        );
    }

    public function tokenService(): TokenService
    {
        return new TokenService(
            new OAuthClientRepository($this->db()),
            new OAuthCodeRepository($this->db()),
            new TokenRepository($this->db()),
            $this->settings(),
            new AccessResolver($this->settings(), $this->permissionChecker()),
            $this->permissionChecker(),
            $this->auditLog(),
            $this->logger()
        );
    }

    public function settings(): ModuleSettings
    {
        return $this->settings ??= new ModuleSettings();
    }

    public function logger(): ModuleLogger
    {
        return $this->logger ??= new ModuleLogger();
    }

    private function db(): \Db
    {
        return $this->db ??= \Db::getInstance();
    }

    private function auditLog(): AuditLogRepository
    {
        return $this->auditLog ??= new AuditLogRepository($this->db(), $this->logger());
    }

    private function permissionChecker(): EmployeePermissionChecker
    {
        return $this->permissionChecker ??= new EmployeePermissionChecker();
    }
}
