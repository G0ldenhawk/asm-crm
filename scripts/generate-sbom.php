<?php

declare(strict_types=1);

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php scripts/generate-sbom.php <output-path>\n");
    exit(64);
}

$projectRoot = dirname(__DIR__);
$outputPath = $argv[1];

$readJson = static function (string $path): array {
    $contents = file_get_contents($path);

    if (! is_string($contents)) {
        throw new RuntimeException("Unable to read {$path}");
    }

    return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
};

$normalizeLicenses = static function (mixed $licenses): array {
    if (is_string($licenses)) {
        return [$licenses];
    }

    if (! is_array($licenses)) {
        return [];
    }

    return array_values(array_unique(array_filter(
        $licenses,
        static fn (mixed $license): bool => is_string($license) && $license !== '',
    )));
};

$composerLock = $readJson("{$projectRoot}/composer.lock");
$packageLock = $readJson("{$projectRoot}/package-lock.json");
$components = [];

foreach (['packages' => false, 'packages-dev' => true] as $key => $development) {
    foreach ($composerLock[$key] ?? [] as $package) {
        $components[] = [
            'ecosystem' => 'composer',
            'name' => $package['name'],
            'version' => $package['version'],
            'licenses' => $normalizeLicenses($package['license'] ?? []),
            'development' => $development,
        ];
    }
}

foreach ($packageLock['packages'] ?? [] as $path => $package) {
    if ($path === '' || ! isset($package['name'], $package['version'])) {
        continue;
    }

    $components[] = [
        'ecosystem' => 'npm',
        'name' => $package['name'],
        'version' => $package['version'],
        'licenses' => $normalizeLicenses($package['license'] ?? []),
        'development' => (bool) ($package['dev'] ?? false),
    ];
}

usort(
    $components,
    static fn (array $left, array $right): int => [
        $left['ecosystem'],
        $left['name'],
        $left['version'],
    ] <=> [
        $right['ecosystem'],
        $right['name'],
        $right['version'],
    ],
);

$sbom = [
    'schema' => 'commercial-crm-sbom.v1',
    'upstream' => [
        'name' => 'krayin/laravel-crm',
        'tag' => 'v2.2.6',
        'commit' => 'e597417bbc537cbd9716e7f1342d65dc21ac2145',
        'license' => 'MIT',
    ],
    'components' => $components,
];

$outputDirectory = dirname($outputPath);

if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0755, true)) {
    throw new RuntimeException("Unable to create {$outputDirectory}");
}

$encoded = json_encode(
    $sbom,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
);

if (file_put_contents($outputPath, $encoded."\n") === false) {
    throw new RuntimeException("Unable to write {$outputPath}");
}

fwrite(STDOUT, 'SBOM components='.count($components)."\n");
