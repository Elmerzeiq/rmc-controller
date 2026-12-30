<?php

namespace App\Services;

use Illuminate\Support\Collection;

/** Reference metadata is immutable during domain imports under the master lock. */
class ImportMaterialReferenceCache
{
    private static ?array $values = null;

    public static function run(callable $callback): mixed
    {
        if (self::$values !== null) {
            return $callback();
        }
        self::$values = [];
        try {
            return $callback();
        } finally {
            self::$values = null;
        }
    }

    public static function remember(array $parameters, callable $load): Collection
    {
        if (self::$values === null) {
            return $load();
        }
        $key = json_encode($parameters, JSON_THROW_ON_ERROR);
        self::$values[$key] ??= $load();

        // Return a separate collection; arrays retain PHP's copy-on-write isolation.
        return collect(self::$values[$key]->all());
    }
}
