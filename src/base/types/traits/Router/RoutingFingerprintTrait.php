<?php

namespace PSFS\base\types\traits\Router;

use Symfony\Component\Finder\Finder;

/**
 * Fingerprint of the controller and api sources (path, mtime and size). It changes when a route may have changed.
 */
trait RoutingFingerprintTrait
{
    protected function calculateRoutingFingerprint(): string
    {
        $seedParts = [];
        foreach ($this->routingScanTargets() as $origin) {
            foreach ($this->routingSourceFiles($origin) as $file) {
                $realPath = $file->getRealPath() ?: $file->getPathname();
                $seedParts[] = $realPath . '|' . $file->getMTime() . '|' . $file->getSize();
            }
        }

        sort($seedParts);
        return sha1(implode(';', $seedParts));
    }

    /**
     * @return string[]
     */
    private function routingScanTargets(): array
    {
        $targets = [SOURCE_DIR];
        $modulesPath = realpath(CORE_DIR);
        if (is_string($modulesPath) && $modulesPath !== '') {
            $targets[] = $modulesPath;
        }
        return array_values(array_filter($targets, 'is_dir'));
    }

    private function routingSourceFiles(string $origin): Finder
    {
        return (new Finder())
            ->files()
            ->in($origin)
            ->path('/(controller|api)/i')
            ->depth('< 3')
            ->name('*.php');
    }
}
