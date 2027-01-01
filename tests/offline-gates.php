<?php
// Standalone: no application boot, network, scheduler, or database.
function env($key, $default = null) { return $default; }
function config_path($path) { return __DIR__.'/nonexistent/'.$path; }
function config($key, $default = null) { return $GLOBALS['settings'][$key] ?? $default; }
foreach (['tenant', 'aidos_native_flow'] as $file) {
    foreach (require __DIR__.'/../config/'.$file.'.php' as $key => $value) {
        $GLOBALS['settings'][$file.'.'.$key] = $value;
    }
}
require __DIR__.'/../app/Services/Tenant.php';
require __DIR__.'/../app/Services/NativeFlowTick.php';
if ((new App\Services\NativeFlowTick())->run() !== ['status'=>'disabled']) exit(1);
foreach (array_keys($GLOBALS['settings']) as $key) {
    if (!str_starts_with($key, 'tenant.')) continue;
    try {
        App\Services\Tenant::value(substr($key, 7));
        exit(1);
    } catch (DomainException $expected) {}
}
echo "Offline gates passed\n";
