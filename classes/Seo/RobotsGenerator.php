<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * The core robots.txt generator, the one the "Generate robots.txt file" button of
 * Shop Parameters > Traffic & SEO runs, with the hooks modules use to add their lines.
 */
class RobotsGenerator
{
    /**
     * What the generator puts in the file, before modules add their lines.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = \Tools::getRobotsContent();

        return is_array($rules) ? $rules : [];
    }

    public function generate(): bool
    {
        return (bool) \Tools::generateRobotsFile(true);
    }
}
