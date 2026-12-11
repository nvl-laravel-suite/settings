<?php

declare(strict_types=1);

namespace Nvl\Settings\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Provides static access to the consumer-facing settings repository.
 *
 * @method static mixed get(string $key)
 * @method static array<string, mixed> getMany(array<int, string> $keys)
 * @method static bool has(string $key)
 * @method static bool bool(string $key)
 * @method static int int(string $key)
 * @method static float float(string $key)
 * @method static string string(string $key)
 * @method static array<mixed> array(string $key)
 *
 * @api
 */
final class Setting extends Facade
{
    /**
     * Return the settings repository container binding.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'nvl.settings';
    }
}
