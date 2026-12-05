<?php

namespace Ibertrand\BankSync\Service;

use Ibertrand\BankSync\Model\Transaction;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

/**
 * Finds bookings that may have gone to the wrong document and flags them for review.
 *
 * A suspect is a full booking below a confidence limit (usually the acceptance threshold) that was
 * made together with other bookings, i.e. by "Book all green lines": a burst of bookings within a few
 * minutes. Those are booked without anyone looking at them. Each suspect is checked against its
 * document: does the amount match, does the purpose contain the document or order number, does the
 * payer's name appear in the billing name? Suspects whose amount and number both match are left
 * alone unless asked for; the others get a note saying what did not match.
 */
class ReviewFlagger
{
    public function __construct(
        protected readonly ResourceConnection $resourceConnection,
    ) {}

    /**
     * @param string $from Booking time from (inclusive), e.g. "2026-03-14"
     * @param string $to Booking time to (exclusive)
     * @param float $belowConfidence Only bookings whose confidence is below this
     * @param int $burstSize Minimum bookings within the burst window, this one included; 1 for all
     * @param int $burstMinutes Burst window, in minutes either side of the booking
     * @return array<int, array> Suspect rows, with the booked document's data
     */
    public function findSuspects(
        string $from,
        string $to,
        float $belowConfidence,
        int $burstSize = 3,
        int $burstMinutes = 2,
    ): array {
        $connection = $this->resourceConnection->getConnection();
        $transactionTable = $this->resourceConnection->getTableName('banksync_transaction');

        $nearby = $connection->select()
            ->from(['b' => $transactionTable], ['COUNT(*)'])
            ->where('b.status = ?', Transaction::STATUS_BOOKED)
            ->where('b.partial_hash IS NULL')
            ->where(sprintf(
                'b.created_at BETWEEN t.created_at - INTERVAL %1$d MINUTE AND t.created_at + INTERVAL %1$d MINUTE',
                $burstMinutes,
            ));

        $select = $connection->select()
            ->from(['t' => $transactionTable], [
                'entity_id', 'created_at', 'payer_name', 'amount', 'purpose', 'document_type', 'match_confidence',
                'nearby_bookings' => new Expression('(' . $nearby . ')'),
            ])
            ->joinLeft(
                ['ig' => $this->resourceConnection->getTableName('sales_invoice_grid')],
                "t.document_type = 'invoice' AND ig.entity_id = t.document_id",
                [],
            )
            ->joinLeft(
                ['cg' => $this->resourceConnection->getTableName('sales_creditmemo_grid')],
                "t.document_type = 'creditmemo' AND cg.entity_id = t.document_id",
                [],
            )
            ->columns([
                'document_nr' => new Expression('COALESCE(ig.increment_id, cg.increment_id)'),
                'order_nr' => new Expression('COALESCE(ig.order_increment_id, cg.order_increment_id)'),
                'billing_name' => new Expression('COALESCE(ig.billing_name, cg.billing_name)'),
                'document_total' => new Expression('COALESCE(ig.base_grand_total, cg.base_grand_total)'),
            ])
            ->where('t.status = ?', Transaction::STATUS_BOOKED)
            ->where('t.partial_hash IS NULL')
            ->where('t.review_status IS NULL')
            ->where('t.created_at >= ?', $from)
            ->where('t.created_at < ?', $to)
            ->where('t.match_confidence < ?', $belowConfidence)
            ->having('nearby_bookings >= ?', $burstSize)
            ->order('t.created_at');

        return $connection->fetchAll($select);
    }

    /**
     * What does not match between a booked payment and its document. Empty when everything matches.
     *
     * @param array $row A row from findSuspects()
     * @return string[]
     */
    public function getMismatches(array $row): array
    {
        $mismatches = [];

        $total = $row['document_total'] ?? null;
        if ($total === null || $total === '') {
            $mismatches[] = 'document not found';
        } else {
            $difference = round(abs((float) $row['amount']) - (float) $total, 2);
            if (abs($difference) > 0.01) {
                $mismatches[] = sprintf(
                    'amount %.2f vs. document %.2f (%s%.2f)',
                    abs((float) $row['amount']),
                    (float) $total,
                    $difference > 0 ? '+' : '-',
                    abs($difference),
                );
            }
        }

        $numberMatch = $this->getNumberMatch(
            (string) ($row['purpose'] ?? ''),
            [(string) ($row['document_nr'] ?? ''), (string) ($row['order_nr'] ?? '')],
        );
        if ($numberMatch === 'similar') {
            $mismatches[] = 'purpose has a number one character off the document or order number: a typo, or another document';
        } elseif ($numberMatch === null) {
            $mismatches[] = 'no document or order number in purpose';
        }

        if (!$this->namesOverlap((string) ($row['payer_name'] ?? ''), (string) ($row['billing_name'] ?? ''))) {
            $mismatches[] = 'payer name differs from billing name';
        }

        return $mismatches;
    }

    /**
     * The review note for a suspect, or null when amount and number both match: those are left alone.
     *
     * @param array $row A row from findSuspects()
     * @param bool $all Also return a note for suspects whose amount and number match
     * @return string|null
     */
    public function getReviewNote(array $row, bool $all = false): ?string
    {
        $mismatches = $this->getMismatches($row);
        $amountAndNumberMatch = !array_filter(
            $mismatches,
            fn(string $m): bool => str_starts_with($m, 'amount') || str_contains($m, 'number')
                || $m === 'document not found',
        );
        if ($amountAndNumberMatch && !$all) {
            return null;
        }

        return sprintf(
            'Score %d, booked in a burst of %d: %s',
            (int) round((float) $row['match_confidence']),
            (int) $row['nearby_bookings'],
            $mismatches === [] ? 'everything matches' : implode('; ', $mismatches),
        );
    }

    /**
     * Flags bookings for review. Bookings that already have a review status are left as they are.
     *
     * @param array<int, string> $notes Review notes by transaction id
     * @return int How many were flagged
     */
    public function flag(array $notes): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('banksync_transaction');
        $flagged = 0;
        foreach ($notes as $id => $note) {
            $flagged += $connection->update(
                $table,
                ['review_status' => Transaction::REVIEW_PENDING, 'review_note' => $note],
                ['entity_id = ?' => (int) $id, 'review_status IS NULL'],
            );
        }
        return $flagged;
    }

    /**
     * Whether the purpose contains one of the numbers: 'exact', 'similar' (one character off, e.g. a
     * typo or a letter O for a zero), or null. Only the digits of a number are compared, without
     * leading zeros, so "10672AT" is found in "RG 10672" and "000012345" in "Rechnung 12345".
     *
     * @param string $purpose
     * @param string[] $numbers
     * @return string|null
     */
    public function getNumberMatch(string $purpose, array $numbers): ?string
    {
        $digits = array_values(array_filter(array_map(
            fn(string $number): string => preg_match('/\d{3,}/', $number, $m) ? ltrim($m[0], '0') : '',
            $numbers,
        )));
        if ($digits === []) {
            return null;
        }

        // As written, and without spaces ("Re 106 72"). Not only without: that glues neighbours
        // together, as in "51356 / 51115 294.26".
        $upper = strtoupper($purpose);
        $compact = preg_replace('/\s+/', '', $upper);
        foreach ($digits as $number) {
            foreach ([$upper, $compact] as $text) {
                if (preg_match('/(?<!\d)0*' . $number . '(?!\d)/', $text)) {
                    return 'exact';
                }
            }
        }

        // Letters customers type for digits, then every run of digits in the purpose.
        preg_match_all('/\d{3,}/', strtr($compact, ['O' => '0', 'S' => '5', 'I' => '1', 'L' => '1']), $m);
        foreach ($m[0] as $candidate) {
            foreach ($digits as $number) {
                if (strlen($number) >= 4 && levenshtein($candidate, $number) <= 1) {
                    return 'similar';
                }
            }
        }
        return null;
    }

    /**
     * Whether the payer's name contains the billing name's last word: its surname, or a company's
     * name. "MÜLLER, HANS" and "Hans Müller" match; "Hans Schmidt" and "Hans Müller" don't, as a
     * shared first name says little.
     *
     * @param string $payerName
     * @param string $billingName
     * @return bool
     */
    public function namesOverlap(string $payerName, string $billingName): bool
    {
        $billingWords = $this->getNameWords($billingName);
        if ($billingWords === []) {
            return false;
        }
        return in_array(end($billingWords), $this->getNameWords($payerName), true);
    }

    /**
     * @param string $name
     * @return string[]
     */
    private function getNameWords(string $name): array
    {
        $name = strtr(mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e']);
        preg_match_all('/[a-z]{3,}/', $name, $m);
        return array_values(array_diff(
            array_unique($m[0]),
            ['und', 'and', 'gmbh', 'herr', 'frau', 'familie', 'the', 'von', 'der', 'die', 'das'],
        ));
    }
}
