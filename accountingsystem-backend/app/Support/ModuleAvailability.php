<?php

namespace App\Support;

final class ModuleAvailability
{
    public static function isSupported(string $module): bool
    {
        return self::isEnabled($module) || in_array(self::normalize($module), self::disabledModules(), true);
    }

    public static function isEnabled(string $module): bool
    {
        return in_array(self::normalize($module), config('module_availability.enabled', []), true)
            && ! in_array(self::normalize($module), self::disabledModules(), true);
    }

    /**
     * @return array<int, string>
     */
    public static function disabledModules(): array
    {
        return config('module_availability.disabled', []);
    }

    private static function normalize(string $module): string
    {
        return strtolower(trim($module));
    }
}
