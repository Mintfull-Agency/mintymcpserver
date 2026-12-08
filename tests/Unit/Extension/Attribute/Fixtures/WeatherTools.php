<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/**
 * Written for php-mcp/server, with positional arguments.
 */
final class WeatherTools
{
    /**
     * @return array<string, mixed>
     */
    #[McpTool('weather_get', 'Weather of a city.')]
    public function weather(#[Schema(description: 'City name.', minLength: 2)] string $city, ?TemperatureUnit $unit = null, float $days = 1.0): array
    {
        return ['city' => $city, 'unit' => $unit?->value, 'days' => $days];
    }
}
