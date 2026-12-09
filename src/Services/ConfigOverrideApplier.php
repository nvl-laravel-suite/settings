<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

/**
 * Applies explicitly mapped effective settings to Laravel configuration.
 *
 * @internal
 */
final readonly class ConfigOverrideApplier
{
    /**
     * Create the configuration override applier.
     */
    public function __construct(
        private PlatformSettingsReader $settings,
        private PlatformConfigWriter $writer,
    ) {}

    /**
     * Apply every allowed definition mapping, including unsynchronized defaults.
     */
    public function apply(): void
    {
        if (! (bool) config('nvl-settings.overrides.enabled', false)) {
            return;
        }

        $records = $this->settings->records();
        if ($records !== null) {
            $this->writer->apply($records);
        }
    }
}
