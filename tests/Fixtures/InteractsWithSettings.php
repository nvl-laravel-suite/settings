<?php

declare(strict_types=1);

namespace Nvl\Settings\Tests\Fixtures;

use Nvl\Settings\Testing\InteractsWithSettings as PublicInteractsWithSettings;

/**
 * Internal test fixture alias for the public testing helper trait.
 *
 * @internal
 */
trait InteractsWithSettings
{
    use PublicInteractsWithSettings;
}
