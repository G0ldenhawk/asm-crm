<?php

declare(strict_types=1);

use Compliance\LicensePolicy;

require dirname(__DIR__)."/vendor/autoload.php";
require __DIR__."/LicensePolicy.php";

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php scripts/check-license-policy.php <sbom-path>\n");
    exit(64);
}

$projectRoot = dirname(__DIR__);
$readJson = static function (string $path): array {
    $contents = file_get_contents($path);

    if (! is_string($contents)) {
        throw new RuntimeException("Unable to read {$path}");
    }

    return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
};

try {
    $sbom = $readJson($argv[1]);
    $policy = $readJson("{$projectRoot}/license-policy.json");

    if (
        ($policy['schema'] ?? null) !== 'commercial-crm-license-policy.v1'
        || ! isset($policy['overrides'])
        || ! is_array($policy['overrides'])
    ) {
        throw new UnexpectedValueException('Invalid license policy structure.');
    }

    foreach ($policy['overrides'] as $componentKey => $override) {
        $relativePath = $override['evidence_path'] ?? null;

        if (
            ! is_string($relativePath)
            || str_starts_with($relativePath, '/')
            || str_contains($relativePath, '..')
        ) {
            throw new UnexpectedValueException(
                "Unsafe license evidence path: {$componentKey}",
            );
        }

        $evidencePath = "{$projectRoot}/{$relativePath}";
        $actualHash = is_file($evidencePath)
            ? hash_file('sha256', $evidencePath)
            : false;

        if (
            ! is_string($actualHash)
            || ! hash_equals(
                (string) ($override['evidence_sha256'] ?? ''),
                $actualHash,
            )
        ) {
            throw new UnexpectedValueException(
                "License evidence mismatch: {$componentKey}",
            );
        }
    }

    LicensePolicy::assertCompliant($sbom, $policy['overrides']);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}

fwrite(STDOUT, "structural license policy: PASS\n");
