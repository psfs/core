<?php

namespace PSFS\base\types\traits\Router;

use InvalidArgumentException;
use PSFS\base\config\Config;
use PSFS\base\exception\ConfigException;
use PSFS\base\Logger;
use PSFS\base\Router;
use PSFS\base\types\helpers\RouterHelper;
use PSFS\base\types\helpers\attributes\Injectable;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * @package PSFS\base\types\traits\Router
 */
trait ModulesTrait
{
    use SluggerTrait;
    use ModuleAutoloadersCacheTrait;
    use RoutingFingerprintTrait;
    use RouteDiscoveryTrait;

    #[Injectable(class: Finder::class)]
    protected $finder;
    /**
     * @var array
     */
    private $domains = [];

    /**
     *
     */
    public function initializeFinder()
    {
        $this->finder = new Finder();
    }

    /**
     * @param string $origen
     * @param string $namespace
     * @param array $routing
     * @return array
     * @throws ReflectionException
     * @throws ConfigException
     * @throws InvalidArgumentException
     */
    private function inspectDir($origen, $namespace = 'PSFS', $routing = [])
    {
        foreach ($this->iterateControllerFiles($origen) as $file) {
            if ($namespace !== Router::PSFS_BASE_NAMESPACE && method_exists($file, 'getRelativePathname')) {
                $filename = '\\' . str_replace('/', '\\', str_replace($origen, '', $file->getRelativePathname()));
            } else {
                $filename = str_replace('/', '\\', str_replace($origen, '', $file->getPathname()));
            }
            $routing = $this->addRouting($namespace . str_replace('.php', '', $filename), $routing, $namespace);
        }
        $this->initializeFinder();
        return $routing;
    }

    /**
     *
     * @param ReflectionClass $class
     *
     * @return $this
     * @throws ConfigException
     */
    protected function extractDomain(ReflectionClass $class)
    {
        // Resolve template domains.
        if ($class->hasConstant('DOMAIN') && !$class->isAbstract()) {
            if (!is_array($this->domains)) {
                $this->domains = [];
            }
            $domain = '@' . $class->getConstant('DOMAIN') . '/';
            if (!array_key_exists($domain, $this->domains)) {
                $this->domains[$domain] = RouterHelper::extractDomainInfo($class, $domain);
            }
        }

        return $this;
    }

    /**
     * @return array
     */
    public function getDomains()
    {
        return $this->domains ?: [];
    }

    /**
     * @param boolean $hydrateRoute
     * @param SplFileInfo $modulePath
     * @param string $externalModulePath
     * @param array $routing
     * @throws ReflectionException
     */
    private function loadExternalAutoloader($hydrateRoute, SplFileInfo $modulePath, $externalModulePath, &$routing = [])
    {
        $extModule = $modulePath->getBasename();
        $moduleAutoloader = realpath(
            $externalModulePath . DIRECTORY_SEPARATOR . $extModule . DIRECTORY_SEPARATOR . 'autoload.php'
        );
        if (file_exists($moduleAutoloader)) {
            $this->foundAutoloaders[] = $moduleAutoloader;
            include_once $moduleAutoloader;
            if ($hydrateRoute) {
                $routing = $this->inspectDir(
                    $externalModulePath . DIRECTORY_SEPARATOR . $extModule,
                    '\\' . $extModule,
                    $routing
                );
            }
        }
    }

    /**
     * @param boolean $hydrateRoute
     * @param string $module
     * @param array $routing
     * @return mixed
     */
    private function loadExternalModule($hydrateRoute, $module, &$routing = [])
    {
        $modulesToIgnore = explode(',', Config::getParam('hide.modules', ''));
        try {
            $module = preg_replace('/(\\\|\/)/', DIRECTORY_SEPARATOR, $module);
            $externalModulePath = VENDOR_DIR . DIRECTORY_SEPARATOR . $module . DIRECTORY_SEPARATOR . 'src';
            if (file_exists($externalModulePath)) {
                $externalModule = $this->finder->directories()->in($externalModulePath)->depth(0);
                if ($externalModule->hasResults()) {
                    foreach ($externalModule->getIterator() as $modulePath) {
                        if (!in_array(strtoupper($modulePath->getRelativePathname()), $modulesToIgnore, true)) {
                            $this->loadExternalAutoloader($hydrateRoute, $modulePath, $externalModulePath, $routing);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Logger::log($e->getMessage(), LOG_WARNING);
        }
    }

    /**
     * @param string $domainToCheck
     * @return bool
     */
    public function domainExists($domainToCheck)
    {
        $exists = false;
        $domains = array_keys($this->getDomains());
        foreach ($domains as $domain) {
            $cleanDomain = strtolower(str_replace(['@', '/', '\\'], '', $domain));
            if ($cleanDomain === strtolower($domainToCheck)) {
                $exists = true;
                break;
            }
        }
        return $exists;
    }

    /**
     * @param boolean $hydrateRoute
     */
    private function checkExternalModules($hydrateRoute = true)
    {
        if (!$hydrateRoute && $this->includeCachedAutoloaders()) {
            return;
        }
        $this->foundAutoloaders = [];
        $externalModules = $this->getExternalModules();
        $externalModules = explode(',', $externalModules);
        foreach ($externalModules as $module) {
            if (strlen($module)) {
                $this->loadExternalModule($hydrateRoute, $module, $this->routing);
            }
        }
        $this->storeAutoloaders();
    }
}
