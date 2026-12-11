<?php

declare(strict_types=1);

namespace Nvl\Settings\Tests\Fixtures;

/**
 * Sample string-backed enum for testing first-class setting options.
 */
enum SettingsTestColor: string
{
    case Light = 'light';
    case Dark = 'dark';
    case System = 'system';
}
