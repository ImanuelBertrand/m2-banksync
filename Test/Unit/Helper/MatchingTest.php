<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Helper;

use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Model\TempTransaction;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\App\Helper\Context;
use Magento\Sales\Model\Order\Invoice;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class MatchingTest extends TestCase
{
    private const array WEIGHTS = ['amount' => 40.0, 'purpose' => 30.0, 'payer_name' => 30.0];

    private function createMatching(float $threshold = 10.0, bool $strict = false, float $nameScore = 0.0): Matching
    {
        $config = $this->createStub(Config::class);
        $config->method('getAmountThreshold')->willReturn($threshold);
        $config->method('useStrictAmountMatching')->willReturn($strict);
        $config->method('getWeightConfig')->willReturnCallback(fn(string $type): float => self::WEIGHTS[$type]);

        $matching = $this->getMockBuilder(Matching::class)
            ->setConstructorArgs([
                $this->createStub(Context::class),
                $this->createStub(CustomerFactory::class),
                $this->createStub(CustomerResource::class),
                $config,
            ])
            ->onlyMethods(['compareName', 'comparePurpose'])
            ->getMock();
        $matching->method('compareName')->willReturn($nameScore);
        $matching->method('comparePurpose')->willReturn(0.0);

        return $matching;
    }

    private function createTransaction(float|string|null $amount): TempTransaction
    {
        $transaction = new ReflectionClass(TempTransaction::class)->newInstanceWithoutConstructor();
        $transaction->setData('amount', $amount);
        return $transaction;
    }

    private function createInvoice(float|string $grandTotal): Invoice
    {
        $invoice = new ReflectionClass(Invoice::class)->newInstanceWithoutConstructor();
        $invoice->setData('grand_total', $grandTotal);
        return $invoice;
    }

    // -----------------------------------------------------------------------------------------
    // getBillingNameCandidates
    // -----------------------------------------------------------------------------------------

    public static function billingNameCandidatesProvider(): array
    {
        return [
            'null' => [null, []],
            'empty' => ['', []],
            'whitespace only' => ["  \t\n ", []],
            'separators only' => [' , ; ', []],
            'starts with a number' => ['12345 ACME GMBH', []],
            'single word' => ['ACME', ['acme']],
            'name only' => ['MAX MUSTERMANN', ['max', 'max mustermann', 'mustermann max']],
            'name followed by address (the reported case, double space included)' => [
                'FIRST LAST STREETNAME  12 1234 CITY SG',
                ['first', 'first last', 'first last streetname', 'last first'],
            ],
            'digit inside a word ends the name' => ['MAX MUSTERMANN C/O2 X', ['max', 'max mustermann', 'mustermann max']],
            'surname first with a comma' => [
                'MUSTERMANN, MAX',
                ['mustermann', 'mustermann max', 'max mustermann'],
            ],
            'tabs and newlines are separators' => ["MAX\tMUSTERMANN\n", ['max', 'max mustermann', 'mustermann max']],
            'real umlauts are kept, case folded' => ['JÜRGEN MÜLLER', ['jürgen', 'jürgen müller', 'müller jürgen']],
            'salutation and title are dropped' => ['HERR DR. MAX MUSTERMANN', ['max', 'max mustermann', 'mustermann max']],
            'only a salutation' => ['FRAU', []],
            'surname of several words before a comma' => [
                'VON DER LEYEN, URSULA',
                ['von', 'von der', 'von der leyen', 'von der leyen ursula', 'der von', 'ursula von der leyen'],
            ],
            'comma with a salutation and an address after it' => [
                // The street has no digit of its own, so it counts as a name word, as without a comma.
                'MUSTERMANN, HERR MAX PETER HAUPTSTR 1',
                [
                    'mustermann', 'mustermann herr', 'mustermann herr max', 'mustermann herr max peter',
                    'mustermann herr max peter hauptstr', 'herr mustermann',
                    'max mustermann', 'max peter mustermann', 'max peter hauptstr mustermann',
                ],
            ],
            'comma without a surname' => [', MAX', ['max']],
        ];
    }

    #[DataProvider('billingNameCandidatesProvider')]
    public function testBillingNameCandidates(?string $payerName, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, $this->createMatching()->getBillingNameCandidates($payerName));
    }

    public function testTransliteratedUmlautsAreRestoredPerWord(): void
    {
        $candidates = $this->createMatching()->getBillingNameCandidates('MICHAEL MUELLER HAUPTSTR 1');

        // "michael" has an "ae" that is not an umlaut, "mueller" has one that is: only a per-word
        // choice produces the real name.
        $this->assertContains('michael müller', $candidates);
        $this->assertContains('michael mueller', $candidates);
        $this->assertContains('müller michael', $candidates);
        $this->assertNotContains('hauptstr', $candidates);
    }

    public function testHyphenatedNamesStayOneWord(): void
    {
        $candidates = $this->createMatching()->getBillingNameCandidates('ANNA MUELLER-LUEDENSCHEIDT');

        $this->assertContains('anna müller-lüdenscheidt', $candidates);
        $this->assertContains('anna mueller-luedenscheidt', $candidates);
    }

    public function testNameIsCappedAtMaxWords(): void
    {
        $candidates = $this->createMatching()->getBillingNameCandidates('A B C D E F G');

        $this->assertContains('a b c d e', $candidates);
        $this->assertNotContains('a b c d e f', $candidates);
        $this->assertCount(Matching::MAX_NAME_WORDS + 1, $candidates);
    }

    public function testCandidateCountStaysBoundedWhenEveryWordHasAnUmlaut(): void
    {
        // Worst case: 2^1 + ... + 2^5 prefixes plus 2^2 for the swapped pair.
        $candidates = $this->createMatching()->getBillingNameCandidates('AE OE UE AE OE UE');

        $this->assertCount(66, $candidates);
        $this->assertSame(array_values(array_unique($candidates)), $candidates);
    }

    public function testRealAndTransliteratedUmlautsInOneWord(): void
    {
        // "hübner" is transliterated, the "ue" in "queisser" is real.
        $candidates = $this->createMatching()->getBillingNameCandidates('HUEBNER-QUEISSER');

        $this->assertContains('hübner-queisser', $candidates);
        $this->assertContains('huebner-queisser', $candidates);
        $this->assertContains('hübner-qüisser', $candidates);
    }

    public function testEveryCombinationUpToThreeUmlautsInOneWord(): void
    {
        $candidates = $this->createMatching()->getBillingNameCandidates('AEOEUE');

        $this->assertEqualsCanonicalizing(
            ['aeoeue', 'äoeue', 'aeöue', 'aeoeü', 'äöue', 'äoeü', 'aeöü', 'äöü'],
            $candidates,
        );
    }

    public function testManyUmlautsInEveryWordStayBounded(): void
    {
        // Four occurrences in each of five words: 10 spellings per word, which would multiply to 10^5
        // for the full name. A sequence over 2^5 combinations falls back to as written and fully
        // restored per word: 10 for one word, then 2^2 + 2^3 + 2^4 + 2^5. The swapped pair adds
        // nothing here, all five words being the same.
        $word = 'AEOEUEAE';
        $candidates = $this->createMatching()->getBillingNameCandidates(implode(' ', array_fill(0, 5, $word)));

        $this->assertCount(70, $candidates);
        $this->assertContains('äöüä äöüä', $candidates);
        $this->assertContains('aeoeueae', $candidates);
    }

    // -----------------------------------------------------------------------------------------
    // getMatchConfidence: the amount part
    // -----------------------------------------------------------------------------------------

    public static function amountScoreProvider(): array
    {
        // [transaction amount, document total, threshold, strict, expected confidence without name]
        return [
            'exact' => [100.0, 100.0, 10.0, false, 40.0],
            'exact within a cent' => [100.0, '100.0050', 10.0, false, 40.0],
            'credit memo: negative amount against a positive total' => [-25.5, 25.5, 10.0, false, 40.0],
            'half the threshold' => [100.0, 105.0, 10.0, false, 20.0],
            'at the threshold' => [100.0, 110.0, 10.0, false, 0.0],
            'far beyond the threshold is 0, not negative' => [100.0, 1000.0, 10.0, false, 0.0],
            'strict, off by a little' => [100.0, 100.5, 10.0, true, 0.0],
            'strict, exact' => [100.0, 100.0, 10.0, true, 40.0],
            'no threshold configured: no division by zero' => [100.0, 105.0, 0.0, false, 0.0],
            'no threshold configured, exact' => [100.0, 100.0, 0.0, false, 40.0],
            'amount as the database returns it' => ['100.0000', '100.0000', 10.0, false, 40.0],
        ];
    }

    #[DataProvider('amountScoreProvider')]
    public function testAmountScore(
        float|string $amount,
        float|string $grandTotal,
        float $threshold,
        bool $strict,
        float $expected,
    ): void {
        $confidence = $this->createMatching($threshold, $strict)
            ->getMatchConfidence($this->createTransaction($amount), $this->createInvoice($grandTotal));

        $this->assertSame($expected, $confidence);
    }

    public function testWrongAmountDoesNotCancelAPerfectNameMatch(): void
    {
        // The reported case: right name, no purpose, amount nowhere near.
        $confidence = $this->createMatching(10.0, false, 1.0)
            ->getMatchConfidence($this->createTransaction(49.9), $this->createInvoice(310.0));

        $this->assertSame(self::WEIGHTS['payer_name'], $confidence);
    }
}
