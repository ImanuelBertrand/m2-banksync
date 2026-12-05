<?php

namespace Ibertrand\BankSync\Helper;

use Exception;
use Ibertrand\BankSync\Model\TempTransaction;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class Matching extends AbstractHelper
{
    public const SPECIAL_CHARACTERS = [
        'ae' => '(?:[aáà]e|ä|æ)',
        'oe' => '(?:[oóò]e|ö|œ)',
        'ue' => '(?:[uúù]e|ü)',
        'ä' => '(?:ae|ä)',
        'ö' => '(?:oe|ö)',
        'ü' => '(?:ue|ü)',
        'ß' => '(?:ss|ß)',
        'ss' => '(?:ss|ß)',

        'a' => '(?:a|á|à)',
        'e' => '(?:e|é|è)',
        'i' => '(?:i|í|ì)',
        'o' => '(?:o|ó|ò)',
        'u' => '(?:u|ú|ù)',
        'n' => '(?:n|ñ)',

        'ñ' => '(?:n|ñ)',
        'ç' => '(?:c|ç)',
        'á' => '(?:a|á)',
        'à' => '(?:a|à)',
        'ó' => '(?:o|ó)',
        'ò' => '(?:o|ò)',
        'é' => '(?:e|é)',
        'è' => '(?:e|è)',
        'ú' => '(?:u|ú)',
        'ù' => '(?:u|ù)',

    ];

    /**
     * How SEPA spells umlauts, reversed.
     */
    public const UMLAUT_TRANSLITERATIONS = [
        'ae' => 'ä',
        'oe' => 'ö',
        'ue' => 'ü',
    ];

    /**
     * Leading payer-name words looked up as a billing name. Long enough for "Maria de la Cruz
     * Fernández", short enough that the umlaut variants stay a handful.
     */
    public const MAX_NAME_WORDS = 5;

    /**
     * Salutations and titles banks put before a payer name, lower-case and without a trailing dot.
     * Billing names rarely carry them.
     */
    public const NAME_PREFIXES = ['herr', 'frau', 'hr', 'fr', 'hrn', 'dr', 'prof', 'mr', 'mrs', 'ms', 'mme', 'mlle'];

    public function __construct(
        Context $context,
        protected readonly CustomerFactory $customerFactory,
        protected readonly CustomerResource $customerResource,
        protected readonly Config $config,
    ) {
        parent::__construct($context);
    }

    /**
     * @param string $name
     *
     * @return string
     */
    protected function normalizeName(string $name): string
    {
        $name = mb_strtolower($name);
        $name = preg_replace('/\s+/u', ' ', $name);
        return trim((string) $name);
    }

    /**
     * @param array $nameScores
     * @param array $halfScoreKeys
     * @param Address|null $address
     * @return void
     */
    protected function addAddressScores(array &$nameScores, array &$halfScoreKeys, ?Order\Address $address): void
    {
        if (!$address instanceof \Magento\Sales\Model\Order\Address) {
            return;
        }
        $nameScores = array_merge($nameScores, [
            trim(($address->getFirstname() ?? '') . ' ' . ($address->getLastname() ?? '')) => 1,
            trim(($address->getCompany() ?? '')) => 1,
        ]);
        $halfScoreKeys = array_merge($halfScoreKeys, [
            trim($address->getFirstname() ?? ""),
            trim($address->getLastname() ?? ""),
        ]);
        unset($nameScores['']);
        unset($halfScoreKeys['']);
    }

    /**
     * @param Order $order
     * @return float[]
     */
    protected function getNameComparisonScores(Order $order): array
    {
        $nameScores = [
            trim(($order->getCustomerName() ?? '')) => 1,
            trim(($order->getCustomerFirstname() ?? '') . ' ' . ($order->getCustomerLastname() ?? '')) => 1,
            trim(($order->getCustomerLastname() ?? '') . ' ' . ($order->getCustomerFirstname() ?? '')) => 1,
        ];

        $halfScoreKeys = [
            trim(($order->getCustomerFirstname() ?? '')),
            trim(($order->getCustomerLastname() ?? '')),
        ];

        $this->addAddressScores($nameScores, $halfScoreKeys, $order->getBillingAddress());
        $this->addAddressScores($nameScores, $halfScoreKeys, $order->getShippingAddress());

        foreach ($halfScoreKeys as $key) {
            // Only set the score to 0.5 if it's not already set (i.e., it's not in the $nameScores array)
            $nameScores[$key] ??= 0.5;
        }
        arsort($nameScores, SORT_NUMERIC);
        return $nameScores;
    }

    /**
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     * @return array
     */
    public function getNameMatches(TempTransaction $tempTransaction, Invoice|Creditmemo $document): array
    {
        $transactionName = $tempTransaction->getPayerName();
        $transactionNames = [$transactionName];
        $fixedTransactionName = "";
        if (str_contains((string) $transactionName, ',')) {
            $parts = preg_split('/\s*,\s*/', (string) $transactionName);
            if (count($parts) == 2) {
                $fixedTransactionName = $parts[1] . ' ' . $parts[0];
            }
        }
        if ($fixedTransactionName) {
            $transactionNames[] = $fixedTransactionName;
        }

        array_walk($transactionNames, function (&$name) {
            $name = $this->normalizeName($name);
        });

        $nameScores = $this->getNameComparisonScores($document->getOrder());
        $matches = [];
        foreach ($nameScores as $name => $score) {
            $name = $this->normalizeName($name);
            if ($name === '') {
                continue;
            }
            foreach ($transactionNames as $transactionName) {
                $pattern = $this->getMatchPattern($name);
                if (preg_match($pattern, (string) $transactionName)) {
                    $matches[$name] = $score;
                }
            }
        }
        return $matches;
    }

    /**
     * Aggregate scores using a dynamically weighted sum
     *
     * @param float[] $scores The array of scores, each in [0, 1].
     * @return float The aggregated result, in [0, 1].
     */
    protected function aggregateScores(array $scores): float
    {
        if ($scores === []) {
            return 0.0;
        }
        rsort($scores);
        $result = 0;
        foreach ($scores as $value) {
            if ($value > 1) {
                $this->_logger->warning("Match value is greater than 1: $value");
                $value = 1;
            }
            if ($value <= 0 || $result >= 1) {
                // exit early if the calculation is done
                break;
            }
            // The result is the sum of the scores, but the score is multiplied by (1 - the current result)
            // This means all matches are aggregated while still returning a value between 0 and 1.
            $result += $value * (1 - $result);
        }
        return $result;
    }

    /**
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     *
     * @return float
     */
    protected function compareName(TempTransaction $tempTransaction, Invoice|Creditmemo $document): float
    {
        return $this->aggregateScores($this->getNameMatches($tempTransaction, $document));
    }

    public function getIncrementIdPattern(string $type, string $incrementId): string
    {
        $template = $this->config->getMatchingPattern($type);
        $pattern = str_replace('{{value}}', preg_quote($incrementId), $template);

        if (preg_match($pattern, '') === false) {
            $this->_logger->error("Invalid pattern for $type increment ID: $pattern");
            return "/$ not match possible ^/";
        }
        return $pattern;
    }

    /**
     * Adds a score to the matches array.
     * It makes sure the score is only added if it's greater than the current score for the key.
     *
     * @param array $matches The array of matches.
     * @param string $key The key of the match to add the score to.
     * @param float $score The score to be added.
     * @return array The updated array of matches with the added score.
     */
    protected function addScore(array $matches, string $key, float $score): array
    {
        if ($score > ($matches[$key] ?? 0)) {
            $matches[$key] = $score;
        }
        return $matches;
    }

    /**
     * @param string $searchString
     * @return string
     */
    public function getMatchPattern(string $searchString): string
    {
        $pattern = preg_quote($searchString, '/');
        $pattern = str_replace(
            array_keys(self::SPECIAL_CHARACTERS),
            array_values(self::SPECIAL_CHARACTERS),
            $pattern,
        );
        return '/\b' . $pattern . '\b/iu';
    }

    /**
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     * @return array
     * @throws Exception
     */
    public function getPurposeMatches(TempTransaction $tempTransaction, Invoice|Creditmemo $document): array
    {
        $purpose = trim($tempTransaction->getPurpose() ?? "");
        if ($purpose === '') {
            return [];
        }

        $results = [];

        $documentIncrementId = $document->getIncrementId();
        $pattern = $this->getIncrementIdPattern("document", $documentIncrementId);
        if (preg_match($pattern, $purpose)) {
            $results = $this->addScore($results, $documentIncrementId, 1);
        }

        $orderIncrementId = $document->getOrder()->getIncrementId();
        $pattern = $this->getIncrementIdPattern("order", $orderIncrementId);
        if (preg_match($pattern, $purpose) && !isset($results[$orderIncrementId])) {
            $results = $this->addScore($results, $orderIncrementId, 0.5);
        }

        $nameScores = $this->getNameComparisonScores($document->getOrder());

        foreach ($nameScores as $text => $score) {
            $textNormalized = $this->normalizeName($text);
            if ($textNormalized === '') {
                continue;
            }
            $pattern = $this->getMatchPattern($textNormalized);
            try {
                if (preg_match($pattern, $purpose)) {
                    $results = $this->addScore($results, $text, $score / 2);
                }
            } catch (Exception $e) {
                $this->_logger->error("Error matching '$text' with pattern '$pattern'");
                throw $e;
            }
        }

        if ($document->getOrder()->getCustomerId()) {
            $customer = $this->loadCustomer($document->getOrder()->getCustomerId());
            /** @noinspection PhpUndefinedMethodInspection */
            $customerIncrementId = $customer->getIncrementId();
            if (!empty($customerIncrementId)) {
                $pattern = $this->getIncrementIdPattern("customer", $customerIncrementId);
                if (preg_match($pattern, $purpose)) {
                    $results = $this->addScore($results, $customerIncrementId, 0.5);
                }
                $pattern = $this->getIncrementIdPattern("customer", trim($customerIncrementId, '0'));
                if (preg_match($pattern, $purpose)) {
                    $results = $this->addScore($results, trim($customerIncrementId, '0'), 0.25);
                }
            }
        }

        return $results;
    }

    /**
     * Returns an aggregated score for the purpose:
     * 1 if the purpose contains the document IncrementId,
     * 0.5 if the purpose contains the order IncrementId,
     * 0.5 if the purpose contains the customer IncrementId,
     * 0.25 if the purpose contains the customer IncrementId without leading zeros,
     * 0 otherwise.
     *
     * The weighted aggregation makes sure the resulting score is between 0 and 1.
     *
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     *
     * @return float
     * @throws Exception
     */
    protected function comparePurpose(TempTransaction $tempTransaction, Invoice|Creditmemo $document): float
    {
        return $this->aggregateScores($this->getPurposeMatches($tempTransaction, $document));
    }

    /**
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     *
     * @return float
     * @throws Exception
     */
    public function getMatchConfidence(TempTransaction $tempTransaction, Invoice|Creditmemo $document): float
    {
        $weightAmount = $this->config->getWeightConfig('amount');
        $weightPurpose = $this->config->getWeightConfig('purpose');
        $weightName = $this->config->getWeightConfig('payer_name');

        $amountScore = $weightAmount * $this->compareAmount($tempTransaction, $document);
        $purposeScore = $weightPurpose * $this->comparePurpose($tempTransaction, $document);
        $nameScore = $weightName * $this->compareName($tempTransaction, $document);

        return round($amountScore + $purposeScore + $nameScore);
    }

    /**
     * 1 for an exact amount, falling linearly to 0 at the configured threshold, and never below 0.
     *
     * A document can be a candidate without its amount being close: found through a number in the
     * purpose or through the payer name. A negative score there would subtract from the purpose and
     * name scores, so a partial payment with a perfect name or invoice number could never be matched.
     * Without a threshold to scale by, only an exact amount counts.
     *
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     * @return float In [0, 1].
     */
    protected function compareAmount(TempTransaction $tempTransaction, Invoice|Creditmemo $document): float
    {
        $amountDif = abs(abs((float) $tempTransaction->getAmount()) - (float) $document->getGrandTotal());
        if ($amountDif < 0.01) {
            return 1.0;
        }

        $threshold = $this->config->getAmountThreshold();
        if ($this->config->useStrictAmountMatching() || $threshold <= 0) {
            return 0.0;
        }

        return max(0.0, 1 - $amountDif / $threshold);
    }

    /**
     * The billing names a document of this payer could carry, for an exact, indexed lookup.
     *
     * Banks put the payer's name first and often append the address, e.g.
     * "MAX MUSTERMANN BAHNHOFSTR 12 9000 ST GALLEN", while the document says "Max Mustermann".
     * Containment cannot use an index, so this returns the leading word sequences instead
     * ("max", "max mustermann", "max mustermann bahnhofstr"), stopping at the first word with a
     * digit, where the address starts. Leading salutations and titles ("HERR DR") are dropped.
     * Also returned:
     * - the first two words swapped, for "MUSTERMANN, MAX" and "MUSTERMANN MAX";
     * - with a comma, what follows it put in front of what precedes it, for surnames of several
     *   words: "VON DER LEYEN, URSULA" is "ursula von der leyen";
     * - umlauts restored, because SEPA transliterates them ("MUELLER") and the database collation
     *   does not equate "ue" with "ü". Accents and case need nothing: utf8mb4_general_ci already
     *   ignores both. See getWordSpellings() for which umlauts are restored.
     *
     * @param string|null $payerName
     * @return string[] Lower-case and unique.
     */
    public function getBillingNameCandidates(?string $payerName): array
    {
        $payerName = mb_strtolower((string) $payerName);

        $nameWords = $this->getNameWords($payerName);
        $sequences = [];
        for ($length = 1; $length <= count($nameWords); $length++) {
            $sequences[] = array_slice($nameWords, 0, $length);
        }
        if (count($nameWords) >= 2) {
            $sequences[] = [$nameWords[1], $nameWords[0]];
        }

        $commaPosition = mb_strpos($payerName, ',');
        if ($commaPosition !== false) {
            $surnameWords = $this->getNameWords(mb_substr($payerName, 0, $commaPosition));
            $givenWords = $this->getNameWords(mb_substr($payerName, $commaPosition + 1));
            $maxGivenWords = self::MAX_NAME_WORDS - count($surnameWords);
            if ($surnameWords !== []) {
                for ($length = 1; $length <= min(count($givenWords), $maxGivenWords); $length++) {
                    $sequences[] = [...array_slice($givenWords, 0, $length), ...$surnameWords];
                }
            }
        }

        $candidates = [];
        foreach ($sequences as $sequence) {
            foreach ($this->getSpellingVariants($sequence) as $variant) {
                $candidates[$variant] = true;
            }
        }
        return array_keys($candidates);
    }

    /**
     * The leading words of a lower-case name: salutations and titles dropped, up to the first word
     * with a digit, at most MAX_NAME_WORDS.
     *
     * @param string $name
     * @return string[]
     */
    protected function getNameWords(string $name): array
    {
        $words = preg_split('/[\s,;]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while ($words !== [] && in_array(rtrim($words[0], '.'), self::NAME_PREFIXES, true)) {
            array_shift($words);
        }

        $nameWords = [];
        foreach ($words as $word) {
            if (preg_match('/\d/u', $word) || count($nameWords) === self::MAX_NAME_WORDS) {
                break;
            }
            $nameWords[] = $word;
        }
        return $nameWords;
    }

    /**
     * Every combination of the words' spellings. When the combinations would exceed one per word
     * and umlaut choice (2^MAX_NAME_WORDS), each word falls back to as written and fully restored.
     *
     * @param string[] $words
     * @return string[]
     */
    protected function getSpellingVariants(array $words): array
    {
        $spellingsPerWord = array_map($this->getWordSpellings(...), $words);
        $combinations = array_product(array_map(count(...), $spellingsPerWord));
        if ($combinations > 2 ** self::MAX_NAME_WORDS) {
            $spellingsPerWord = array_map(
                fn(string $word): array => array_values(array_unique([$word, strtr($word, self::UMLAUT_TRANSLITERATIONS)])),
                $words,
            );
        }

        $variants = [''];
        foreach ($spellingsPerWord as $spellings) {
            $next = [];
            foreach ($variants as $prefix) {
                foreach ($spellings as $spelling) {
                    $next[] = ltrim($prefix . ' ' . $spelling);
                }
            }
            $variants = $next;
        }
        return $variants;
    }

    /**
     * A word as written, with all its "ae", "oe" and "ue" restored, and with all but one or only one
     * of them restored. A word can mix a transliterated umlaut with a real "ue": "HUEBNER-QUEISSER"
     * is "hübner-queisser". Every subset would grow exponentially in the occurrences; these are at
     * most two per occurrence, and every subset up to three occurrences.
     *
     * @param string $word
     * @return string[]
     */
    protected function getWordSpellings(string $word): array
    {
        $parts = preg_split('/(ae|oe|ue)/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$word];
        // Odd indexes are the transliterations.
        $occurrences = array_values(array_filter(array_keys($parts), fn(int $i): bool => $i % 2 === 1));

        $restoredSets = [[], $occurrences];
        foreach ($occurrences as $occurrence) {
            $restoredSets[] = [$occurrence];
            $restoredSets[] = array_values(array_diff($occurrences, [$occurrence]));
        }

        $spellings = [];
        foreach ($restoredSets as $restored) {
            $spelling = '';
            foreach ($parts as $i => $part) {
                $spelling .= in_array($i, $restored, true) ? self::UMLAUT_TRANSLITERATIONS[$part] : $part;
            }
            $spellings[$spelling] = true;
        }
        return array_keys($spellings);
    }

    /**
     * @return string[]
     */
    public function getPaymentMethods(): array
    {
        return explode(',', $this->scopeConfig->getValue('banksync/matching/filter/payment_methods') ?? "");
    }

    /**
     * @param int $customerId
     *
     * @return Customer
     */
    private function loadCustomer(int $customerId): Customer
    {
        $customer = $this->customerFactory->create();
        $this->customerResource->load($customer, $customerId);
        return $customer;
    }
}
