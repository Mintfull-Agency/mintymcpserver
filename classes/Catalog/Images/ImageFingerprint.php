<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

/**
 * What a picture looks like, in a few bytes: two files of the same photo match even
 * once resized or compressed again, which comparing the files themselves never does.
 *
 * Three signatures, all needed:
 * - the shape: a difference hash of the grey levels;
 * - the background: the median colour of the picture's edge;
 * - the product's colours: on a 4 × 4 grid, the mean colour of the pixels that differ from
 *   the background, with the share of the cell they cover.
 * The shape alone takes two shades of the same lipstick, shot the same way, for one photo.
 * Averaging whole cells is not enough either: on a packshot, the white background dilutes
 * a red bullet into a pink one. Hence the colour of the product itself, cell by cell.
 *
 * Format: 16 hex (shape) ":" 6 hex (background) ":" 16 × 8 hex (RGB + coverage per cell),
 * LENGTH characters.
 */
final class ImageFingerprint
{
    public const LENGTH = 152;
    private const SHAPE_HEX = 16;
    private const CELLS_HEX = 128;
    private const SAMPLE_SIDE = 64;
    private const GRID = 4;
    // A pixel this far (largest channel gap) from the background belongs to the product.
    private const FOREGROUND_GAP = 40;
    private const MAX_SHAPE_DISTANCE = 6;
    private const MAX_BACKGROUND_GAP = 16.0;
    // Coverage is stored 0-255 for 0-100 % of a cell.
    private const MIN_COMPARED_COVERAGE = 13;
    private const MAX_COVERAGE_GAP = 64;
    private const MAX_CELL_GAP = 20.0;

    /**
     * @param list<array{r: int, g: int, b: int, coverage: int}> $cells
     */
    private function __construct(
        public readonly string $shape,
        public readonly string $background,
        private readonly array $cells,
    ) {
    }

    public static function fromGdImage(\GdImage $image): self
    {
        $shape = self::resample($image, 9, 8);
        $bits = '';
        for ($y = 0; $y < 8; ++$y) {
            for ($x = 0; $x < 8; ++$x) {
                $bits .= self::luminance($shape, $x, $y) < self::luminance($shape, $x + 1, $y) ? '1' : '0';
            }
        }
        $shapeHex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $shapeHex .= dechex((int) bindec($nibble));
        }

        $sample = self::resample($image, self::SAMPLE_SIDE, self::SAMPLE_SIDE);
        $pixels = [];
        $edge = [[], [], []];
        for ($y = 0; $y < self::SAMPLE_SIDE; ++$y) {
            for ($x = 0; $x < self::SAMPLE_SIDE; ++$x) {
                $rgb = imagecolorat($sample, $x, $y);
                $pixel = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                $pixels[$y][$x] = $pixel;
                if (0 === $x || 0 === $y || self::SAMPLE_SIDE - 1 === $x || self::SAMPLE_SIDE - 1 === $y) {
                    for ($c = 0; $c < 3; ++$c) {
                        $edge[$c][] = $pixel[$c];
                    }
                }
            }
        }
        $background = array_map([self::class, 'median'], $edge);

        $isProduct = [];
        foreach ($pixels as $y => $line) {
            foreach ($line as $x => $pixel) {
                $isProduct[$y][$x] = max(abs($pixel[0] - $background[0]), abs($pixel[1] - $background[1]), abs($pixel[2] - $background[2])) > self::FOREGROUND_GAP;
            }
        }

        $side = intdiv(self::SAMPLE_SIDE, self::GRID);
        $cells = [];
        for ($row = 0; $row < self::GRID; ++$row) {
            for ($column = 0; $column < self::GRID; ++$column) {
                // The colour is read inside the product only: its edge, blended with the
                // background, shifts with every resize or compression.
                $inner = [0, 0, 0, 0];
                $rim = [0, 0, 0, 0];
                for ($y = $row * $side; $y < ($row + 1) * $side; ++$y) {
                    for ($x = $column * $side; $x < ($column + 1) * $side; ++$x) {
                        if (!$isProduct[$y][$x]) {
                            continue;
                        }
                        $interior = ($isProduct[$y - 1][$x] ?? false) && ($isProduct[$y + 1][$x] ?? false)
                            && ($isProduct[$y][$x - 1] ?? false) && ($isProduct[$y][$x + 1] ?? false);
                        $pixel = $pixels[$y][$x];
                        if ($interior) {
                            $inner = [$inner[0] + $pixel[0], $inner[1] + $pixel[1], $inner[2] + $pixel[2], $inner[3] + 1];
                        } else {
                            $rim = [$rim[0] + $pixel[0], $rim[1] + $pixel[1], $rim[2] + $pixel[2], $rim[3] + 1];
                        }
                    }
                }
                $count = $inner[3] + $rim[3];
                $source = $inner[3] > 0 ? $inner : $rim;
                $mean = 0 === $source[3] ? $background : [
                    (int) round($source[0] / $source[3]),
                    (int) round($source[1] / $source[3]),
                    (int) round($source[2] / $source[3]),
                ];
                $cells[] = ['r' => $mean[0], 'g' => $mean[1], 'b' => $mean[2], 'coverage' => (int) round($count * 255 / ($side * $side))];
            }
        }

        return new self($shapeHex, sprintf('%02x%02x%02x', ...$background), $cells);
    }

    /**
     * @throws \InvalidArgumentException when the string was not made by toString()
     */
    public static function fromString(string $fingerprint): self
    {
        $parts = explode(':', $fingerprint);
        if (3 !== count($parts)
            || !preg_match('/^[0-9a-f]{' . self::SHAPE_HEX . '}$/', $parts[0])
            || !preg_match('/^[0-9a-f]{6}$/', $parts[1])
            || !preg_match('/^[0-9a-f]{' . self::CELLS_HEX . '}$/', $parts[2])) {
            throw new \InvalidArgumentException(sprintf('Not an image fingerprint: "%s".', $fingerprint));
        }
        $cells = [];
        foreach (str_split($parts[2], 8) as $cell) {
            $cells[] = [
                'r' => (int) hexdec(substr($cell, 0, 2)),
                'g' => (int) hexdec(substr($cell, 2, 2)),
                'b' => (int) hexdec(substr($cell, 4, 2)),
                'coverage' => (int) hexdec(substr($cell, 6, 2)),
            ];
        }

        return new self($parts[0], $parts[1], $cells);
    }

    public function toString(): string
    {
        $cells = '';
        foreach ($this->cells as $cell) {
            $cells .= sprintf('%02x%02x%02x%02x', $cell['r'], $cell['g'], $cell['b'], $cell['coverage']);
        }

        return $this->shape . ':' . $this->background . ':' . $cells;
    }

    public function isSameImageAs(self $other): bool
    {
        return $this->shapeDistance($other) <= self::MAX_SHAPE_DISTANCE
            && $this->backgroundDistance($other) <= self::MAX_BACKGROUND_GAP
            && $this->colorDistance($other) <= self::MAX_CELL_GAP;
    }

    /**
     * Number of differing bits of the two shapes, 0 to 64.
     */
    public function shapeDistance(self $other): int
    {
        $distance = 0;
        for ($i = 0; $i < self::SHAPE_HEX; ++$i) {
            $distance += substr_count(decbin(hexdec($this->shape[$i]) ^ hexdec($other->shape[$i])), '1');
        }

        return $distance;
    }

    /**
     * Mean gap between the two backgrounds, 0 to 255 per channel.
     */
    public function backgroundDistance(self $other): float
    {
        $total = 0;
        for ($i = 0; $i < 6; $i += 2) {
            $total += abs(hexdec(substr($this->background, $i, 2)) - hexdec(substr($other->background, $i, 2)));
        }

        return $total / 3;
    }

    /**
     * The largest gap between the product colours of a cell, 0 to 255 per channel. A cell
     * the product covers in one picture and not in the other counts as 255: not the same picture.
     */
    public function colorDistance(self $other): float
    {
        $distance = 0.0;
        foreach ($this->cells as $i => $cell) {
            $twin = $other->cells[$i];
            if (abs($cell['coverage'] - $twin['coverage']) > self::MAX_COVERAGE_GAP) {
                return 255.0;
            }
            if (min($cell['coverage'], $twin['coverage']) < self::MIN_COMPARED_COVERAGE) {
                continue;
            }
            $gap = (abs($cell['r'] - $twin['r']) + abs($cell['g'] - $twin['g']) + abs($cell['b'] - $twin['b'])) / 3;
            $distance = max($distance, $gap);
        }

        return $distance;
    }

    private static function resample(\GdImage $image, int $width, int $height): \GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        // Transparent areas count as white, as on the shop.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $target;
    }

    private static function luminance(\GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }

    /**
     * @param list<int> $values
     */
    private static function median(array $values): int
    {
        sort($values);

        return $values[intdiv(count($values), 2)];
    }
}
