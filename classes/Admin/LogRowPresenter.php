<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * One row of the audit log page: French date, and the arguments cut to a readable excerpt with
 * the full JSON (indented) kept for a details block.
 */
final class LogRowPresenter
{
    public const EXCERPT_LENGTH = 100;

    /**
     * @param array<string, mixed> $row a row of AuditLogRepository::search()
     *
     * @return array{date: ?string, employee: string, token: string, tool: string, status: string, message: string, excerpt: string, arguments: ?string, ip: string, durationMs: int}
     */
    public static function present(array $row): array
    {
        $arguments = trim((string) ($row['arguments'] ?? ''));
        $excerpt = mb_strlen($arguments) > self::EXCERPT_LENGTH
            ? rtrim(mb_substr($arguments, 0, self::EXCERPT_LENGTH)) . '…'
            : $arguments;

        return [
            'date' => AdminDate::fromDatabase(isset($row['date_add']) ? (string) $row['date_add'] : null),
            'employee' => trim((string) ($row['employee_name'] ?? '')),
            'token' => (string) ($row['token_name'] ?? ''),
            'tool' => (string) ($row['tool'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'message' => trim((string) ($row['message'] ?? '')),
            'excerpt' => $excerpt,
            // Only when the excerpt hides something.
            'arguments' => $excerpt === $arguments ? null : self::indent($arguments),
            'ip' => (string) ($row['ip'] ?? ''),
            'durationMs' => (int) ($row['duration_ms'] ?? 0),
        ];
    }

    private static function indent(string $json): string
    {
        try {
            $decoded = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Stored arguments cut at 4000 characters are no longer valid JSON: shown as they are.
            return $json;
        }

        return (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
