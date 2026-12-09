<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Nvl\Settings\Models\Setting;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;

/** Resolves the configured Setting while preserving native revision and persistence hooks.
 * @api
 */
final class SettingModelRegistry
{
    /** @var class-string<Setting>|null */
    private ?string $definition = null;

    private bool $validated = false;

    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /** Freeze the root before package queries run.
     * @internal
     *
     * @return class-string<Setting>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-settings.models.setting', Setting::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('Setting model configuration must name a concrete Setting subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, Setting::class);
        if ((new ReflectionMethod($class, 'booted'))->getDeclaringClass()->getName()
            !== (new ReflectionMethod(Setting::class, 'booted'))->getDeclaringClass()->getName()) {
            throw new InvalidArgumentException('Configured Settings models must retain native revision hooks.');
        }
        $this->identities->registerReplacement('settings.values', Setting::class, $class);

        return $this->definition = $class;
    }

    /** @return class-string<Setting> */
    public function settingClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $model = new $class;
            $base = new Setting;
            foreach ($base->getCasts() as $attribute => $cast) {
                if (($model->getCasts()[$attribute] ?? null) !== $cast) {
                    throw new InvalidArgumentException('Configured models must retain required package casts.');
                }
            }
            foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
                if ((new ReflectionMethod($model, $method))->getDeclaringClass()->getName()
                    !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                    throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
                }
            }
            if ($model->getKeyName() !== $base->getKeyName() || $model->getKeyType() !== 'string' || $model->getIncrementing()) {
                throw new InvalidArgumentException('Configured models must retain native UUID identity.');
            }
            $this->validated = true;
        }

        return $class;
    }

    /** @internal
     * @return class-string<Setting>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->settingClass();
    }

    /** @internal */
    public static function newInstance(): Setting
    {
        $class = self::modelClass();

        return new $class;
    }

    /** @internal
     * @return Builder<Setting>
     */
    public static function query(): Builder
    {
        return self::newInstance()->newQuery();
    }
}
