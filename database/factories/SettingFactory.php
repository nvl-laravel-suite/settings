<?php

declare(strict_types=1);

namespace Nvl\Settings\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Services\SettingModelRegistry;

/**
 * Builds Setting fixture rows and their declared package parents.
 *
 * @extends Factory<Setting>
 *
 * @api
 */
final class SettingFactory extends Factory
{
    protected $model = Setting::class;

    /** Resolve the deployment root for native and inherited factories.
     * @return class-string<Setting>
     */
    public function modelName(): string
    {
        return SettingModelRegistry::modelClass();
    }

    /**
     * Define the fixture's persisted attributes.
     *
     * @return array<model-property<Setting>, mixed>
     */
    public function definition(): array
    {
        return [
            'namespace' => 'factory',
            'scope' => 'global',
            'key' => $this->faker->unique()->slug(3),
            'type' => 'string',
            'value' => $this->faker->word(),
            'definition_hash' => hash('sha256', $this->faker->uuid()),
            'revision' => 1,
        ];
    }
}
