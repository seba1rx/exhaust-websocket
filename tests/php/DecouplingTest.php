<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use PHPUnit\Framework\TestCase;

/** Guarda que el núcleo no dependa de exhaust ni de tabmanager: solo `src/Exhaust/` puede usarlos. */
final class DecouplingTest extends TestCase
{
    public function testOnlyTheExhaustFolderReferencesTheFramework(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (!str_ends_with($path, '.php') || str_starts_with($path, $root . '/Exhaust/')) {
                continue;
            }
            $code = (string) file_get_contents($path);
            // `use Exhaust\...`, `\Exhaust\...` o `\TabManager\...` en código; los comentarios pueden nombrarlos
            $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $code) ?? '';
            if (preg_match('/(^|[\s(\\\\])(use\s+)?\\\\?(Exhaust|Seba1rx|TabManager)\\\\/m', $code) === 1) {
                $found[] = substr($path, strlen($root) + 1);
            }
        }
        self::assertSame([], $found, 'Core files that reference exhaust or tabmanager: ' . implode(', ', $found));
    }
}
