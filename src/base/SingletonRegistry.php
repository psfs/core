<?php

namespace PSFS\base;

class SingletonRegistry
{
    const CONTEXT_SESSION = 'PSFS_CONTEXT_SESSION';
    private static $instances = [];
    /** @var array<string,object> instances that live as long as the worker, by class */
    private static array $worker = [];
    /** @var array<string,true> classes that are kept per worker instead of per request */
    private static array $workerClasses = [];

    public static function register($instance)
    {
        $currentContext = $_SERVER[self::CONTEXT_SESSION] ?? self::CONTEXT_SESSION;
        if ($instance) {
            if (!isset(self::$instances[$currentContext])) {
                self::$instances[$currentContext] = [];
            }
            $class = get_class($instance);
            if (isset(self::$workerClasses[$class])) {
                self::$worker[$class] = $instance;
                return;
            }
            self::$instances[$currentContext][$class] = $instance;
        }
    }

    public static function get($class)
    {
        $currentContext = $_SERVER[self::CONTEXT_SESSION] ?? self::CONTEXT_SESSION;
        return self::$instances[$currentContext][$class] ?? self::$worker[$class] ?? null;
    }

    public static function clear()
    {
        $currentContext = $_SERVER[self::CONTEXT_SESSION] ?? self::CONTEXT_SESSION;
        unset(self::$instances[$currentContext]);
    }

    public static function drop($class)
    {
        $currentContext = $_SERVER[self::CONTEXT_SESSION] ?? self::CONTEXT_SESSION;
        unset(self::$instances[$currentContext][$class], self::$worker[$class]);
    }

    /**
     * Classes whose instance is kept for the whole life of a long running worker. Changing the list drops what the
     * worker kept. An empty list restores one instance per request.
     * @param string[] $classes
     */
    public static function setWorkerClasses(array $classes): void
    {
        $classes = array_fill_keys($classes, true);
        if ($classes !== self::$workerClasses) {
            self::$workerClasses = $classes;
            self::$worker = [];
        }
    }

    public static function clearWorker(): void
    {
        self::$worker = [];
    }
}