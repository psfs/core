<?php

namespace PSFS\base\extension\traits;

use MatthiasMullie\Minify\JS;
use PSFS\base\config\Config;
use PSFS\base\types\helpers\AssetsHelper;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\base\types\helpers\RuntimeLimits;

/**
 * @package PSFS\base\extension\traits
 */
trait JsTrait
{
    protected function getManifestPath(string $base, string $hash): string
    {
        return $base . $hash . '.manifest';
    }

    protected function buildSourcesSignature(array $files): string
    {
        return hash('sha256', implode('|', $files));
    }

    protected function shouldRebuildProductionBundle(array $files, string $base, string $hash): bool
    {
        $bundlePath = $base . $hash . '.js';
        $manifestPath = $this->getManifestPath($base, $hash);
        if (!file_exists($bundlePath) || !file_exists($manifestPath)) {
            return true;
        }

        $currentSignature = $this->buildSourcesSignature($files);
        $storedSignature = trim((string)file_get_contents($manifestPath));
        if ($storedSignature !== $currentSignature) {
            return true;
        }

        $bundleMtime = (int)filemtime($bundlePath);
        foreach ($files as $file) {
            if (file_exists($file) && (int)filemtime($file) > $bundleMtime) {
                return true;
            }
        }

        return false;
    }


    /**
     * @param array $compiledFiles
     * @param string $baseUrl
     * @param string $hash
     */
    protected function printJs(array $compiledFiles, $baseUrl, $hash)
    {
        if (Config::getParam('debug') && 0 < count($compiledFiles)) {
            foreach ($compiledFiles as $file) {
                echo "\t\t<script type='text/javascript' src='{$file}'></script>\n";
            }
        } else {
            echo "\t\t<script type='text/javascript' src='" . $baseUrl . "/js/" . $hash . ".js'" .
                "></script>\n";
        }
    }

    /**
     * @param $pathParts
     * @param string $base
     * @param string $file
     * @param string $hash
     * @param array $compiledFiles
     * @return false|string
     * @throws \PSFS\base\exception\GeneratorException
     */
    protected function putDebugJs($pathParts, $base, $file, $hash, array &$compiledFiles)
    {
        $filePath = $hash . "_" . $pathParts[count($pathParts) - 1];
        $compiledFiles[] = "/js/" . $filePath;
        $data = "";
        if (!file_exists($base . $filePath) || filemtime($base . $filePath) < filemtime($file)) {
            $data = file_get_contents($file);
            AssetsHelper::storeContents($base . $filePath, $data);
        }
        return $data;
    }

    /**
     * @param array $files
     * @param string $basePath
     * @param string $hash
     * @param array $compiledFiles
     * @return $this
     * @throws \PSFS\base\exception\GeneratorException
     */
    protected function compileJs(array $files, $basePath, $hash, array &$compiledFiles)
    {
        $base = $basePath . "js" . DIRECTORY_SEPARATOR;
        $debug = Config::getParam('debug');
        if ($debug || $this->shouldRebuildProductionBundle($files, $base, $hash)) {
            $data = '';
            if (0 < count($files)) {
                $minifier = new JS();
                foreach ($files as $file) {
                    $pathParts = explode("/", $file);
                    if (file_exists($file)) {
                        if ($debug) {
                            $data = $this->putDebugJs($pathParts, $base, $file, $hash, $compiledFiles);
                        } else {
                            // The bundle is rebuilt here, so the sources are always added: skipping them when an
                            // older bundle exists minified nothing and overwrote the bundle with an empty file
                            $minifier->add($file);
                        }
                    }
                }
                if ($debug) {
                    AssetsHelper::storeContents($base . $hash . ".js", $data);
                } else {
                    $this->dumpJs($hash, $base, $minifier);
                    AssetsHelper::storeContents(
                        $this->getManifestPath($base, $hash),
                        $this->buildSourcesSignature($files)
                    );
                }
                unset($minifier);
            }
        }
        return $this;
    }

    /**
     * @param $hash
     * @param string $base
     * @param JS $minifier
     * @throws \PSFS\base\exception\GeneratorException
     */
    protected function dumpJs($hash, string $base, JS $minifier)
    {
        $limits = RuntimeLimits::lift();
        try {
            GeneratorHelper::createDir($base);
            if (Config::getParam('assets.obfuscate', false)) {
                $minifier->gzip($base . $hash . ".js");
            } else {
                $minifier->minify($base . $hash . ".js");
            }
        } finally {
            RuntimeLimits::restore($limits);
        }
    }
}
