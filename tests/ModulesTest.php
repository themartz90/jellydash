<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ModulesTest extends TestCase
{
    public function testGlobalAssetsUseEachAssetTimestampForCacheBusting(): void
    {
        $source = file_get_contents(ROOT_DIR . '/src/Modules.php');

        $this->assertIsString($source);
        $this->assertStringContainsString("filemtime(self::dir(\$name) . '/assets/' . \$file)", $source);
        $this->assertStringNotContainsString("filemtime(self::dir(\$name) . '/module.php')", $source);
    }

    public function testTwigCachePathChangesWhenModuleTemplatesChange(): void
    {
        $tmpModules = sys_get_temp_dir() . '/jellydash-mod-cache-' . bin2hex(random_bytes(6));
        $tplDir = $tmpModules . '/sample/templates';
        mkdir($tplDir, 0o777, true);
        file_put_contents($tmpModules . '/sample/module.php', "<?php return ['name' => 'sample', 'templates' => 'templates'];\n");
        $templateFile = $tplDir . '/index.twig';
        file_put_contents($templateFile, "<p>v1</p>\n");

        $probe = static function (string $modulesDir): string {
            $code = sprintf(
                'define("ROOT_DIR", %s); define("CACHE_DIR", %s); define("MODULES_DIR", %s); require ROOT_DIR . "/vendor/autoload.php"; echo Mk\Framework\View::twigCachePath();',
                var_export(ROOT_DIR, true),
                var_export(CACHE_DIR, true),
                var_export($modulesDir, true),
            );
            $pipes = [];
            $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_DIR);
            self::assertIsResource($proc);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), $err);

            return $out;
        };

        try {
            $before = $probe($tmpModules);
            $same = $probe($tmpModules);
            $this->assertSame($before, $same);

            file_put_contents($templateFile, "<p>version two with different size</p>\n");
            touch($templateFile, time() + 5);
            $after = $probe($tmpModules);
            $this->assertNotSame($before, $after);
        } finally {
            @unlink($templateFile);
            @rmdir($tplDir);
            @unlink($tmpModules . '/sample/module.php');
            @rmdir($tmpModules . '/sample');
            @rmdir($tmpModules);
        }
    }
}
