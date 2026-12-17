<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\types\helpers\Inspector;

class InspectorTest extends TestCase
{
    private array $configBackup = [];

    protected function setUp(): void
    {
        $this->configBackup = $this->configProperty()->getValue(Config::getInstance());
        Inspector::reset();
    }

    protected function tearDown(): void
    {
        $this->configProperty()->setValue(Config::getInstance(), $this->configBackup);
        putenv('PSFS_INSPECTOR_ALWAYS_COLLECT');
        putenv('PSFS_INSPECTOR_MAX_ENTRIES');
        Inspector::reset();
    }

    public function testNothingIsCollectedWhileProfilingIsDisabled(): void
    {
        $this->setProfiling(false);

        Inspector::stats('ignored');
        Inspector::stats('ignored too', Inspector::SCOPE_DEBUG);

        $this->assertCount(1, Inspector::getStats(), 'only the closing checkpoint of the report remains');
        $this->assertCount(1, Inspector::getStats(Inspector::SCOPE_DEBUG));
    }

    public function testCheckpointsAreCollectedWhenProfilingIsEnabled(): void
    {
        $this->setProfiling(true);

        Inspector::stats('first');
        Inspector::stats('second', Inspector::SCOPE_DEBUG);

        $profile = array_column(Inspector::getStats(), 'name');
        $this->assertContains('first', $profile);
        $this->assertNotContains('second', $profile);
        $this->assertContains('second', array_column(Inspector::getStats(Inspector::SCOPE_DEBUG), 'name'));
    }

    public function testLegacySwitchCollectsEvenWithProfilingDisabled(): void
    {
        $this->setProfiling(false);
        putenv('PSFS_INSPECTOR_ALWAYS_COLLECT=true');

        Inspector::stats('legacy');

        $this->assertContains('legacy', array_column(Inspector::getStats(), 'name'));
    }

    public function testEachScopeIsCappedDroppingTheOldestEntries(): void
    {
        $this->setProfiling(true);
        putenv('PSFS_INSPECTOR_MAX_ENTRIES=10');

        for ($i = 0; $i < 100; $i++) {
            Inspector::stats('entry-' . $i);
        }

        $names = array_column(Inspector::getStats(), 'name');
        $this->assertLessThanOrEqual(12, count($names));
        $this->assertContains('entry-99', $names);
        $this->assertNotContains('entry-0', $names);
    }

    public function testUnlimitedCapKeepsEverything(): void
    {
        $this->setProfiling(true);
        putenv('PSFS_INSPECTOR_MAX_ENTRIES=0');

        for ($i = 0; $i < 50; $i++) {
            Inspector::stats('entry-' . $i);
        }

        $this->assertContains('entry-0', array_column(Inspector::getStats(), 'name'));
    }

    private function setProfiling(mixed $value): void
    {
        $config = $this->configBackup;
        $config['profiling.enable'] = $value;
        $this->configProperty()->setValue(Config::getInstance(), $config);
        Inspector::reset();
    }

    private function configProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(Config::class, 'config');
    }
}
