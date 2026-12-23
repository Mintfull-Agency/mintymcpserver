<?php

declare(strict_types=1);

/*
 * Stand-ins for the namespaced core and Symfony classes touched by the unit-tested code paths
 * (see stubs.php for the global ones). They behave as on PrestaShop 8.
 */

namespace Symfony\Component\HttpFoundation {
    if (!class_exists(ParameterBag::class)) {
        /**
         * As Symfony 4.4 (PrestaShop 8): all() takes no key and returns every parameter.
         */
        class ParameterBag
        {
            /**
             * @param array<string, mixed> $parameters
             */
            public function __construct(private array $parameters = [])
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function all(): array
            {
                return $this->parameters;
            }
        }
    }
}

namespace PrestaShop\Autoload {
    if (!class_exists(PrestashopAutoload::class)) {
        class PrestashopAutoload
        {
            public static function getInstance(): self
            {
                return new self();
            }

            public function generateIndex(): void
            {
            }
        }
    }
}

namespace PrestaShop\PrestaShop\Adapter {
    if (!class_exists(SymfonyContainer::class)) {
        /**
         * As on the MCP front controller: no back-office kernel, so no container.
         */
        class SymfonyContainer
        {
            public static function getInstance(): ?object
            {
                return null;
            }
        }
    }

    if (!class_exists(Configuration::class)) {
        class Configuration
        {
        }
    }
}

namespace PrestaShop\PrestaShop\Adapter\Image {
    if (!class_exists(ImageGenerator::class)) {
        /**
         * As PrestaShop 8.0: no constructor, so the module runs its own resize loop.
         */
        class ImageGenerator
        {
        }
    }
}

namespace PrestaShop\PrestaShop\Core\Image {
    use PrestaShop\PrestaShop\Adapter\Configuration;

    if (!class_exists(ImageFormatConfiguration::class)) {
        class ImageFormatConfiguration
        {
            /** @var list<string> */
            public static array $formats = ['jpg'];

            public function __construct(Configuration $configuration)
            {
            }

            /**
             * @return list<string>
             */
            public function getGenerationFormats(): array
            {
                return self::$formats;
            }
        }
    }
}
