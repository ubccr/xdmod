<?php

declare(strict_types=1);

namespace CCR\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

/**
 * Allows dotted portal setting lookups such as %env(portal_settings:general.debug_mode)%.
 *
 * Symfony 6.4 allows periods in colon-terminated env expression segments.
 * This bag adds an internal trailing colon to dotted portal setting arguments,
 * including those wrapped by other processors. Symfony manages the resulting
 * placeholders, and {@see \CCR\EnvVar\PortalSettingsEnvVarProcessor} strips the colon at runtime.
 */
#[Exclude]
class XdmodEnvPlaceholderParameterBag extends EnvPlaceholderParameterBag
{
    public function get(string $name): array|bool|string|int|float|\UnitEnum|null
    {
        return parent::get(self::normalizeName($name));
    }

    public function set(string $name, array|bool|string|int|float|\UnitEnum|null $value): void
    {
        parent::set(self::normalizeName($name), self::normalizeValue($value));
    }

    public function has(string $name): bool
    {
        return parent::has(self::normalizeName($name));
    }

    public function remove(string $name): void
    {
        parent::remove(self::normalizeName($name));
    }

    /**
     * Normalizes dotted portal setting expressions in parameter or bundle configuration values.
     *
     * Recurses through array values and handles expressions embedded in strings
     * while preserving array keys, escaped percent signs, and other placeholders.
     * The container builder also calls this before Symfony processes bundle
     * configuration with its own parameter bag.
     */
    public static function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::normalizeValue(...), $value);
        }

        if (!is_string($value)) {
            return $value;
        }

        return preg_replace_callback(
            '/%%|%([^%\s]+)%/',
            static fn (array $match): string => isset($match[1])
                ? '%' . self::normalizeName($match[1]) . '%'
                : $match[0],
            $value
        );
    }

    private static function normalizeName(string $name): string
    {
        // A final colon lets Symfony accept the dotted processor argument.
        if (preg_match('/^env\((?:[^():]+:)*portal_settings:[\w-]+\.[\w.]+\)$/D', $name)) {
            return substr($name, 0, -1) . ':)';
        }

        return $name;
    }
}
