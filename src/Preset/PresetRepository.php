<?php

declare(strict_types=1);

namespace LlmChooser\Preset;

use LlmChooser\Config\JsonStore;

use function LlmChooser\Config\ensureDir;

class PresetRepository
{
    use JsonStore;

    private const NOUN = 'Preset';

    public function __construct(private readonly string $dir)
    {
        ensureDir($this->dir);
    }

    public function load(string $id): Preset
    {
        return new Preset(self::migrate($this->loadData($id)));
    }

    /**
     * Stored presets from before Dec 2026 carry args.no_context_shift
     * (inverse of context_shift); the new key wins if both are present.
     */
    public static function migrate(array $data): array
    {
        if (isset($data['args']) && is_array($data['args']) && array_key_exists('no_context_shift', $data['args'])) {
            if (!array_key_exists('context_shift', $data['args'])) {
                $data['args']['context_shift'] = !$data['args']['no_context_shift'];
            }
            unset($data['args']['no_context_shift']);
        }
        return $data;
    }

    public function save(Preset $preset): void
    {
        $this->saveItem($preset->id, $preset);
    }

    public function setEnabled(string $id, bool $enabled): Preset
    {
        $preset = $this->load($id);
        $preset->enabled = $enabled;
        $this->save($preset);
        return $preset;
    }

    public function loadAll(): PresetCollection
    {
        $out = new PresetCollection();
        foreach ($this->readAllJson($this->dir) as $data) {
            $preset = new Preset(self::migrate($data));
            $out[$preset->id] = $preset;
        }
        return $out;
    }
}
