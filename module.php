<?php

declare(strict_types=1);

namespace RestrictPathsModule;

use Fisharebest\Webtrees\Registry;

require_once __DIR__ . '/RestrictPathsModule.php';

return Registry::container()->get(RestrictPathsModule::class);
