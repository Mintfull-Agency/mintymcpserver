<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * The documents of one order in an export (orders_export_documents): its folder in the archive,
 * the links and the documents that could not be added.
 *
 * Modules hooked on actionMintyMcpServerOrderDocuments receive it as $params['documents'] and
 * add their own files (print files, certificates, labels...). Everything they add is credited to
 * them in the answer and in manifest.json.
 *
 * @api
 */
final class OrderDocuments
{
    /** @var list<array{name: string, source: string}> */
    private array $files = [];

    /** @var list<array{label: string, url: string, source: string}> */
    private array $links = [];

    /** @var list<array{document: string, reason: string, source: string}> */
    private array $missing = [];

    private string $source = 'mintymcpserver';

    /**
     * @internal built by the exporter
     */
    public function __construct(
        private readonly ExportBundle $bundle,
        private readonly int $idOrder,
        private readonly string $reference,
        private readonly string $folder,
    ) {
    }

    /**
     * @api
     */
    public function idOrder(): int
    {
        return $this->idOrder;
    }

    /**
     * @api
     */
    public function reference(): string
    {
        return $this->reference;
    }

    /**
     * Adds a file in the folder of the order, e.g. addFile('line-12/print.zip', $bytes).
     * Sub-folders are allowed; a name already used gets a numbered suffix.
     *
     * @api
     *
     * @return bool false when the file could not join the archive (too heavy, archive full): it is then
     *              listed as missing, with the reason
     */
    public function addFile(string $name, string $contents): bool
    {
        return $this->stage($name, fn (string $path): string => $this->bundle->add($path, $contents));
    }

    /**
     * Same as addFile(), from a file on disk: it is copied without being loaded in memory, the way to
     * add large files (print files, videos...).
     *
     * @api
     *
     * @return bool false when the file could not join the archive (unreadable, too heavy, archive full):
     *              it is then listed as missing, with the reason
     */
    public function addFileFromPath(string $name, string $sourcePath): bool
    {
        return $this->stage($name, fn (string $path): string => $this->bundle->addFromFile($path, $sourcePath));
    }

    /**
     * Adds a link instead of a file, for a document too heavy to copy or kept elsewhere
     * (it should not need the back-office session to open). Only http(s) URLs are kept.
     *
     * @api
     */
    public function addLink(string $label, string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || strlen($url) > 2048) {
            return false;
        }
        $this->links[] = ['label' => self::text($label, 200), 'url' => $url, 'source' => $this->source];

        return true;
    }

    /**
     * Notes a document that this order should have but that is not available yet, and why
     * (e.g. "print files not generated yet").
     *
     * @api
     */
    public function addMissing(string $document, string $reason): void
    {
        $this->missing[] = ['document' => self::text($document, 200), 'reason' => self::text($reason, 500), 'source' => $this->source];
    }

    /**
     * @internal the module whose additions follow
     */
    public function from(string $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * @internal
     *
     * @return array{id_order: int, reference: string, folder: string, files: list<array{name: string, source: string}>, links: list<array{label: string, url: string, source: string}>, missing: list<array{document: string, reason: string, source: string}>}
     */
    public function summary(): array
    {
        return [
            'id_order' => $this->idOrder,
            'reference' => $this->reference,
            'folder' => $this->folder,
            'files' => $this->files,
            'links' => $this->links,
            'missing' => $this->missing,
        ];
    }

    /**
     * @param \Closure(string): string $add adds the file at a path of the archive, returns the path it got
     */
    private function stage(string $name, \Closure $add): bool
    {
        try {
            $path = $add($this->folder . '/' . $name);
        } catch (\RuntimeException $e) {
            // ExportLimitReached included; the messages hold no server path.
            $this->addMissing($name, $e->getMessage());

            return false;
        }
        $this->files[] = ['name' => substr($path, strlen($this->folder) + 1), 'source' => $this->source];

        return true;
    }

    private static function text(string $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? ''), 0, $max);
    }
}
