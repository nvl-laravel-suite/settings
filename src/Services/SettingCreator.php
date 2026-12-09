<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Nvl\Settings\Exceptions\SettingWriteRejectedException;

/**
 * Creates a raw serialized setting inside a race-safe savepoint.
 *
 * @internal
 */
final readonly class SettingCreator
{
    /** @param array<string, mixed> $attributes */
    public function insert(array $attributes): int
    {
        try {
            $setting = SettingModelRegistry::newInstance();
            $setting->getConnection()->transaction(static function () use ($setting, $attributes): void {
                $setting->setRawAttributes($attributes);
                if (! $setting->save()) {
                    throw SettingWriteRejectedException::forKey($setting->fullKey());
                }
            });

            return 1;
        } catch (UniqueConstraintViolationException) {
            return 0;
        }
    }
}
