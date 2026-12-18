<?php

namespace PSFS\base\types\traits\Router;

use PSFS\base\Router;
use PSFS\base\types\helpers\AnnotationHelper;
use PSFS\base\types\helpers\I18nHelper;
use PSFS\base\types\helpers\RouterHelper;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Walks the controller and api classes of a module and collects the routes declared by their public methods.
 *
 * The class using it must provide `$finder` (Symfony Finder), `extractDomain()` and `exists()` (ModulesTrait).
 */
trait RouteDiscoveryTrait
{
    abstract protected function extractDomain(ReflectionClass $class);

    /**
     * @param string $namespace
     * @param array $routing
     * @param string $module
     * @return array
     * @throws ReflectionException
     */
    private function addRouting($namespace, &$routing, $module = Router::PSFS_BASE_NAMESPACE)
    {
        if (self::exists($namespace) && !I18nHelper::checkI18Class($namespace)) {
            $reflection = new ReflectionClass($namespace);
            if (false === $reflection->isAbstract() && false === $reflection->isInterface()) {
                $this->extractDomain($reflection);
                $classComments = $reflection->getDocComment();
                $api = AnnotationHelper::extractApi($classComments ?: '', $reflection);
                foreach (
                    $this->iterateRoutesFromClass(
                        $reflection,
                        (string)$api,
                        (string)$module,
                        $namespace
                    ) as $routeData
                ) {
                    list($route, $info) = $routeData;
                    $routing[$route] = $info;
                }
            }
        }

        return $routing;
    }

    /**
     * @param string $origin
     * @return \Generator
     */
    private function iterateControllerFiles(string $origin): \Generator
    {
        $files = $this->finder->files()->in($origin)->path('/(controller|api)/i')->depth('< 3')->name('*.php');
        if (!$files->hasResults()) {
            return;
        }
        foreach ($files->getIterator() as $file) {
            yield $file;
        }
    }

    /**
     * @param ReflectionClass $reflection
     * @param string $api
     * @param string $module
     * @param string $namespace
     * @return \Generator
     * @throws ReflectionException
     */
    private function iterateRoutesFromClass(
        ReflectionClass $reflection,
        string $api,
        string $module,
        string $namespace
    ): \Generator {
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $route = AnnotationHelper::extractRoute($method->getDocComment() ?: '', $method);
            if (null === $route) {
                continue;
            }
            list($route, $info) = RouterHelper::extractRouteInfo(
                $method,
                str_replace('\\', '', $api),
                str_replace('\\', '', $module)
            );
            if (null !== $route && null !== $info) {
                $info['class'] = $namespace;
                yield [$route, $info];
            }
        }
    }
}
