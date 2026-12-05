<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Service;

use Ibertrand\BankSync\Service\ReviewFlagger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How ReviewFlagger decides whether a suspect booking needs review and what its note says. The
 * cases come from real misbookings by "Book all green lines".
 */
#[AllowMockObjectsWithoutExpectations]
class ReviewFlaggerTest extends TestCase
{
    private function createFlagger(?ResourceConnection $resourceConnection = null): ReviewFlagger
    {
        return new ReviewFlagger($resourceConnection ?? $this->createStub(ResourceConnection::class));
    }

    private function row(array $data): array
    {
        return $data + [
            'entity_id' => 1,
            'payer_name' => 'Hans Müller',
            'amount' => '45.0000',
            'purpose' => 'RG 10672',
            'match_confidence' => '41.5',
            'nearby_bookings' => '96',
            'document_nr' => '10672AT',
            'order_nr' => '10319AT',
            'billing_name' => 'Hans Müller',
            'document_total' => '45.0000',
        ];
    }

    public static function numberMatches(): array
    {
        return [
            'suffix on the document number' => ['KU 1327600 RG 10672 MEDIATRIX', ['10672AT', '10319AT'], 'exact'],
            'order number' => ['Bestellung 10319', ['10672AT', '10319AT'], 'exact'],
            'spaces inside the number' => ['Re 106 72', ['10672AT', ''], 'exact'],
            'leading zeros' => ['Rechnung 12345', ['000012345', ''], 'exact'],
            'letter S for a 5' => ['11S21AT 2330500 Wien', ['11521AT', '11183AT'], 'similar'],
            'one digit off' => ['11833AT 005531864 Jaidhof', ['11822AT', '11501AT'], null],
            'one digit dropped' => ['1076AT 2340600 Steyr', ['10676AT', '10300AT'], 'similar'],
            'part of a longer number' => ['KD 1106720', ['10672AT', ''], null],
            'next to another number' => ['51356 / 51115 294.26', ['51956', '51115'], 'exact'],
            'no number' => ['SEPA-Gutschrift', ['10672AT', '10319AT'], null],
            'no document' => ['RG 10672', ['', ''], null],
        ];
    }

    #[DataProvider('numberMatches')]
    public function testNumberMatch(string $purpose, array $numbers, ?string $expected): void
    {
        $this->assertSame($expected, $this->createFlagger()->getNumberMatch($purpose, $numbers));
    }

    public static function names(): array
    {
        return [
            'reversed with a comma' => ['MÜLLER, HANS', 'Hans Müller', true],
            'umlaut written out' => ['Hans Mueller', 'Hans Müller', true],
            'company paying' => ['DPD Deutschland GmbH', 'Bücherinsel GmbH', false],
            'different person' => ['Michael Kempf', 'Buchladen Leseratte', false],
            'only the first name' => ['Stefan Scherrer', 'Stefan Hölsche', false],
            'title and initials' => ['Deimel Dr.Gerhard', 'MMag. Dr. Gerhard Deimel', true],
            'eszett' => ['Manfred Heißenberger', 'Johanna Heissenberger', true],
            'no payer name' => ['', 'Hans Müller', false],
        ];
    }

    #[DataProvider('names')]
    public function testNamesOverlap(string $payer, string $billing, bool $expected): void
    {
        $this->assertSame($expected, $this->createFlagger()->namesOverlap($payer, $billing));
    }

    public function testAmountAndNumberMatchingIsLeftAlone(): void
    {
        $flagger = $this->createFlagger();
        $row = $this->row(['payer_name' => 'Someone Else']);

        $this->assertNull($flagger->getReviewNote($row));
        $this->assertSame(
            'Score 42, booked in a burst of 96: payer name differs from billing name',
            $flagger->getReviewNote($row, true),
        );
    }

    public function testNoteListsEverythingThatDoesNotMatch(): void
    {
        $note = $this->createFlagger()->getReviewNote($this->row([
            'payer_name' => 'DPD Deutschland GmbH',
            'amount' => '41.3600',
            'purpose' => '30',
            'billing_name' => 'Bücherinsel GmbH',
        ]));

        $this->assertSame(
            'Score 42, booked in a burst of 96: amount 41.36 vs. document 45.00 (-3.64); '
            . 'no document or order number in purpose; payer name differs from billing name',
            $note,
        );
    }

    public function testAmountOnlyMatchStillNeedsReview(): void
    {
        $note = $this->createFlagger()->getReviewNote($this->row([
            'payer_name' => 'PayPal Europe S.a.r.l.',
            'amount' => '4500.0000',
            'purpose' => 'PP.5213.PP/ABBUCHUNG VOM PAYPAL-KONTO',
            'document_nr' => '41176',
            'order_nr' => '40400',
            'billing_name' => 'Julen Sport AG',
            'document_total' => '4500.0000',
        ]));

        $this->assertStringContainsString('no document or order number in purpose', (string) $note);
        $this->assertStringNotContainsString('amount', (string) $note);
    }

    public function testOverpaymentIsShownWithASign(): void
    {
        $mismatches = $this->createFlagger()->getMismatches($this->row(['amount' => '-60.0000']));

        $this->assertSame(['amount 60.00 vs. document 45.00 (+15.00)'], $mismatches);
    }

    public function testMissingDocumentNeedsReview(): void
    {
        $row = $this->row(['document_nr' => null, 'order_nr' => null, 'billing_name' => null, 'document_total' => null]);

        $this->assertContains('document not found', $this->createFlagger()->getMismatches($row));
        $this->assertNotNull($this->createFlagger()->getReviewNote($row));
    }

    public function testFlagOnlyTouchesUnflaggedBookings(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->exactly(2))->method('update')
            ->willReturnCallback(function (string $table, array $data, array $where): int {
                $this->assertSame('banksync_transaction', $table);
                $this->assertSame('pending', $data['review_status']);
                $this->assertContains('review_status IS NULL', $where);
                return $where['entity_id = ?'] === 5 ? 1 : 0;
            });
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $flagged = $this->createFlagger($resourceConnection)->flag([5 => 'note', 6 => 'note']);

        $this->assertSame(1, $flagged);
    }
}
