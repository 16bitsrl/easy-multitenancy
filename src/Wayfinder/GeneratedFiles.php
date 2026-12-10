<?php

namespace Bit16\EasyMultitenancy\Wayfinder;

use Illuminate\Filesystem\Filesystem;

/**
 * The filesystem of "wayfinder:generate", reading the generated files
 * without the lines the package appends to them. Wayfinder writes a file
 * only when its content changed: unchanged files are left alone, instead of
 * being written again without the tenant and then patched again at each
 * generation (each change of a PHP file with "npm run dev").
 */
class GeneratedFiles extends Filesystem
{
    /**
     * @param  string  $path
     * @param  bool  $lock
     */
    public function get($path, $lock = false): string
    {
        return WayfinderIntegration::unpatched(parent::get($path, $lock));
    }
}
