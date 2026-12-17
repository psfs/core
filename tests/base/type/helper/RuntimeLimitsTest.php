<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\RuntimeLimits;

class RuntimeLimitsTest extends TestCase
{
    private string|false $memory;
    private string|false $time;

    protected function setUp(): void
    {
        $this->memory = ini_get('memory_limit');
        $this->time = ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', (string)$this->memory);
        ini_set('max_execution_time', (string)$this->time);
        putenv('PSFS_RUNTIME_LIMITS_RESTORE');
    }

    public function testLimitsAreLiftedAndRestored(): void
    {
        ini_set('memory_limit', '256M');

        $previous = RuntimeLimits::lift();
        $this->assertSame('-1', ini_get('memory_limit'));
        $this->assertSame('0', ini_get('max_execution_time'));

        RuntimeLimits::restore($previous);
        $this->assertSame('256M', ini_get('memory_limit'));
        $this->assertSame((string)$this->time, ini_get('max_execution_time'));
    }

    public function testLegacySwitchLeavesTheLimitsLifted(): void
    {
        ini_set('memory_limit', '256M');
        putenv('PSFS_RUNTIME_LIMITS_RESTORE=false');

        RuntimeLimits::restore(RuntimeLimits::lift());

        $this->assertSame('-1', ini_get('memory_limit'));
    }
}
