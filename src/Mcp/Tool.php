<?php

namespace Logwise\Mcp;

use Logwise\Logs\Level;

abstract class Tool
{
    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** JSON-schema properties. */
    public function properties(Toolkit $kit): array
    {
        return [];
    }

    public function required(): array
    {
        return [];
    }

    /**
     * @return array{0: array, 1: ?string} payload and the name of its main list (trimmed to fit size limits)
     */
    abstract public function run(array $args, Toolkit $kit): array;

    public function definition(Toolkit $kit): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $this->properties($kit)];
        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }
        $schema['additionalProperties'] = false;

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => [
                'title' => $this->title(),
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ],
        ];
    }

    // Reusable schema fragments --------------------------------------------

    protected function levelProp(string $default, string $what = 'Minimum level to include'): array
    {
        return ['type' => 'string', 'enum' => Level::names(), 'default' => $default, 'description' => $what.' (and anything more severe).'];
    }

    protected function sinceProp(Toolkit $kit, ?int $default): array
    {
        $p = [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => $kit->maxLookback(),
            'description' => 'Only entries from the last N minutes. Max '.$kit->maxLookback().' ('.round($kit->maxLookback() / 1440, 1).' days).',
        ];
        if ($default !== null) {
            $p['default'] = $default;
        }

        return $p;
    }

    protected function fileProp(): array
    {
        return ['type' => 'string', 'description' => 'Limit to one log file by the name list_log_files returns, e.g. "laravel-2025-01-31.log". Default: all files.'];
    }

    protected function limitProp(Toolkit $kit, int $default): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'maximum' => $kit->maxResults(), 'default' => $default, 'description' => 'Maximum entries to return (newest first).'];
    }

    protected function traceProp(): array
    {
        return ['type' => 'boolean', 'default' => false, 'description' => 'Include the first lines of each stack trace.'];
    }
}
