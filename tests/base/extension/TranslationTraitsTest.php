<?php

namespace PSFS\tests\base\extension;

use PHPUnit\Framework\TestCase;
use PSFS\base\extension\traits\TranslationCatalogTrait;

class TranslationTraitsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psfs-catalog-' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function catalog(): object
    {
        return new class {
            use TranslationCatalogTrait;

            public static function call(string $method, ...$arguments): mixed
            {
                return self::$method(...$arguments);
            }

            public static function setTranslations(array $translations): void
            {
                self::$translations = $translations;
            }

            public static function keys(): array
            {
                return self::$translationsKeys;
            }

            public static function filename(): string
            {
                return self::$filename;
            }
        };
    }

    public function testCatalogIsDecodedAndABrokenFileIsEmpty(): void
    {
        $catalog = $this->catalog();
        file_put_contents($this->file, json_encode(['Hello' => 'Hola']));
        $this->assertSame(['Hello' => 'Hola'], $catalog::call('decodeCatalog', $this->file));

        file_put_contents($this->file, '{broken');
        $this->assertSame([], $catalog::call('decodeCatalog', $this->file));
    }

    public function testChangedCatalogIsReadAgain(): void
    {
        $catalog = $this->catalog();
        file_put_contents($this->file, json_encode(['a' => '1']));
        touch($this->file, time() - 60);
        $this->assertSame(['a' => '1'], $catalog::call('decodeCatalog', $this->file));

        file_put_contents($this->file, json_encode(['a' => '1', 'bb' => '22']));
        touch($this->file, time() - 30);

        $this->assertSame(['a' => '1', 'bb' => '22'], $catalog::call('decodeCatalog', $this->file));
    }

    public function testKeysAreIndexedInLowerCase(): void
    {
        $catalog = $this->catalog();
        $catalog::setTranslations(['es_ES' => ['Hello World' => 'Hola Mundo']]);

        $catalog::call('generateTranslationsKeys', 'es_ES');

        $this->assertSame(['es_ES' => ['hello world' => 'Hello World']], $catalog::keys());
    }

    public function testCustomKeyChangesTheCatalogFile(): void
    {
        $catalog = $this->catalog();

        $catalog::call('setCustomCatalogFilename', 'es_ES', null);
        $plain = $catalog::filename();
        $catalog::call('setCustomCatalogFilename', 'es_ES', 'client');

        $this->assertStringEndsWith('custom' . DIRECTORY_SEPARATOR . 'es_ES.json', $plain);
        $this->assertStringEndsWith('custom' . DIRECTORY_SEPARATOR . 'client' . DIRECTORY_SEPARATOR . 'es_ES.json', $catalog::filename());
    }
}
