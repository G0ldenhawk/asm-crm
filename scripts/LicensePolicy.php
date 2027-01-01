<?php

namespace Compliance;

use UnexpectedValueException;

final class LicensePolicy
{
    private const ALLOWED_LICENSES = [
        '0BSD',
        'Apache-2.0',
        'BSD-2-Clause',
        'BSD-3-Clause',
        'CC0-1.0',
        'ISC',
        'MIT',
        'MPL-2.0',
        'Unlicense',
        'Zlib',
    ];

    public static function assertCompliant(array $sbom, array $overrides = []): void
    {
        if (
            ($sbom['schema'] ?? null) !== 'commercial-crm-sbom.v1'
            || ! isset($sbom['components'])
            || ! is_array($sbom['components'])
        ) {
            throw new UnexpectedValueException('Invalid SBOM structure.');
        }

        foreach ($sbom['components'] as $component) {
            if (! is_array($component) || ! self::isValidComponent($component)) {
                throw new UnexpectedValueException('Invalid SBOM component.');
            }

            if ($component['development']) {
                continue;
            }

            $componentKey = self::componentKey($component);
            $licenses = $component['licenses'];

            if ($licenses === [] && isset($overrides[$componentKey])) {
                $licenses = self::validatedOverrideLicenses(
                    $componentKey,
                    $overrides[$componentKey],
                );
            }

            if (! self::licensesAllowPermissiveSelection($licenses)) {
                throw new UnexpectedValueException(
                    "Non-permissive or unknown production license: {$componentKey}",
                );
            }
        }
    }

    private static function isValidComponent(array $component): bool
    {
        return isset(
            $component['ecosystem'],
            $component['name'],
            $component['version'],
            $component['licenses'],
            $component['development'],
        )
            && is_string($component['ecosystem'])
            && $component['ecosystem'] !== ''
            && is_string($component['name'])
            && $component['name'] !== ''
            && is_string($component['version'])
            && $component['version'] !== ''
            && is_array($component['licenses'])
            && is_bool($component['development'])
            && collect($component['licenses'])->every(
                static fn (mixed $license): bool => is_string($license)
                    && trim($license) !== '',
            );
    }

    private static function componentKey(array $component): string
    {
        return "{$component['ecosystem']}:{$component['name']}@{$component['version']}";
    }

    private static function validatedOverrideLicenses(
        string $componentKey,
        mixed $override,
    ): array {
        if (
            ! is_array($override)
            || ! isset(
                $override['licenses'],
                $override['evidence_path'],
                $override['evidence_sha256'],
                $override['source_reference'],
            )
            || ! is_array($override['licenses'])
            || ! is_string($override['evidence_path'])
            || ! is_string($override['evidence_sha256'])
            || ! preg_match('/^[a-f0-9]{64}$/', $override['evidence_sha256'])
            || ! is_string($override['source_reference'])
            || $override['source_reference'] === ''
        ) {
            throw new UnexpectedValueException(
                "Invalid license override: {$componentKey}",
            );
        }

        return $override['licenses'];
    }

    private static function licensesAllowPermissiveSelection(array $licenses): bool
    {
        if ($licenses === []) {
            return false;
        }

        return collect($licenses)->contains(
            static fn (string $expression): bool => self::expressionAllows(
                $expression,
            ),
        );
    }

    private static function expressionAllows(string $expression): bool
    {
        $alternatives = preg_split(
            '/\s+OR\s+/i',
            trim($expression, " \t\n\r\0\x0B()"),
        );

        if (! is_array($alternatives)) {
            return false;
        }

        foreach ($alternatives as $alternative) {
            $requirements = preg_split(
                '/\s+AND\s+/i',
                trim($alternative, " \t\n\r\0\x0B()"),
            );

            if (
                is_array($requirements)
                && $requirements !== []
                && collect($requirements)->every(
                    static fn (string $license): bool => in_array(
                        trim($license, " \t\n\r\0\x0B()"),
                        self::ALLOWED_LICENSES,
                        true,
                    ),
                )
            ) {
                return true;
            }
        }

        return false;
    }
}
