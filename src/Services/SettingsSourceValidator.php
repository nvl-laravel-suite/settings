<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Nvl\Settings\Support\DefinitionRepository;

/**
 * Validates configured setting sources without mutating the database.
 *
 * @api
 */
final readonly class SettingsSourceValidator
{
    /**
     * Create the source-validation action.
     */
    public function __construct(private DefinitionRepository $definitions) {}

    /**
     * Return a sanitized deterministic discovery and definition status.
     * Configured roots that match no directory are listed in missing_roots without invalidating the sources.
     *
     * @return array{valid: bool, source_count: int, definition_count: int, namespaces: list<string>, source_files: list<string>, missing_roots: list<string>, checksum: string, error: null}
     */
    public function inspect(): array
    {
        $map = $this->definitions->refresh();
        $definitions = $this->definitions->all();
        $namespaces = array_keys($map);
        $paths = [];

        foreach ($map as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $path) {
                    $paths[] = $path;
                }
            } else {
                $paths[] = $entry;
            }
        }

        $sourceFiles = array_map(
            static fn (string $path): string => basename($path),
            $paths,
        );
        sort($namespaces);
        sort($sourceFiles);

        return ['valid' => true, 'source_count' => count($paths), 'definition_count' => count($definitions), 'namespaces' => $namespaces, 'source_files' => $sourceFiles, 'missing_roots' => $this->definitions->missingRoots(), 'checksum' => $this->definitions->checksum($map), 'error' => null];
    }
}
