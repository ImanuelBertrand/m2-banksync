<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Console\Command;

use Ibertrand\BankSync\Console\Command\FlagSuspects;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Service\ReviewFlagger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * --from and --to reach SQL as "Y-m-d H:i:s": MySQL would compare anything else as text.
 */
#[AllowMockObjectsWithoutExpectations]
class FlagSuspectsTest extends TestCase
{
    private ReviewFlagger&MockObject $reviewFlagger;
    private string $timezone;

    protected function setUp(): void
    {
        // Magento runs in UTC; created_at is UTC.
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->reviewFlagger = $this->createMock(ReviewFlagger::class);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    private function runCommand(array $options): CommandTester
    {
        $config = $this->createStub(Config::class);
        $config->method('getAcceptConfidenceThreshold')->willReturn(75.0);
        $tester = new CommandTester(new FlagSuspects($this->reviewFlagger, $config));
        $tester->execute($options + ['--dry-run' => true]);
        return $tester;
    }

    public function testGermanDateIsPassedAsAnSqlDate(): void
    {
        $this->reviewFlagger->expects($this->once())->method('findSuspects')
            ->with('2026-03-14 00:00:00', '2026-04-01 00:00:00', 75.0, 3, 2)
            ->willReturn([]);

        $this->assertSame(0, $this->runCommand(['--from' => '14.03.2026', '--to' => '2026-04-01'])->getStatusCode());
    }

    public function testWithoutAnEndEverythingUpToNowIsIncluded(): void
    {
        $this->reviewFlagger->expects($this->once())->method('findSuspects')
            ->with('2026-03-14 00:00:00', '9999-12-31 23:59:59')
            ->willReturn([]);

        $this->runCommand(['--from' => '2026-03-14']);
    }

    public function testUnreadableDateIsRefused(): void
    {
        $this->reviewFlagger->expects($this->never())->method('findSuspects');

        $this->assertSame(1, $this->runCommand(['--from' => 'last tuesday-ish'])->getStatusCode());
        $this->assertSame(1, $this->runCommand(['--from' => '2026-03-14', '--to' => 'soon'])->getStatusCode());
        $this->assertSame(1, $this->runCommand([])->getStatusCode());
    }
}
