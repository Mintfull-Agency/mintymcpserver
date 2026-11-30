<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Turns a plain value into the value PrettyBlocks stores for a field, the counterpart
 * of FieldValueReader. Entity lookups and media imports are injected.
 */
final class FieldValueWriter
{
    private const TITLE_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'span', 'div'];

    /** @var \Closure(string, int): ?string */
    private \Closure $entityName;

    /** @var \Closure(string, array<string, mixed>): string */
    private \Closure $importMedia;

    /**
     * @param (callable(string, int): ?string)|null $entityName name of an entity by collection and id, null when it does not exist
     * @param (callable(string, array<string, mixed>): string)|null $importMedia URL to store for a media URL, given the field declaration
     */
    public function __construct(
        private readonly TextSanitizer $sanitizer = new TextSanitizer(),
        ?callable $entityName = null,
        ?callable $importMedia = null,
    ) {
        $this->entityName = null === $entityName ? static fn (): ?string => null : $entityName(...);
        $this->importMedia = null === $importMedia ? static fn (string $url): string => $url : $importMedia(...);
    }

    /**
     * @param array<string, mixed> $declaration
     * @param mixed $current value stored so far, kept where the new one only changes part of it
     *
     * @throws InvalidArgumentsException when the value does not fit the field
     */
    public function write(array $declaration, mixed $value, mixed $current = null): mixed
    {
        $type = FieldValueReader::normaliseType($declaration['type'] ?? null);

        return match ($type) {
            'text', 'textarea', 'editor' => $this->sanitizer->clean($type, $this->string($value)),
            'title' => $this->title($value, $current),
            'color' => $this->color($value),
            'checkbox' => $this->bool($value),
            'slider' => $this->slider($declaration, $value),
            'datepicker' => $this->date($value),
            'select', 'radiogroup' => $this->choice($declaration, $value),
            'multiselect' => array_map(fn (mixed $v): string => $this->choice($declaration, $v), $this->list($value)),
            'selector' => $this->selector($declaration, $value),
            'fileupload' => $this->file($declaration, $value),
            default => throw new InvalidArgumentsException(sprintf('A %s field cannot be written.', '' === $type ? 'untyped' : $type)),
        };
    }

    private function string(mixed $value): string
    {
        if (!is_scalar($value) && null !== $value) {
            throw new InvalidArgumentsException('A text is expected.');
        }

        return (string) $value;
    }

    /**
     * A title keeps its tag and formatting unless a new tag is given.
     *
     * @return array<string, mixed>
     */
    private function title(mixed $value, mixed $current): array
    {
        $title = is_array($current) ? $current : ['tag' => 'p', 'classes' => []];
        $text = is_array($value) ? ($value['text'] ?? null) : $value;
        if (null !== $text) {
            $title['value'] = $this->sanitizer->clean('text', $this->string($text));
        }
        if (is_array($value) && isset($value['tag'])) {
            $tag = strtolower($this->string($value['tag']));
            if (!in_array($tag, self::TITLE_TAGS, true)) {
                throw new InvalidArgumentsException(sprintf('Title tag must be one of %s.', implode(', ', self::TITLE_TAGS)));
            }
            $title['tag'] = $tag;
        }

        return $title;
    }

    private function color(mixed $value): string
    {
        $color = trim($this->string($value));
        if ('' !== $color && 1 !== preg_match('~^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]+\)|transparent)$~i', $color)) {
            throw new InvalidArgumentsException('A colour is expected: #rrggbb, rgb(...) or rgba(...).');
        }

        return $color;
    }

    private function bool(mixed $value): bool
    {
        $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (null === $bool) {
            throw new InvalidArgumentsException('true or false is expected.');
        }

        return $bool;
    }

    /**
     * @param array<string, mixed> $declaration
     */
    private function slider(array $declaration, mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentsException('A number is expected.');
        }
        $number = (int) $value;
        $min = isset($declaration['min']) && is_numeric($declaration['min']) ? (int) $declaration['min'] : null;
        $max = isset($declaration['max']) && is_numeric($declaration['max']) ? (int) $declaration['max'] : null;
        if ((null !== $min && $number < $min) || (null !== $max && $number > $max)) {
            throw new InvalidArgumentsException(sprintf('The number must be between %s and %s.', $min ?? '-∞', $max ?? '+∞'));
        }

        return $number;
    }

    private function date(mixed $value): string
    {
        $date = trim($this->string($value));
        if ('' === $date) {
            return '';
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (false === $parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentsException('A date is expected as YYYY-MM-DD.');
        }

        return $date;
    }

    /**
     * Stores the KEY of a choice; the label is accepted too.
     *
     * @param array<string, mixed> $declaration
     */
    private function choice(array $declaration, mixed $value): string
    {
        $choices = is_array($declaration['choices'] ?? null) ? $declaration['choices'] : [];
        $wanted = $this->string($value);
        foreach ($choices as $key => $label) {
            if ((string) $key === $wanted) {
                return (string) $key;
            }
        }
        foreach ($choices as $key => $label) {
            if (is_scalar($label) && 0 === strcasecmp((string) $label, $wanted)) {
                return (string) $key;
            }
        }

        throw new InvalidArgumentsException(sprintf('"%s" is not a choice of this field. Choices: %s.', $wanted, implode(', ', array_map(static fn ($k, $l): string => $k . ' (' . (is_scalar($l) ? $l : '') . ')', array_keys($choices), $choices))));
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentsException('A list of choices is expected.');
        }

        return array_values($value);
    }

    /**
     * An entity reference: the front reloads it from show.id, the rest labels it in the editor.
     *
     * @param array<string, mixed> $declaration
     *
     * @return array{show: array{id: int, primary: int, name: string, formatted: string}}|false
     */
    private function selector(array $declaration, mixed $value): array|false
    {
        $id = is_array($value) ? ($value['id'] ?? 0) : $value;
        if (null === $id || '' === $id || 0 === $id || '0' === $id || false === $id) {
            return false;
        }
        if (!is_numeric($id) || (int) $id <= 0) {
            throw new InvalidArgumentsException('An entity id is expected (see pb_search_link_target).');
        }
        $collection = is_string($declaration['collection'] ?? null) ? $declaration['collection'] : '';
        $name = ($this->entityName)($collection, (int) $id);
        if (null === $name) {
            throw new InvalidArgumentsException(sprintf('No %s with id %d on this shop.', $collection, (int) $id));
        }

        return ['show' => [
            'id' => (int) $id,
            'primary' => (int) $id,
            'name' => $name,
            'formatted' => $id . ' - ' . $name,
        ]];
    }

    /**
     * @param array<string, mixed> $declaration
     *
     * @return array{url: string, extension?: string, mediatype?: string, filename?: string}
     */
    private function file(array $declaration, mixed $value): array
    {
        $url = trim($this->string(is_array($value) ? ($value['url'] ?? '') : $value));
        if ('' === $url) {
            return ['url' => ''];
        }
        if (1 !== preg_match('~^https?://~i', $url)) {
            throw new InvalidArgumentsException('An absolute http(s) URL is expected.');
        }
        $url = ($this->importMedia)($url, $declaration);
        $filename = basename((string) parse_url($url, PHP_URL_PATH));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return ['url' => $url, 'extension' => $extension, 'mediatype' => MediaTypes::of($extension), 'filename' => $filename];
    }
}
