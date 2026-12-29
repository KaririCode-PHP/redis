<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 §16: each scenario of §15 a finished milestone delivers names
 * its tests in their docblock (`Scenario S33.`), so the scenario catalog
 * and the suites cannot drift apart.
 */
#[CoversNothing]
final class ScenarioTraceabilityTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** The scenarios delivered so far, by milestone: M1, M2, M3, then M4. */
    private const array DELIVERED = [
        'S07', 'S33',
        'S01', 'S02', 'S03', 'S04', 'S05', 'S06', 'S08', 'S09', 'S17', 'S31', 'S32', 'S35',
        'S10', 'S11', 'S12',
        'S13', 'S14', 'S15', 'S16', 'S18', 'S19', 'S21',
    ];

    #[Test]
    public function everyDeliveredScenarioIsInTheCatalog(): void
    {
        $specification = (string) file_get_contents(self::ROOT . '/docs/spec/SPEC-001-redis-client.md');
        preg_match_all('/^\| (S\d{2}) \|/m', $specification, $rows);

        self::assertCount(36, $rows[1]);
        foreach (self::DELIVERED as $scenario) {
            self::assertContains($scenario, $rows[1]);
        }
    }

    #[Test]
    public function everyDeliveredScenarioNamesItsTests(): void
    {
        $tests = '';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/tests', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && $file->getFilename() !== 'ScenarioTraceabilityTest.php') {
                $tests .= (string) file_get_contents($file->getPathname());
            }
        }

        foreach (self::DELIVERED as $scenario) {
            self::assertMatchesRegularExpression('/^\s*(?:\/\*\*|\*) Scenario ' . $scenario . ':/m', $tests, $scenario . ' has a test');
        }
    }
}
